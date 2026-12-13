<?php
use Payments\Gateway;

class Payments {
    /** The gateway the app uses. Only place that reads config for payments; swap here for JazzCash later. */
    public static function defaultGateway(): Gateway {
        return self::mockGateway(require __DIR__ . '/../config/config.php');
    }

    /**
     * Builds the mock gateway from a config array; refuses a missing, empty or placeholder secret.
     * The placeholder comes from config.example.php, which the live build does not ship; without it only empty is refused.
     */
    public static function mockGateway(array $cfg, ?string $examplePath = null): Gateway {
        $secret = $cfg['mock_secret'] ?? null;
        $examplePath = $examplePath ?? __DIR__ . '/../config/config.example.php';
        $example = is_file($examplePath) ? ((require $examplePath)['mock_secret'] ?? '') : '';
        if (!is_string($secret) || $secret === '' || $secret === $example) {
            throw new RuntimeException('config mock_secret must be set to a real random value (not the example placeholder)');
        }
        return new Payments\MockGateway($secret, (string)($cfg['app_url'] ?? ''));
    }

    /** Starts (or resumes) the charge for the player's pending booking; returns the gateway redirect URL. */
    public static function begin(PDO $pdo, Gateway $g, int $playerId, int $bookingId, DateTimeImmutable $now): string {
        // Committed on its own so a hold_expired response matches what the DB now says.
        Bookings::expireHolds($pdo, $now);
        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare('SELECT * FROM bookings WHERE id = ? FOR UPDATE');
            $st->execute([$bookingId]);
            $b = $st->fetch(PDO::FETCH_ASSOC);
            if (!$b || (int)$b['player_id'] !== $playerId) {
                throw new ApiError('not_found', 'Booking not found', 404);
            }
            if ($b['status'] === 'expired') {
                throw new ApiError('hold_expired', 'Your hold ran out. Pick the slot again.', 409);
            }
            if ($b['status'] !== 'pending_payment') {
                throw new ApiError('not_payable', 'This booking is not waiting for payment', 409);
            }
            // One initiated charge per booking: a double click or second tab resumes the same payment.
            $st = $pdo->prepare("SELECT * FROM payments WHERE booking_id = ? AND type = 'charge' AND status = 'initiated' ORDER BY id LIMIT 1");
            $st->execute([$bookingId]);
            $payment = $st->fetch(PDO::FETCH_ASSOC);
            if (!$payment) {
                $ref = bin2hex(random_bytes(12));
                $pdo->prepare("INSERT INTO payments (booking_id, type, amount_rs, gateway, gateway_ref, status)
                    VALUES (?, 'charge', ?, ?, ?, 'initiated')")
                    ->execute([$bookingId, (int)$b['pay_now_rs'], $g->name(), $ref]);
                $payment = ['id' => (int)$pdo->lastInsertId(), 'booking_id' => $bookingId, 'type' => 'charge',
                    'amount_rs' => (int)$b['pay_now_rs'], 'gateway' => $g->name(), 'gateway_ref' => $ref, 'status' => 'initiated'];
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return $g->start($payment, $b);
    }

    /**
     * Handles the gateway callback. Safe to call repeatedly for the same ref.
     * Status is the booking's real state, one of: confirmed, payment_failed (charge failed, booking expired and slots released,
     * nothing charged), expired_refunded (paid after the hold ran out, refunded), refund_pending (paid late, refund failed),
     * or the booking's own status (e.g. cancelled, completed, no_show) when it moved on before the callback.
     * 'expired' is not returned here: a failed charge on an expired booking is reported as payment_failed.
     * @return array{booking_id:int,status:string}
     */
    public static function complete(PDO $pdo, Gateway $g, array $request, DateTimeImmutable $now): array {
        $v = $g->verify($request);
        $pdo->beginTransaction();
        try {
            // Lock the payment row so two simultaneous callbacks serialise: the second sees the first's result.
            $st = $pdo->prepare('SELECT * FROM payments WHERE gateway_ref = ? AND type = ? FOR UPDATE');
            $st->execute([$v['ref'], 'charge']);
            $p = $st->fetch(PDO::FETCH_ASSOC);
            if (!$p) {
                throw new ApiError('not_found', 'Payment not found', 404);
            }
            $bookingId = (int)$p['booking_id'];
            if ($p['status'] === 'initiated') {
                $status = $v['success'] ? self::succeed($pdo, $g, $p, $now) : self::fail($pdo, $p);
            } else {
                // Replay, or a result that contradicts a final one (failed stays failed): report the real state.
                $status = self::describe($pdo, $bookingId, $p['status'] === 'success');
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return ['booking_id' => $bookingId, 'status' => $status];
    }

    /**
     * The player's own still-initiated charge for a gateway ref, with booking details for the mock pay page.
     * Anything else (unknown ref, someone else's, already paid or failed) is a 404.
     */
    public static function ownInitiated(PDO $pdo, int $playerId, string $ref): array {
        $st = $pdo->prepare("SELECT p.gateway_ref, p.amount_rs, p.booking_id, b.slot_date, b.hours, CONCAT(s.name, ', ', c.name) AS court_name, a.name AS arena_name
            FROM payments p JOIN bookings b ON b.id = p.booking_id JOIN courts c ON c.id = b.court_id JOIN sports s ON s.id = c.sport_id JOIN arenas a ON a.id = c.arena_id
            WHERE p.gateway_ref = ? AND p.type = 'charge' AND p.status = 'initiated' AND b.player_id = ?");
        $st->execute([$ref, $playerId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            throw new ApiError('not_found', 'Payment not found', 404);
        }
        $hours = array_map('intval', explode(',', (string)$r['hours']));
        return ['ref' => $r['gateway_ref'], 'amount_rs' => (int)$r['amount_rs'], 'booking_id' => (int)$r['booking_id'],
            'arena_name' => $r['arena_name'], 'court_name' => $r['court_name'], 'slot_date' => $r['slot_date'],
            'labels' => array_map([Slots::class, 'hourLabel'], $hours)];
    }

    /**
     * Refunds $amountRs against a successful charge (default: the booking's first). Always records a refund row:
     * 'success' if the gateway accepted it, 'failed' otherwise (money still owed; needs manual follow-up).
     * 0 is a no-op ('none'). Asking to refund when nothing was charged is a programming error.
     * @return string 'none'|'success'|'failed'
     */
    public static function refund(PDO $pdo, Gateway $g, int $bookingId, int $amountRs, ?array $charge = null): string {
        if ($amountRs <= 0) {
            return 'none';
        }
        if ($charge === null) {
            $st = $pdo->prepare("SELECT * FROM payments WHERE booking_id = ? AND type = 'charge' AND status = 'success' ORDER BY id LIMIT 1");
            $st->execute([$bookingId]);
            $charge = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        if ($charge === null) {
            throw new LogicException("No successful charge to refund for booking $bookingId");
        }
        $ok = $g->refund($charge, $amountRs);
        $status = $ok ? 'success' : 'failed';
        $pdo->prepare("INSERT INTO payments (booking_id, type, amount_rs, gateway, gateway_ref, status)
            VALUES (?, 'refund', ?, ?, ?, ?)")
            ->execute([$bookingId, $amountRs, $g->name(), bin2hex(random_bytes(12)), $status]);
        return $status;
    }

    private static function succeed(PDO $pdo, Gateway $g, array $p, DateTimeImmutable $now): string {
        $bookingId = (int)$p['booking_id'];
        $pdo->prepare("UPDATE payments SET status = 'success' WHERE id = ?")->execute([$p['id']]);
        if (Bookings::confirm($pdo, $bookingId, $now)) {
            return 'confirmed';
        }
        // Not confirmable: hold ran out, or the booking is already confirmed by another payment (duplicate).
        // Either way this money must go back. Money is already taken, so never throw on a failed refund.
        $p['status'] = 'success';
        $refund = self::refund($pdo, $g, $bookingId, (int)$p['amount_rs'], $p);
        return self::describe($pdo, $bookingId, true, $refund);
    }

    private static function fail(PDO $pdo, array $p): string {
        $bookingId = (int)$p['booking_id'];
        $pdo->prepare("UPDATE payments SET status = 'failed' WHERE id = ?")->execute([$p['id']]);
        // Only release the slots if this call is what expired the booking; a booking confirmed by another payment keeps them.
        $st = $pdo->prepare("UPDATE bookings SET status = 'expired', hold_expires_at = NULL WHERE id = ? AND status = 'pending_payment'");
        $st->execute([$bookingId]);
        if ($st->rowCount() === 1) {
            $pdo->prepare('DELETE FROM booking_slots WHERE booking_id = ?')->execute([$bookingId]);
        }
        return self::describe($pdo, $bookingId, false);
    }

    /** Booking's real state as an API status. $paid: a successful charge exists for the call being described. */
    private static function describe(PDO $pdo, int $bookingId, bool $paid, ?string $justRefunded = null): string {
        $st = $pdo->prepare('SELECT status FROM bookings WHERE id = ?');
        $st->execute([$bookingId]);
        $status = (string)$st->fetchColumn();
        // Only an expired booking has a paid/refund story; anything else (confirmed, cancelled, completed, no_show) is reported as is.
        if ($status !== 'expired') {
            return $status;
        }
        if (!$paid) {
            return 'payment_failed';
        }
        if ($justRefunded === null) {
            $st = $pdo->prepare("SELECT COUNT(*) FROM payments WHERE booking_id = ? AND type = 'refund' AND status = 'success'");
            $st->execute([$bookingId]);
            $justRefunded = (int)$st->fetchColumn() > 0 ? 'success' : 'failed';
        }
        return $justRefunded === 'success' ? 'expired_refunded' : 'refund_pending';
    }
}
