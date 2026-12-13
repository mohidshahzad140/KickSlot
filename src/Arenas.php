<?php
class Arenas {
    /** Player-facing arena filter; needs the arenas table aliased as a. Hides unapproved arenas and those of banned owners. */
    public const LIVE = "a.status = 'approved' AND NOT EXISTS (SELECT 1 FROM users ow WHERE ow.id = a.owner_id AND ow.banned = 1)";

    private static function facilities(string $csv): array {
        return array_values(array_filter(array_map('trim', explode(',', $csv)), fn($s) => $s !== ''));
    }

    public static function search(PDO $pdo, array $f, DateTimeImmutable $now): array {
        $date = (string)($f['date'] ?? Slots::window($now)[0]);
        if (!in_array($date, Slots::window($now), true)) {
            throw new ApiError('bad_date', 'Date must be within the next 7 days');
        }
        $cityId = isset($f['city_id']) && $f['city_id'] !== '' ? (int)$f['city_id']
            : (int)$pdo->query('SELECT MIN(id) FROM cities WHERE active = 1')->fetchColumn();
        $sportId = null;
        $slug = trim((string)($f['sport'] ?? ''));
        if ($slug !== '') {
            $sport = Sports::bySlug($pdo, $slug);
            if (!$sport) {
                throw new ApiError('bad_request', 'Unknown sport', 400);
            }
            $sportId = $sport['id'];
        }
        $cf = $sportId === null ? '' : ' AND sport_id = ' . (int)$sportId;
        $sql = "SELECT a.id, a.name, a.facilities, a.rating_avg, a.rating_count, a.google_rating, a.google_count, a.lat, a.lng, ar.name AS area, ci.name AS city,
                    (SELECT MIN(base_price) FROM courts WHERE arena_id = a.id AND active = 1$cf) AS min_price
                FROM arenas a JOIN areas ar ON ar.id = a.area_id JOIN cities ci ON ci.id = ar.city_id
                WHERE " . Arenas::LIVE . " AND ci.active = 1 AND ci.id = ?";
        $args = [$cityId];
        if (!empty($f['area_id'])) {
            $sql .= ' AND a.area_id = ?';
            $args[] = (int)$f['area_id'];
        }
        $sql .= ' HAVING min_price IS NOT NULL';
        if (isset($f['max_price']) && $f['max_price'] !== '') {
            $sql .= ' AND min_price <= ?';
            $args[] = (int)$f['max_price'];
        }
        $sql .= ' ORDER BY a.rating_avg DESC, a.id';
        $st = $pdo->prepare($sql);
        $st->execute($args);
        $facility = trim((string)($f['facility'] ?? ''));
        $courtSt = $pdo->prepare('SELECT id FROM courts WHERE arena_id = ? AND active = 1' . $cf);
        $sportsByArena = [];
        foreach ($pdo->query('SELECT DISTINCT c.arena_id, s.slug, s.sort, s.id FROM courts c JOIN sports s ON s.id = c.sport_id
            WHERE c.active = 1 ORDER BY s.sort, s.id')->fetchAll(PDO::FETCH_ASSOC) as $sr) {
            $sportsByArena[(int)$sr['arena_id']][] = $sr['slug'];
        }
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $fac = self::facilities((string)$r['facilities']);
            if ($facility !== '' && !in_array($facility, $fac, true)) {
                continue;
            }
            $courtSt->execute([$r['id']]);
            $free = 0;
            foreach ($courtSt->fetchAll(PDO::FETCH_COLUMN) as $cid) {
                foreach (Slots::grid($pdo, (int)$cid, $date, $now) as $slot) {
                    if ($slot['status'] === 'free') {
                        $free++;
                    }
                }
            }
            $out[] = [
                'id' => (int)$r['id'], 'name' => $r['name'], 'area' => $r['area'], 'city' => $r['city'],
                'min_price' => (int)$r['min_price'], 'rating_avg' => (float)$r['rating_avg'],
                'rating_count' => (int)$r['rating_count'], 'google_rating' => $r['google_rating'] === null ? null : (float)$r['google_rating'], 'google_count' => $r['google_count'] === null ? null : (int)$r['google_count'], 'facilities' => $fac, 'free_slots' => $free, 'sports' => $sportsByArena[(int)$r['id']] ?? [],
                'lat' => $r['lat'] === null ? null : (float)$r['lat'], 'lng' => $r['lng'] === null ? null : (float)$r['lng'],
            ];
        }
        $sort = (string)($f['sort'] ?? 'popular');
        usort($out, function ($x, $y) use ($sort) {
            $c = match ($sort) {
                'cheapest' => $x['min_price'] <=> $y['min_price'],
                'free' => $y['free_slots'] <=> $x['free_slots'],
                default => ($y['rating_avg'] * log($y['rating_count'] + 1)) <=> ($x['rating_avg'] * log($x['rating_count'] + 1)),
            };
            return $c !== 0 ? $c : strcmp($x['name'], $y['name']);
        });
        return $out;
    }

    /** Areas of the active city plus the API's 7-day operating window, for the search filters. */
    public static function areas(PDO $pdo, DateTimeImmutable $now): array {
        $st = $pdo->query("SELECT ar.id, ar.name,
                (SELECT COUNT(*) FROM arenas a WHERE a.area_id = ar.id AND " . Arenas::LIVE . ") AS arena_count,
                (SELECT MIN(c.base_price) FROM courts c JOIN arenas a ON a.id = c.arena_id
                    WHERE a.area_id = ar.id AND " . Arenas::LIVE . " AND c.active = 1) AS min_price
            FROM areas ar JOIN cities ci ON ci.id = ar.city_id
            WHERE ci.active = 1 AND ci.id = (SELECT MIN(id) FROM cities WHERE active = 1) ORDER BY ar.name");
        $areas = array_map(fn($r) => [
            'id' => (int)$r['id'], 'name' => $r['name'], 'arena_count' => (int)$r['arena_count'],
            'min_price' => $r['min_price'] === null ? null : (int)$r['min_price'],
        ], $st->fetchAll(PDO::FETCH_ASSOC));
        return ['areas' => $areas, 'dates' => Slots::window($now)];
    }

    /** $sport (slug, optional): similar arenas' min_price is then taken over that sport's active courts. An unknown slug is ignored. */
    public static function detail(PDO $pdo, int $id, ?string $sport = null): array {
        $st = $pdo->prepare("SELECT a.*, ar.name AS area, ci.name AS city FROM arenas a
            JOIN areas ar ON ar.id = a.area_id JOIN cities ci ON ci.id = ar.city_id
            WHERE a.id = ? AND " . Arenas::LIVE);
        $st->execute([$id]);
        $a = $st->fetch(PDO::FETCH_ASSOC);
        if (!$a) {
            throw new ApiError('not_found', 'Arena not found', 404);
        }
        $a['facilities'] = self::facilities((string)$a['facilities']);
        $st = $pdo->prepare('SELECT c.*, s.slug AS sport_slug, s.name AS sport_name, s.unit FROM courts c JOIN sports s ON s.id = c.sport_id
            WHERE c.arena_id = ? AND c.active = 1 ORDER BY c.id');
        $st->execute([$id]);
        $a['courts'] = $st->fetchAll(PDO::FETCH_ASSOC);
        $st = $pdo->prepare('SELECT path FROM arena_photos WHERE arena_id = ? ORDER BY id');
        $st->execute([$id]);
        $a['photos'] = $st->fetchAll(PDO::FETCH_COLUMN);
        $st = $pdo->prepare('SELECT DISTINCT s.slug, s.name, s.unit, s.sort, s.id FROM courts c JOIN sports s ON s.id = c.sport_id
            WHERE c.arena_id = ? AND c.active = 1 ORDER BY s.sort, s.id');
        $st->execute([$id]);
        $a['sports'] = array_map(fn($r) => ['slug' => $r['slug'], 'name' => $r['name'], 'unit' => $r['unit']], $st->fetchAll(PDO::FETCH_ASSOC));
        foreach (['lat', 'lng'] as $k) {
            $a[$k] = $a[$k] === null ? null : (float)$a[$k];
        }
        $a['google_rating'] = $a['google_rating'] === null ? null : (float)$a['google_rating'];
        $a['google_count'] = $a['google_count'] === null ? null : (int)$a['google_count'];
        $mine = $pdo->prepare('SELECT MIN(base_price) FROM courts WHERE arena_id = ? AND active = 1');
        $mine->execute([$id]);
        $myPrice = (int)$mine->fetchColumn();
        $sp = $sport !== null && $sport !== '' ? Sports::bySlug($pdo, $sport) : null;
        // With a sport, the price is that sport's cheapest court; arenas without it keep their overall minimum.
        $price = $sp ? 'COALESCE(MIN(CASE WHEN c.sport_id = ' . (int)$sp['id'] . ' THEN c.base_price END), MIN(c.base_price))' : 'MIN(c.base_price)';
        $st = $pdo->prepare("SELECT a.id, a.name, ar.name AS area, $price AS min_price
            FROM arenas a JOIN areas ar ON ar.id = a.area_id JOIN courts c ON c.arena_id = a.id
            WHERE " . Arenas::LIVE . " AND c.active = 1 AND a.id <> ?
            GROUP BY a.id, a.name, ar.name, a.area_id
            ORDER BY EXISTS (SELECT 1 FROM courts c2 JOIN courts c3 ON c3.sport_id = c2.sport_id AND c3.active = 1
                    WHERE c2.arena_id = a.id AND c2.active = 1 AND c3.arena_id = ?) DESC, (a.area_id = ?) DESC, ABS(MIN(c.base_price) - ?), a.name LIMIT 3");
        $st->execute([$id, $id, $a['area_id'], $myPrice]);
        $a['similar'] = array_map(fn($r) => [
            'id' => (int)$r['id'], 'name' => $r['name'], 'area' => $r['area'], 'min_price' => (int)$r['min_price'],
        ], $st->fetchAll(PDO::FETCH_ASSOC));
        unset($a['reject_reason']);
        return $a;
    }
}
