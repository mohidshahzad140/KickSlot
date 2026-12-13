<?php
class Stats {
    /** Occupied slots per hour (10..25) across approved arenas over the 7-day window. No player data. */
    public static function busiestHours(PDO $pdo, DateTimeImmutable $now): array {
        $dates = Slots::window($now);
        $in = implode(',', array_fill(0, count($dates), '?'));
        $st = $pdo->prepare("SELECT bs.hour, COUNT(*) AS n
            FROM booking_slots bs
            JOIN bookings b ON b.id = bs.booking_id
            JOIN courts c ON c.id = bs.court_id
            JOIN arenas a ON a.id = c.arena_id
            WHERE " . Arenas::LIVE . "
              AND b.status IN ('pending_payment','confirmed','completed','no_show')
              AND bs.slot_date IN ($in)
            GROUP BY bs.hour");
        $st->execute($dates);
        $counts = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $counts[(int)$r['hour']] = (int)$r['n'];
        }
        $out = [];
        for ($h = 10; $h <= 25; $h++) {
            $out[] = ['hour' => $h, 'label' => Slots::hourLabel($h), 'booked' => $counts[$h] ?? 0];
        }
        return $out;
    }

    /** Approved arenas, cheapest first. */
    public static function prices(PDO $pdo): array {
        $rows = $pdo->query("SELECT a.id, a.name, MIN(c.base_price) AS min_price, MAX(c.peak_price) AS peak_price
            FROM arenas a JOIN courts c ON c.arena_id = a.id
            WHERE " . Arenas::LIVE . " AND c.active = 1
            GROUP BY a.id, a.name
            ORDER BY min_price ASC, a.id ASC")->fetchAll(PDO::FETCH_ASSOC);
        return array_map(fn($r) => [
            'arena_id' => (int)$r['id'],
            'name' => $r['name'],
            'min_price' => (int)$r['min_price'],
            'peak_price' => $r['peak_price'] === null ? null : (int)$r['peak_price'],
        ], $rows);
    }
    /** One row per sport with a live court: cheapest base price to highest hourly price (peak or base). */
    public static function sportPrices(PDO $pdo): array {
        $rows = $pdo->query("SELECT s.slug, s.name, MIN(c.base_price) AS lo, MAX(GREATEST(c.base_price, COALESCE(c.peak_price, 0))) AS hi
            FROM courts c JOIN sports s ON s.id = c.sport_id JOIN arenas a ON a.id = c.arena_id
            WHERE " . Arenas::LIVE . " AND c.active = 1
            GROUP BY s.id, s.slug, s.name, s.sort
            ORDER BY lo ASC, s.sort ASC")->fetchAll(PDO::FETCH_ASSOC);
        return array_map(fn($r) => ["slug" => $r["slug"], "name" => $r["name"], "min" => (int)$r["lo"], "max" => (int)$r["hi"]], $rows);
    }
}