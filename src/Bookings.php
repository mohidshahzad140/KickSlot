<?php
class Bookings {
    private const HOLD_MINUTES = 10;
    private const REFUND_WINDOW_SECONDS = 3 * 3600;
    public const NO_SHOW_LIMIT = 2;

    /** @return array{total_rs:int,pay_now_rs:int,due_at_ground_rs:int} */
    public static function quote(array $arena, array $court, array $hours, string $mode): array {
        $total = 0;
        foreach ($hours as $h) {
            $total += Slots::hourPrice($court, (int)$h);
        }
        if ($mode === 'online') {
            $payNow = $total - (int)round($total * (int)$arena['online_discount_pct'] / 100);
            return ['total_rs' => $total, 'pay_now_rs' => $payNow, 'due_at_ground_rs' => 0];
        }
        if ($mode === 'ground') {
            $payNow = min((int)$arena['deposit_rs'], $total);
            return ['total_rs' => $total, 'pay_now_rs' => $payNow, 'due_at_ground_rs' => $total - $payNow];
        }
        throw new ApiError('bad_request', 'Invalid payment mode');
    }

    /** Validated quote for both modes: date in window, approved court, clean hours. */
    public static function quoteBoth(PDO $pdo, int $playerId, int $courtId, string $date, array $hours, DateTimeImmutable $now): array {
        $hours = self::cleanHours($hours);
        if (!in_array($date, Slots::window($now), true)) {
            throw new ApiError('bad_date', 'Date must be within the next 7 days');
        }
        $court = self::courtWithArena($pdo, $courtId);
        if (!$court) {
            throw new ApiError('not_found', 'Court not found', 404);
        }
        $st = $pdo->prepare('SELECT no_show_count FROM users WHERE id = ?');
        $st->execute([$playerId]);
        // $court carries the arena pricing fields (online_discount_pct, deposit_rs) from the join.
        return [
            'online' => self::quote($court, $court, $hours, 'online'),
            'ground' => self::quote($court, $court, $hours, 'ground'),
            'ground_allowed' => (int)$st->fetchColumn() < self::NO_SHOW_LIMIT,
        ];
    }

    /** Court joined with its approved arena (arena columns prefixed a_), or null. */
    public static function courtWithArena(PDO $pdo, int $courtId): ?array {
        $st = $pdo->prepare("SELECT c.*, a.open_hour, a.close_hour, a.online_discount_pct, a.deposit_rs
            FROM courts c JOIN arenas a ON a.id = c.arena_id WHERE c.id = ? AND c.active = 1 AND " . Arenas::LIVE);
        $st->execute([$courtId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /** Validates and normalizes hours: non-empty, unique ints, sorted. */
    public static function cleanHours(array $hours): array {
        if (!$hours) {
            throw new ApiError('bad_request', 'Pick at least one hour');
        }
        foreach ($hours as $h) {
            if (!is_int($h)) {
                throw new ApiError('bad_request', 'Hours must be integers');
            }
        }
        if (count(array_unique($hours)) !== count($hours)) {
            throw new ApiError('bad_request', 'Duplicate hours');
        }
        sort($hours);
        return array_values($hours);
    }

    public static function startAt(string $date, int $hour, DateTimeImmutable $now): DateTimeImmutable {
        return (new DateTimeImmutable($date . ' 00:00:00', $now->getTimezone()))->modify("+$hour hours");
    }

    public static function create(PDO $pdo, int $playerId, int $courtId, string $date, array $hours, string $mode, DateTimeImmutable $now): array {
        if ($mode !== 'online' && $mode !== 'ground') {
            throw new ApiError('bad_request', 'Invalid payment mode');
        }
        $hours = self::cleanHours($hours);
        if (!in_array($date, Slots::window($now), true)) {
            throw new ApiError('bad_date', 'Date must be within the next 7 days');
        }
        $court = self::courtWithArena($pdo, $courtId);
        if (!$court) {
            throw new ApiError('not_found', 'Court not found', 404);
        }

        $pdo->beginTransaction();
        try {
            // Shared lock on the court row, taken first (lock order: court, then bookings/slots, as in
            // Owner::deleteCourt and OwnerSchedule::block). A concurrent soft-hide or owner block (both FOR UPDATE
            // on this row) finishes first or waits for this booking. The blocked_slots read below is a plain
            // snapshot read, taken after this lock, and depends on it to see a committed block.
            $st = $pdo->prepare('SELECT active FROM courts WHERE id = ? LOCK IN SHARE MODE');
            $st->execute([$courtId]);
            if ((int)$st->fetchColumn() !== 1) {
                throw new ApiError('not_found', 'Court not found', 404);
            }
            self::expireHolds($pdo, $now);

            $st = $pdo->prepare('SELECT hour FROM blocked_slots WHERE court_id = ? AND slot_date = ?');
            $st->execute([$courtId, $date]);
            $blocked = array_flip($st->fetchAll(PDO::FETCH_COLUMN));
            foreach ($hours as $h) {
                if ($h < (int)$court['open_hour'] || $h >= (int)$court['close_hour']
                    || self::startAt($date, $h, $now) <= $now || isset($blocked[$h])) {
                    throw new ApiError('slot_unavailable', Slots::hourLabel($h) . ' is not available', 409);
                }
            }

            if ($mode === 'ground') {
                $st = $pdo->prepare('SELECT no_show_count FROM users WHERE id = ?');
                $st->execute([$playerId]);
                if ((int)$st->fetchColumn() >= self::NO_SHOW_LIMIT) {
                    throw new ApiError('pay_online_only', 'Pay-at-ground is unavailable after repeated no-shows. Please pay online.', 403);
                }
            }

            $q = self::quote($court, $court, $hours, $mode);
            $st = $pdo->prepare("INSERT INTO bookings (player_id, court_id, slot_date, hours, payment_mode, total_rs, pay_now_rs, due_at_ground_rs, status, hold_expires_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending_payment', ?)");
            $st->execute([$playerId, $courtId, $date, implode(',', $hours), $mode, $q['total_rs'], $q['pay_now_rs'], $q['due_at_ground_rs'],
                $now->modify('+' . self::HOLD_MINUTES . ' minutes')->format('Y-m-d H:i:s')]);
            $id = (int)$pdo->lastInsertId();

            $ins = $pdo->prepare('INSERT INTO booking_slots (booking_id, court_id, slot_date, hour) VALUES (?, ?, ?, ?)');
            try {
                foreach ($hours as $h) {
                    $ins->execute([$id, $courtId, $date, $h]);
                }
            } catch (PDOException $e) {
                if ($e->getCode() !== '23000') {
                    throw $e;
                }
                $pdo->rollBack();
                self::throwSlotTaken($pdo, $courtId, $date, $hours);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        $st = $pdo->prepare('SELECT * FROM bookings WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC);
    }

    private static function throwSlotTaken(PDO $pdo, int $courtId, string $date, array $hours): void {
        $st = $pdo->prepare('SELECT hour FROM booking_slots WHERE court_id = ? AND slot_date = ?');
        $st->execute([$courtId, $date]);
        $taken = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        $labels = [];
        foreach ($hours as $h) {
            if (in_array($h, $taken, true)) {
                $labels[] = Slots::hourLabel($h);
            }
        }
        if (!$labels) {
            $labels = array_map([Slots::class, 'hourLabel'], $hours);
        }
        throw new ApiError('slot_taken', implode(', ', $labels) . ' was just booked by someone else. Nothing was charged. Pick another slot.', 409);
    }

    public static function expireHolds(PDO $pdo, DateTimeImmutable $now): int {
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $st = $pdo->prepare("UPDATE bookings SET status = 'expired', hold_expires_at = NULL
                WHERE status = 'pending_payment' AND hold_expires_at <= ?");
            $st->execute([$now->format('Y-m-d H:i:s')]);
            $n = $st->rowCount();
            if ($n > 0) {
                $pdo->exec("DELETE bs FROM booking_slots bs JOIN bookings b ON b.id = bs.booking_id
                    WHERE b.status IN ('expired','cancelled')");
            }
            if ($own) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return $n;
    }

    public static function confirm(PDO $pdo, int $bookingId, DateTimeImmutable $now): bool {
        self::expireHolds($pdo, $now);
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $st = $pdo->prepare("UPDATE bookings SET status = 'confirmed', hold_expires_at = NULL
                WHERE id = ? AND status = 'pending_payment' AND hold_expires_at > ?");
            $st->execute([$bookingId, $now->format('Y-m-d H:i:s')]);
            $ok = $st->rowCount() === 1;
            if ($ok) {
                Notify::bookingEvent($pdo, $bookingId, 'booking_confirmed');
            }
            if ($own) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return $ok;
    }

    /** @return array{refund_rs:int,refund_status:string} refund_status: none|success|failed (failed = owed, needs manual follow-up) */
    public static function cancelByPlayer(PDO $pdo, int $playerId, int $bookingId, DateTimeImmutable $now, Payments\Gateway $gateway): array {
        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare('SELECT * FROM bookings WHERE id = ? FOR UPDATE');
            $st->execute([$bookingId]);
            $b = $st->fetch(PDO::FETCH_ASSOC);
            if (!$b || (int)$b['player_id'] !== $playerId) {
                throw new ApiError('not_found', 'Booking not found', 404);
            }
            if ($b['status'] !== 'confirmed') {
                throw new ApiError('not_cancellable', 'This booking cannot be cancelled');
            }
            $first = self::firstHour($b);
            if (self::startAt((string)$b['slot_date'], $first, $now) <= $now) {
                throw new ApiError('not_cancellable', 'This game has already started');
            }
            $refund = self::refundFor($b, $first, $now);
            $pdo->prepare("UPDATE bookings SET status = 'cancelled', cancelled_by = 'player' WHERE id = ?")->execute([$bookingId]);
            $pdo->prepare('DELETE FROM booking_slots WHERE booking_id = ?')->execute([$bookingId]);
            // Same transaction: a refund row only exists if the cancel commits. A failed refund is recorded, not thrown.
            $refundStatus = Payments::refund($pdo, $gateway, $bookingId, $refund);
            Notify::bookingEvent($pdo, $bookingId, 'cancelled_by_player', ['refund_rs' => $refund, 'refund_status' => $refundStatus]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return ['refund_rs' => $refund, 'refund_status' => $refundStatus];
    }

    private static function refundFor(array $b, int $firstHour, DateTimeImmutable $now): int {
        $start = self::startAt((string)$b['slot_date'], $firstHour, $now);
        return $start->getTimestamp() - $now->getTimestamp() >= self::REFUND_WINDOW_SECONDS ? (int)$b['pay_now_rs'] : 0;
    }

    private static function firstHour(array $b): int {
        return (int)explode(',', (string)$b['hours'])[0];
    }

    public static function forPlayer(PDO $pdo, int $playerId, DateTimeImmutable $now): array {
        self::expireHolds($pdo, $now);
        $st = $pdo->prepare("SELECT b.*, CONCAT(s.name, ', ', c.name) AS court_name, a.name AS arena_name, rv.id AS review_id, rv.stars AS review_stars, rv.body AS review_body
            FROM bookings b JOIN courts c ON c.id = b.court_id JOIN sports s ON s.id = c.sport_id JOIN arenas a ON a.id = c.arena_id
            LEFT JOIN reviews rv ON rv.booking_id = b.id
            WHERE b.player_id = ?
            ORDER BY b.slot_date DESC, b.id DESC");
        $st->execute([$playerId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $hours = $r['hours'] === '' ? [] : array_map('intval', explode(',', $r['hours']));
            $first = $hours ? $hours[0] : null;
            $canCancel = $r['status'] === 'confirmed' && $first !== null
                && self::startAt((string)$r['slot_date'], $first, $now) > $now;
            $out[] = [
                'id' => (int)$r['id'],
                'ref' => BookingMessage::ref((int)$r['id'], (string)$r['slot_date']),
                'arena_name' => $r['arena_name'],
                'court_name' => $r['court_name'],
                'slot_date' => $r['slot_date'],
                'hours' => $hours,
                'labels' => array_map([Slots::class, 'hourLabel'], $hours),
                'payment_mode' => $r['payment_mode'],
                'total_rs' => (int)$r['total_rs'],
                'pay_now_rs' => (int)$r['pay_now_rs'],
                'due_at_ground_rs' => (int)$r['due_at_ground_rs'],
                'status' => $r['status'],
                'hold_expires_at' => $r['hold_expires_at'],
                'can_cancel' => $canCancel,
                'refund_if_cancelled' => $canCancel ? self::refundFor($r, $first, $now) : 0,
                'can_review' => Reviews::canReview($r, $now),
                'review' => $r['review_id'] === null ? null : ['stars' => (int)$r['review_stars'], 'body' => $r['review_body']],
            ];
        }
        return $out;
    }
}
