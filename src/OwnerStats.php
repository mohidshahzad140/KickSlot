<?php
class OwnerStats {
    private const DAYS = ['today' => 1, '7d' => 7, '30d' => 30];
    private const COUNTED = "'confirmed','completed','no_show'";

    public static function dashboard(PDO $pdo, int $ownerId, int $arenaId, string $period, DateTimeImmutable $now): array {
        $arena = Owner::requireArena($pdo, $ownerId, $arenaId);
        if (!isset(self::DAYS[$period])) {
            throw new ApiError('bad_request', 'period must be today, 7d or 30d');
        }
        $days = self::DAYS[$period];
        $to = Slots::window($now)[0];
        $from = (new DateTimeImmutable($to))->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
        Bookings::expireHolds($pdo, $now);

        // Counted bookings in the period.
        $st = $pdo->prepare('SELECT b.hours, b.payment_mode, b.cash_received, b.due_at_ground_rs
            FROM bookings b JOIN courts c ON c.id = b.court_id
            WHERE c.arena_id = ? AND b.slot_date BETWEEN ? AND ? AND b.status IN (' . self::COUNTED . ')');
        $st->execute([$arenaId, $from, $to]);
        $bookings = 0;
        $hours = 0;
        $cash = 0;
        $perHour = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $bookings++;
            foreach (array_filter(explode(',', (string)$r['hours']), fn($h) => $h !== '') as $h) {
                $hours++;
                $perHour[(int)$h] = ($perHour[(int)$h] ?? 0) + 1;
            }
            if ($r['payment_mode'] === 'ground' && (int)$r['cash_received'] === 1) {
                $cash += (int)$r['due_at_ground_rs'];
            }
        }

        // Online money: successful charges minus successful refunds, any booking status, attributed by slot_date.
        $st = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN p.type = 'charge' THEN p.amount_rs ELSE -p.amount_rs END), 0)
            FROM payments p JOIN bookings b ON b.id = p.booking_id JOIN courts c ON c.id = b.court_id
            WHERE c.arena_id = ? AND b.slot_date BETWEEN ? AND ? AND p.status = 'success'");
        $st->execute([$arenaId, $from, $to]);
        $revenue = (int)$st->fetchColumn() + $cash;

        $st = $pdo->prepare('SELECT COUNT(*) FROM courts WHERE arena_id = ? AND active = 1');
        $st->execute([$arenaId]);
        $courts = (int)$st->fetchColumn();
        $open = (int)$arena['open_hour'];
        $close = (int)$arena['close_hour'];
        $capacity = ($close - $open) * $courts * $days;
        $occupancy = $capacity > 0 ? min(100, (int)round($hours / $capacity * 100)) : 0;

        $busiest = [];
        for ($h = $open; $h < $close; $h++) {
            $busiest[] = ['hour' => $h, 'label' => Slots::hourLabel($h), 'booked' => $perHour[$h] ?? 0];
        }

        return [
            'period' => $period, 'from' => $from, 'to' => $to, 'bookings' => $bookings, 'hours' => $hours,
            'revenue_rs' => $revenue, 'occupancy_pct' => $occupancy, 'busiest' => $busiest,
            'upcoming' => self::upcoming($pdo, $arenaId, $now),
            'status' => $arena['status'], 'reject_reason' => $arena['reject_reason'],
        ];
    }

    private static function upcoming(PDO $pdo, int $arenaId, DateTimeImmutable $now): array {
        // Hours run to 29, so a booking dated yesterday can still start after midnight today.
        $since = $now->modify('-2 days')->format('Y-m-d');
        $st = $pdo->prepare("SELECT b.id, b.slot_date, b.hours, b.status, CONCAT(s.name, ', ', c.name) AS court_name, u.name AS player_name
            FROM bookings b JOIN courts c ON c.id = b.court_id JOIN sports s ON s.id = c.sport_id JOIN users u ON u.id = b.player_id
            WHERE c.arena_id = ? AND b.status IN ('pending_payment','confirmed') AND b.slot_date >= ?");
        $st->execute([$arenaId, $since]);
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $hours = array_map('intval', explode(',', (string)$r['hours']));
            $start = Bookings::startAt((string)$r['slot_date'], min($hours), $now);
            if ($start >= $now) {
                $rows[] = [$start->getTimestamp(), (int)$r['id'], [
                    'id' => (int)$r['id'], 'court_name' => $r['court_name'], 'slot_date' => $r['slot_date'],
                    'label' => implode(', ', array_map([Slots::class, 'hourLabel'], $hours)),
                    'player_name' => $r['player_name'], 'status' => $r['status'],
                ]];
            }
        }
        usort($rows, fn($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        return array_map(fn($r) => $r[2], array_slice($rows, 0, 5));
    }
}
