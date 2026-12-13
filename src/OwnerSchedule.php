<?php
class OwnerSchedule {
    public const PER_PAGE = 50;
    private const STATUSES = ['pending_payment', 'confirmed', 'cancelled', 'expired', 'completed', 'no_show'];

    private static function bad(string $msg): never {
        throw new ApiError('bad_request', $msg);
    }

    private static function forbidden(string $what): never {
        throw new ApiError('forbidden', "This $what is not yours", 403);
    }

    private static function badState(string $msg): never {
        throw new ApiError('bad_state', $msg, 409);
    }

    private static function checkDate(string $date): void {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date) {
            self::bad('Invalid date');
        }
    }

    /** Court with its arena hours, only if the owner owns it (and, by default, it is not hidden). */
    private static function requireCourt(PDO $pdo, int $ownerId, int $courtId, bool $activeOnly = true): array {
        $st = $pdo->prepare('SELECT c.*, a.open_hour, a.close_hour FROM courts c JOIN arenas a ON a.id = c.arena_id
            WHERE c.id = ? AND a.owner_id = ?' . ($activeOnly ? ' AND c.active = 1' : ''));
        $st->execute([$courtId, $ownerId]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) {
            self::forbidden('court');
        }
        return $c;
    }

    private static function firstHour(array $b): int {
        return (int)explode(',', (string)$b['hours'])[0];
    }

    /** Actions the owner may take now. Same rules as the mutators. */
    private static function actionsFor(array $b, DateTimeImmutable $now): array {
        $first = self::firstHour($b);
        $started = Bookings::startAt((string)$b['slot_date'], $first, $now) <= $now;
        $out = [];
        if ($b['status'] === 'confirmed' && !$started) {
            $out[] = 'cancel';
        }
        if (($b['status'] === 'confirmed' && $started) || $b['status'] === 'no_show') {
            $out[] = 'completed';
        }
        if (($b['status'] === 'confirmed' && $started) || $b['status'] === 'completed') {
            $out[] = 'no_show';
        }
        if ($b['payment_mode'] === 'ground' && in_array($b['status'], ['confirmed', 'completed'], true)) {
            $out[] = 'cash';
        }
        return $out;
    }

    private static function shape(array $r, DateTimeImmutable $now): array {
        return [
            'id' => (int)$r['id'], 'player_name' => $r['player_name'], 'player_phone' => $r['player_phone'],
            'status' => $r['status'], 'payment_mode' => $r['payment_mode'], 'total_rs' => (int)$r['total_rs'],
            'pay_now_rs' => (int)$r['pay_now_rs'], 'due_at_ground_rs' => (int)$r['due_at_ground_rs'],
            'cash_received' => (int)$r['cash_received'], 'actions' => self::actionsFor($r, $now),
        ];
    }

    public static function day(PDO $pdo, int $ownerId, int $courtId, string $date, DateTimeImmutable $now): array {
        $court = self::requireCourt($pdo, $ownerId, $courtId);
        self::checkDate($date);
        $window = Slots::window($now);
        $min = (new DateTimeImmutable($window[0]))->modify('-30 days')->format('Y-m-d');
        if ($date < $min || $date > $window[count($window) - 1]) {
            self::bad('Date is outside the schedule range');
        }
        Bookings::expireHolds($pdo, $now);
        $st = $pdo->prepare('SELECT hour, reason FROM blocked_slots WHERE court_id = ? AND slot_date = ?');
        $st->execute([$courtId, $date]);
        $blocked = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $blocked[(int)$r['hour']] = $r['reason'];
        }
        $st = $pdo->prepare("SELECT bs.hour, b.*, u.name AS player_name, u.phone AS player_phone
            FROM booking_slots bs JOIN bookings b ON b.id = bs.booking_id JOIN users u ON u.id = b.player_id
            WHERE bs.court_id = ? AND bs.slot_date = ? AND b.status IN ('pending_payment','confirmed','completed','no_show')");
        $st->execute([$courtId, $date]);
        $booked = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $booked[(int)$r['hour']] = self::shape($r, $now);
        }
        $hours = range((int)$court['open_hour'], (int)$court['close_hour'] - 1);
        $hours = array_values(array_unique(array_merge($hours, array_keys($booked))));
        sort($hours);
        $out = [];
        foreach ($hours as $h) {
            $row = ['hour' => $h, 'label' => Slots::hourLabel($h), 'state' => 'free'];
            if (isset($booked[$h])) {
                $row['state'] = 'booked';
                $row['booking'] = $booked[$h];
            } elseif (array_key_exists($h, $blocked)) {
                $row['state'] = 'blocked';
                $row['reason'] = $blocked[$h];
            }
            $out[] = $row;
        }
        return ['court' => ['id' => (int)$court['id'], 'name' => $court['name']], 'date' => $date, 'hours' => $out];
    }

    public static function block(PDO $pdo, int $ownerId, int $courtId, string $date, int $hour, ?string $reason, DateTimeImmutable $now): void {
        $court = self::requireCourt($pdo, $ownerId, $courtId);
        self::checkDate($date);
        $window = Slots::window($now);
        if ($date < $window[0] || $date > $window[count($window) - 1]) {
            self::bad('Date must be within the next 7 days');
        }
        if ($hour < (int)$court['open_hour'] || $hour >= (int)$court['close_hour']) {
            self::bad('That hour is outside opening hours');
        }
        if (Bookings::startAt($date, $hour, $now) <= $now) {
            self::bad('That hour has already started');
        }
        $reason = $reason === null ? null : trim($reason);
        if ($reason === '') {
            $reason = null;
        }
        if ($reason !== null && mb_strlen($reason) > 255) {
            self::bad('Reason must be at most 255 characters');
        }
        Bookings::expireHolds($pdo, $now);
        $pdo->beginTransaction();
        try {
            // Serialise with Bookings::create, which share-locks this court row before reading blocked_slots.
            $st = $pdo->prepare('SELECT arena_id FROM courts WHERE id = ? AND active = 1 FOR UPDATE');
            $st->execute([$courtId]);
            $arenaId = $st->fetchColumn();
            if ($arenaId === false) {
                self::forbidden('court'); // hidden since the check above
            }
            // Re-read hours under the lock: an arena edit may have landed since $court was read.
            $st = $pdo->prepare('SELECT open_hour, close_hour FROM arenas WHERE id = ?');
            $st->execute([$arenaId]);
            $hrs = $st->fetch(PDO::FETCH_ASSOC);
            if ($hour < (int)$hrs['open_hour'] || $hour >= (int)$hrs['close_hour']) {
                self::bad('That hour is outside opening hours');
            }
            $st = $pdo->prepare('SELECT COUNT(*) FROM booking_slots WHERE court_id = ? AND slot_date = ? AND hour = ? FOR UPDATE');
            $st->execute([$courtId, $date, $hour]);
            if ((int)$st->fetchColumn() > 0) {
                throw new ApiError('slot_taken', 'That hour is already booked or held', 409);
            }
            $pdo->prepare('INSERT INTO blocked_slots (court_id, slot_date, hour, reason) VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE reason = VALUES(reason)')->execute([$courtId, $date, $hour, $reason]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function unblock(PDO $pdo, int $ownerId, int $courtId, string $date, int $hour): void {
        self::requireCourt($pdo, $ownerId, $courtId);
        self::checkDate($date);
        $pdo->prepare('DELETE FROM blocked_slots WHERE court_id = ? AND slot_date = ? AND hour = ?')->execute([$courtId, $date, $hour]);
    }

    /** Locks the booking row; forbidden unless it is on one of the owner's arenas. Must run inside a transaction. */
    private static function lockBooking(PDO $pdo, int $ownerId, int $bookingId): array {
        // Lock only the booking row: a join would also X-lock the court and arena rows, which blocks
        // Bookings::create's court share-lock and inverts the lock order (court before booking).
        $st = $pdo->prepare('SELECT b.* FROM bookings b
            WHERE b.id = ? AND EXISTS (SELECT 1 FROM courts c JOIN arenas a ON a.id = c.arena_id WHERE c.id = b.court_id AND a.owner_id = ?)
            FOR UPDATE');
        $st->execute([$bookingId, $ownerId]);
        $b = $st->fetch(PDO::FETCH_ASSOC);
        if (!$b) {
            self::forbidden('booking');
        }
        return $b;
    }

    /** Runs $fn($booking) with the booking locked, in a transaction. */
    private static function withBooking(PDO $pdo, int $ownerId, int $bookingId, DateTimeImmutable $now, callable $fn): mixed {
        Bookings::expireHolds($pdo, $now);
        $pdo->beginTransaction();
        try {
            $r = $fn(self::lockBooking($pdo, $ownerId, $bookingId));
            $pdo->commit();
            return $r;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function cancel(PDO $pdo, int $ownerId, int $bookingId, DateTimeImmutable $now, Payments\Gateway $g): array {
        return self::withBooking($pdo, $ownerId, $bookingId, $now, function (array $b) use ($pdo, $g, $now, $bookingId) {
            if ($b['status'] !== 'confirmed') {
                self::badState('This booking can no longer be cancelled');
            }
            if (Bookings::startAt((string)$b['slot_date'], self::firstHour($b), $now) <= $now) {
                self::badState('This game has already started');
            }
            $st = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN type = 'charge' THEN amount_rs ELSE -amount_rs END), 0)
                FROM payments WHERE booking_id = ? AND status = 'success'");
            $st->execute([$bookingId]);
            $amount = max(0, (int)$st->fetchColumn());
            $pdo->prepare("UPDATE bookings SET status = 'cancelled', cancelled_by = 'owner' WHERE id = ?")->execute([$bookingId]);
            $pdo->prepare('DELETE FROM booking_slots WHERE booking_id = ?')->execute([$bookingId]);
            $refund = Payments::refund($pdo, $g, $bookingId, $amount);
            $out = ['refunded_rs' => $refund === 'success' ? $amount : 0, 'refund' => $refund];
            if ($refund === 'failed') {
                $out['owed_rs'] = $amount; // recorded as a failed refund row, needs manual follow-up
            }
            Notify::bookingEvent($pdo, $bookingId, 'cancelled_by_owner', ['refund_rs' => $out['refunded_rs'] + ($out['owed_rs'] ?? 0), 'refund_status' => $refund]);
            return $out;
        });
    }

    public static function mark(PDO $pdo, int $ownerId, int $bookingId, string $to, DateTimeImmutable $now): void {
        if ($to !== 'completed' && $to !== 'no_show') {
            self::bad('Mark a booking as completed or no_show');
        }
        self::withBooking($pdo, $ownerId, $bookingId, $now, function (array $b) use ($pdo, $to, $now, $bookingId) {
            $from = $b['status'];
            if ($from === 'confirmed') {
                if (Bookings::startAt((string)$b['slot_date'], self::firstHour($b), $now) > $now) {
                    self::badState('This game has not started yet');
                }
            } elseif (!(($from === 'completed' && $to === 'no_show') || ($from === 'no_show' && $to === 'completed'))) {
                self::badState('This booking cannot be marked ' . $to);
            }
            $pdo->prepare('UPDATE bookings SET status = ? WHERE id = ?')->execute([$to, $bookingId]);
            if ($to === 'no_show') {
                $pdo->prepare('UPDATE users SET no_show_count = no_show_count + 1 WHERE id = ?')->execute([$b['player_id']]);
                $st = $pdo->prepare('SELECT id FROM reviews WHERE booking_id = ?');
                $st->execute([$bookingId]);
                $rid = $st->fetchColumn();
                if ($rid !== false) {
                    Reviews::setHidden($pdo, (int)$rid, true);
                }
                Notify::bookingEvent($pdo, $bookingId, 'no_show');
            } elseif ($from === 'no_show') {
                $pdo->prepare('UPDATE users SET no_show_count = GREATEST(no_show_count - 1, 0) WHERE id = ?')->execute([$b['player_id']]);
            }
            return null;
        });
    }

    public static function cash(PDO $pdo, int $ownerId, int $bookingId, bool $received, DateTimeImmutable $now): void {
        self::withBooking($pdo, $ownerId, $bookingId, $now, function (array $b) use ($pdo, $received, $bookingId) {
            if ($b['payment_mode'] !== 'ground' || !in_array($b['status'], ['confirmed', 'completed'], true)) {
                self::badState('Cash can only be recorded on confirmed pay-at-ground bookings');
            }
            $pdo->prepare('UPDATE bookings SET cash_received = ? WHERE id = ?')->execute([$received ? 1 : 0, $bookingId]);
            return null;
        });
    }

    /** @param array $f status, from, to (Y-m-d), court_id */
    public static function bookings(PDO $pdo, int $ownerId, int $arenaId, array $f, int $page, DateTimeImmutable $now): array {
        Owner::requireArena($pdo, $ownerId, $arenaId);
        Bookings::expireHolds($pdo, $now);
        $where = ['c.arena_id = ?'];
        $args = [$arenaId];
        $status = $f['status'] ?? null;
        if ($status !== null && $status !== '') {
            if (!is_string($status) || !in_array($status, self::STATUSES, true)) {
                self::bad('Unknown status');
            }
            $where[] = 'b.status = ?';
            $args[] = $status;
        }
        foreach (['from' => '>=', 'to' => '<='] as $k => $op) {
            $v = $f[$k] ?? null;
            if ($v !== null && $v !== '') {
                if (!is_string($v)) {
                    self::bad("Invalid $k date");
                }
                self::checkDate($v);
                $where[] = "b.slot_date $op ?";
                $args[] = $v;
            }
        }
        $cid = $f['court_id'] ?? null;
        if ($cid !== null && $cid !== '') {
            if (!is_int($cid) && !(is_string($cid) && ctype_digit($cid))) {
                self::bad('Invalid court');
            }
            $st = $pdo->prepare('SELECT COUNT(*) FROM courts WHERE id = ? AND arena_id = ?');
            $st->execute([(int)$cid, $arenaId]);
            if ((int)$st->fetchColumn() !== 1) {
                self::forbidden('court');
            }
            $where[] = 'b.court_id = ?';
            $args[] = (int)$cid;
        }
        $w = implode(' AND ', $where);
        $st = $pdo->prepare("SELECT COUNT(*) FROM bookings b JOIN courts c ON c.id = b.court_id WHERE $w");
        $st->execute($args);
        $total = (int)$st->fetchColumn();
        $page = min(max(1, $page), 100000); // keeps OFFSET an int
        $offset = ($page - 1) * self::PER_PAGE;
        $st = $pdo->prepare("SELECT b.*, CONCAT(s.name, ', ', c.name) AS court_name, u.name AS player_name, u.phone AS player_phone
            FROM bookings b JOIN courts c ON c.id = b.court_id JOIN sports s ON s.id = c.sport_id JOIN users u ON u.id = b.player_id
            WHERE $w ORDER BY b.slot_date DESC, CAST(SUBSTRING_INDEX(b.hours, ',', 1) AS UNSIGNED) DESC, b.id DESC
            LIMIT " . self::PER_PAGE . " OFFSET $offset");
        $st->execute($args);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $hours = $r['hours'] === '' ? [] : array_map('intval', explode(',', $r['hours']));
            $labels = array_map([Slots::class, 'hourLabel'], $hours);
            $out[] = self::shape($r, $now) + [
                'court_id' => (int)$r['court_id'], 'court_name' => $r['court_name'], 'slot_date' => $r['slot_date'], 'hours' => $hours,
                'label' => implode(', ', $labels), 'cancelled_by' => $r['cancelled_by'],
            ];
        }
        $st = $pdo->prepare('SELECT c.id, c.name, c.active, s.name AS sport_name FROM courts c JOIN sports s ON s.id = c.sport_id WHERE c.arena_id = ? ORDER BY c.id');
        $st->execute([$arenaId]);
        $courts = array_map(fn($c) => ['id' => (int)$c['id'], 'name' => $c['name'], 'sport_name' => $c['sport_name'], 'active' => (int)$c['active'] === 1], $st->fetchAll(PDO::FETCH_ASSOC));
        return ['bookings' => $out, 'total' => $total, 'page' => $page, 'per_page' => self::PER_PAGE, 'courts' => $courts];
    }
}
