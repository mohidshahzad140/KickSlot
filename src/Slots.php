<?php
class Slots {
    public static function hourPrice(array $court, int $hour): int {
        if ($court['peak_price'] !== null && $court['peak_start'] !== null && $court['peak_end'] !== null
            && $hour >= (int)$court['peak_start'] && $hour < (int)$court['peak_end']) {
            return (int)$court['peak_price'];
        }
        return (int)$court['base_price'];
    }

    public static function hourLabel(int $hour): string {
        $h = $hour % 24;
        $h12 = $h % 12 === 0 ? 12 : $h % 12;
        return $h12 . ' ' . ($h < 12 ? 'AM' : 'PM');
    }

    /** @return string[] 7 Y-m-d dates starting at the operating day of $now. */
    public static function window(DateTimeImmutable $now): array {
        $out = [];
        // Operating day: hours 24-29 belong to the previous calendar date until 6 AM.
        $start = $now->modify('-6 hours')->setTime(0, 0);
        for ($i = 0; $i < 7; $i++) {
            $out[] = $start->modify("+$i day")->format('Y-m-d');
        }
        return $out;
    }

    public static function grid(PDO $pdo, int $courtId, string $date, DateTimeImmutable $now, ?int $viewerId = null): array {
        if (!in_array($date, self::window($now), true)) {
            throw new ApiError('bad_date', 'Date must be within the next 7 days');
        }
        Bookings::expireHolds($pdo, $now);
        $st = $pdo->prepare("SELECT c.*, a.open_hour, a.close_hour FROM courts c JOIN arenas a ON a.id = c.arena_id WHERE c.id = ? AND c.active = 1 AND " . Arenas::LIVE);
        $st->execute([$courtId]);
        $court = $st->fetch(PDO::FETCH_ASSOC);
        if (!$court) {
            throw new ApiError('not_found', 'Court not found', 404);
        }
        $st = $pdo->prepare('SELECT hour FROM blocked_slots WHERE court_id = ? AND slot_date = ?');
        $st->execute([$courtId, $date]);
        $blocked = array_flip($st->fetchAll(PDO::FETCH_COLUMN));
        $st = $pdo->prepare("SELECT bs.hour, b.player_id, b.status FROM booking_slots bs JOIN bookings b ON b.id = bs.booking_id
            WHERE bs.court_id = ? AND bs.slot_date = ?
            AND b.status IN ('pending_payment','confirmed','completed','no_show')");
        $st->execute([$courtId, $date]);
        $taken = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $taken[(int)$r['hour']] = $r;
        }
        $midnight = new DateTimeImmutable($date . ' 00:00:00', $now->getTimezone());
        $out = [];
        for ($h = (int)$court['open_hour']; $h < (int)$court['close_hour']; $h++) {
            if ($midnight->modify("+$h hours") <= $now) {
                $status = 'past';
            } elseif (isset($blocked[$h])) {
                $status = 'blocked';
            } elseif (isset($taken[$h])) {
                $t = $taken[$h];
                if ($viewerId !== null && (int)$t['player_id'] === $viewerId) {
                    $status = 'mine';
                } else {
                    $status = $t['status'] === 'pending_payment' ? 'held' : 'booked';
                }
            } else {
                $status = 'free';
            }
            $out[] = ['hour' => $h, 'label' => self::hourLabel($h), 'price' => self::hourPrice($court, $h), 'status' => $status];
        }
        return $out;
    }
}
