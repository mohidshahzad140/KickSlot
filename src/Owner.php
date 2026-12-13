<?php
class Owner {
    public const FACILITIES = ['Floodlights', 'Parking', 'Changing room', 'Cafe'];

    private static function bad(string $msg): never {
        throw new ApiError('bad_request', $msg);
    }

    /** Arena row if it belongs to the owner, else forbidden (same answer as a nonexistent id). */
    public static function requireArena(PDO $pdo, int $ownerId, int $arenaId): array {
        $st = $pdo->prepare('SELECT * FROM arenas WHERE id = ? AND owner_id = ?');
        $st->execute([$arenaId, $ownerId]);
        $a = $st->fetch(PDO::FETCH_ASSOC);
        if (!$a) {
            throw new ApiError('forbidden', 'This arena is not yours', 403);
        }
        return $a;
    }

    public static function arenasFor(PDO $pdo, int $ownerId): array {
        $st = $pdo->prepare('SELECT a.id, a.name, a.status, a.reject_reason, ar.name AS area
            FROM arenas a JOIN areas ar ON ar.id = a.area_id WHERE a.owner_id = ? ORDER BY a.id');
        $st->execute([$ownerId]);
        return array_map(fn($r) => ['id' => (int)$r['id']] + $r, $st->fetchAll(PDO::FETCH_ASSOC));
    }

    public static function arenaFor(PDO $pdo, int $ownerId, int $arenaId): array {
        $a = self::requireArena($pdo, $ownerId, $arenaId);
        $st = $pdo->prepare('SELECT name FROM areas WHERE id = ?');
        $st->execute([$a['area_id']]);
        $a['area'] = $st->fetchColumn();
        $st = $pdo->prepare('SELECT c.*, s.name AS sport_name FROM courts c JOIN sports s ON s.id = c.sport_id WHERE c.arena_id = ? AND c.active = 1 ORDER BY c.id');
        $st->execute([$arenaId]);
        $a['courts'] = $st->fetchAll(PDO::FETCH_ASSOC);
        $st = $pdo->prepare('SELECT id, path FROM arena_photos WHERE arena_id = ? ORDER BY id');
        $st->execute([$arenaId]);
        $a['photos'] = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach (['lat', 'lng'] as $k) {
            $a[$k] = $a[$k] === null ? null : (float)$a[$k];
        }
        return $a;
    }

    private static function str(array $in, string $key, int $max, bool $required = false, int $min = 0): ?string {
        $v = $in[$key] ?? null;
        if ($v === null || (is_string($v) && trim($v) === '')) {
            if ($required) {
                self::bad("$key is required");
            }
            return null;
        }
        if (!is_string($v)) {
            self::bad("$key must be text");
        }
        $v = trim($v);
        $len = mb_strlen($v);
        if ($len < $min || $len > $max) {
            self::bad("$key must be " . ($min > 0 ? "$min-$max" : "at most $max") . ' characters');
        }
        return $v;
    }

    private static function int(array $in, string $key): int {
        $v = $in[$key] ?? null;
        if (is_string($v) && preg_match('/^\d+$/', $v)) {
            $v = (int)$v;
        }
        if (!is_int($v)) {
            self::bad("$key must be a whole number");
        }
        return $v;
    }

    /** Normalised arena fields (no status/owner), or bad_request. */
    private static function validateArena(PDO $pdo, array $in): array {
        $name = self::str($in, 'name', 120, true, 3);
        $areaId = self::int($in, 'area_id');
        $st = $pdo->prepare('SELECT COUNT(*) FROM areas ar JOIN cities ci ON ci.id = ar.city_id WHERE ar.id = ? AND ci.active = 1');
        $st->execute([$areaId]);
        if ((int)$st->fetchColumn() !== 1) {
            self::bad('Pick an area in an active city');
        }
        $phone = self::str($in, 'phone', 30, true);
        if (!preg_match('/^(03\d{9}|041\d{7})$/', $phone)) {
            self::bad('Phone must look like 03001234567 or a landline like 0412696670');
        }
        $wa = self::str($in, 'whatsapp', 20);
        if ($wa !== null && !preg_match('/^03\d{9}$/', $wa)) {
            self::bad('WhatsApp must look like 03001234567');
        }
        $map = self::str($in, 'map_url', 500);
        if ($map !== null && !preg_match('~^https?://~i', $map)) {
            self::bad('Map link must start with http:// or https://');
        }
        $lat = $in['lat'] ?? null;
        $lng = $in['lng'] ?? null;
        $link = array_key_exists('link_url', $in) ? self::cleanUrl($in['link_url']) : false;
        $noLat = $lat === null || $lat === '';
        $noLng = $lng === null || $lng === '';
        if ($noLat !== $noLng) {
            self::bad('Give both latitude and longitude, or neither');
        }
        if ($noLat) {
            $lat = $lng = null;
        } else {
            if (!is_numeric($lat) || !is_numeric($lng) || $lat < 23 || $lat > 37 || $lng < 60 || $lng > 78) {
                self::bad('Location must be inside Pakistan');
            }
            $lat = (float)$lat;
            $lng = (float)$lng;
        }
        $open = self::int($in, 'open_hour');
        $close = self::int($in, 'close_hour');
        if ($open < 0 || $open > 23) {
            self::bad('Opening hour must be 0-23');
        }
        if ($close <= $open || $close > min($open + 24, 30)) {
            self::bad('Closing hour must be after opening, within 24 hours, and no later than 6 AM');
        }
        $fac = $in['facilities'] ?? [];
        if (!is_array($fac)) {
            self::bad('facilities must be a list');
        }
        foreach ($fac as $f) {
            if (!is_string($f) || !in_array($f, self::FACILITIES, true)) {
                self::bad('Unknown facility');
            }
        }
        $out = [
            'name' => $name, 'area_id' => $areaId, 'address' => self::str($in, 'address', 255),
            'map_url' => $map, 'phone' => $phone, 'whatsapp' => $wa,
            'description' => self::str($in, 'description', 1000), 'lat' => $lat, 'lng' => $lng,
            'facilities' => implode(',', array_values(array_unique($fac))), 'open_hour' => $open, 'close_hour' => $close,
        ];
        if ($link !== false) {
            $out['link_url'] = $link; // only touched when the caller sent it
        }
        return $out;
    }

    /** Empty -> null; otherwise an http/https URL of at most 500 chars, else bad_request. */
    public static function cleanUrl(mixed $v): ?string {
        if ($v === null || (is_string($v) && trim($v) === '')) {
            return null;
        }
        if (!is_string($v)) {
            self::bad('Link must be text');
        }
        $v = trim($v);
        $scheme = strtolower((string)parse_url($v, PHP_URL_SCHEME));
        if (mb_strlen($v) > 500 || !in_array($scheme, ['http', 'https'], true) || (string)parse_url($v, PHP_URL_HOST) === '') {
            self::bad('Link must be a web address starting with http:// or https:// (max 500 characters)');
        }
        return $v;
    }

    private static function requireSport(PDO $pdo, int $sportId): void {
        $st = $pdo->prepare('SELECT COUNT(*) FROM sports WHERE id = ?');
        $st->execute([$sportId]);
        if ((int)$st->fetchColumn() !== 1) {
            self::bad('Pick a sport');
        }
    }

    /** Normalised court: sport_id, optional name 1-80 (null = default name), base Rs 100-50,000, optional peak price with start < end inside opening hours. */
    public static function validateCourt(array $in, int $openHour, int $closeHour): array {
        $name = self::str($in, 'name', 80, false, 1);
        $sportId = $in['sport_id'] ?? null;
        if (is_string($sportId) && preg_match('/^\d+$/', $sportId)) {
            $sportId = (int)$sportId;
        }
        if (!is_int($sportId) || $sportId < 1) {
            self::bad('Pick a sport');
        }
        $base = self::int($in, 'base_price');
        if ($base < 100 || $base > 50000) {
            self::bad('Base price must be Rs 100-50,000');
        }
        $blank = fn($k) => ($in[$k] ?? null) === null || $in[$k] === '';
        if ($blank('peak_price') && $blank('peak_start') && $blank('peak_end')) {
            return ['name' => $name, 'sport_id' => $sportId, 'base_price' => $base, 'peak_price' => null, 'peak_start' => null, 'peak_end' => null];
        }
        $peak = self::int($in, 'peak_price');
        $ps = self::int($in, 'peak_start');
        $pe = self::int($in, 'peak_end');
        if ($peak < 100 || $peak > 50000) {
            self::bad('Peak price must be Rs 100-50,000');
        }
        if ($ps >= $pe || $ps < $openHour || $pe > $closeHour) {
            self::bad('Peak hours must start before they end, inside opening hours');
        }
        return ['name' => $name, 'sport_id' => $sportId, 'base_price' => $base, 'peak_price' => $peak, 'peak_start' => $ps, 'peak_end' => $pe];
    }

    /** Create (no $arenaId; needs 1+ courts) or update. Returns the arena id. */
    public static function saveArena(PDO $pdo, int $ownerId, array $in, ?int $arenaId = null): int {
        if ($arenaId !== null) {
            self::requireArena($pdo, $ownerId, $arenaId);
        }
        $f = self::validateArena($pdo, $in);
        $courts = [];
        if ($arenaId === null) {
            $raw = $in['courts'] ?? null;
            if (!is_array($raw) || !$raw) {
                self::bad('Add at least one court');
            }
            foreach ($raw as $c) {
                if (!is_array($c)) {
                    self::bad('Invalid court');
                }
                $v = self::validateCourt($c, $f['open_hour'], $f['close_hour']);
                self::requireSport($pdo, $v['sport_id']);
                $courts[] = $v;
            }
        }
        if ($arenaId !== null) {
            // Existing bookings outside new hours stay valid, but a court's peak window must still fit.
            $st = $pdo->prepare('SELECT name FROM courts WHERE arena_id = ? AND active = 1 AND peak_start IS NOT NULL
                AND (peak_start < ? OR peak_end > ?) ORDER BY id LIMIT 1');
            $st->execute([$arenaId, $f['open_hour'], $f['close_hour']]);
            if (($bad = $st->fetchColumn()) !== false) {
                self::bad("$bad peak hours fall outside the new opening hours. Change the court first.");
            }
        }
        $cols = array_keys($f);
        $pdo->beginTransaction();
        try {
            if ($arenaId === null) {
                $st = $pdo->prepare("INSERT INTO arenas (owner_id, status, " . implode(', ', $cols) . ") VALUES (?, 'pending', "
                    . implode(', ', array_fill(0, count($cols), '?')) . ')');
                $st->execute(array_merge([$ownerId], array_values($f)));
                $arenaId = (int)$pdo->lastInsertId();
                $ins = $pdo->prepare('INSERT INTO courts (arena_id, sport_id, name, base_price, peak_price, peak_start, peak_end) VALUES (?, ?, ?, ?, ?, ?, ?)');
                foreach ($courts as $c) {
                    $name = $c['name'] ?? Sports::defaultCourtName($pdo, $arenaId, $c['sport_id']);
                    $ins->execute([$arenaId, $c['sport_id'], $name, $c['base_price'], $c['peak_price'], $c['peak_start'], $c['peak_end']]);
                }
            } else {
                // MariaDB/MySQL evaluate SET left to right; keep reject_reason before status
                $set = implode(', ', array_map(fn($c) => "$c = ?", $cols));
                $st = $pdo->prepare("UPDATE arenas SET $set,
                    reject_reason = IF(status = 'rejected', NULL, reject_reason),
                    status = IF(status = 'rejected', 'pending', status)
                    WHERE id = ? AND owner_id = ?");
                $st->execute(array_merge(array_values($f), [$arenaId, $ownerId]));
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return $arenaId;
    }

    /** Create or edit a court of the owner's arena. Returns the court id.
     *  A blank name gets the sport's default on create and keeps the old name on update.
     *  Changing a court's sport is refused while it has upcoming pending/confirmed bookings. */
    public static function saveCourt(PDO $pdo, int $ownerId, int $arenaId, array $in, ?int $courtId = null, ?DateTimeImmutable $now = null): int {
        $now ??= new DateTimeImmutable('now');
        $a = self::requireArena($pdo, $ownerId, $arenaId);
        $c = self::validateCourt($in, (int)$a['open_hour'], (int)$a['close_hour']);
        self::requireSport($pdo, $c['sport_id']);
        if ($courtId === null) {
            $name = $c['name'] ?? Sports::defaultCourtName($pdo, $arenaId, $c['sport_id']);
            $pdo->prepare('INSERT INTO courts (arena_id, sport_id, name, base_price, peak_price, peak_start, peak_end) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$arenaId, $c['sport_id'], $name, $c['base_price'], $c['peak_price'], $c['peak_start'], $c['peak_end']]);
            return (int)$pdo->lastInsertId();
        }
        $chk = $pdo->prepare('SELECT name, sport_id FROM courts WHERE id = ? AND arena_id = ? AND active = 1');
        $chk->execute([$courtId, $arenaId]);
        $cur = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$cur) {
            throw new ApiError('forbidden', 'This court is not yours', 403);
        }
        if ((int)$cur['sport_id'] !== $c['sport_id']) {
            Bookings::expireHolds($pdo, $now); // a lapsed, unswept hold must not block the change
            $st = $pdo->prepare("SELECT slot_date, hours FROM bookings WHERE court_id = ? AND status IN ('pending_payment','confirmed')");
            $st->execute([$courtId]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $b) {
                $last = max(array_map('intval', explode(',', (string)$b['hours'])));
                // A game in progress (its last hour not over yet) also blocks the change.
                if (Bookings::startAt((string)$b['slot_date'], $last, $now)->modify('+1 hour') > $now) {
                    throw new ApiError('bad_state', 'This court has upcoming bookings. Its sport can change after they are played.', 409);
                }
            }
        }
        $pdo->prepare('UPDATE courts SET name = ?, sport_id = ?, base_price = ?, peak_price = ?, peak_start = ?, peak_end = ? WHERE id = ? AND arena_id = ?')
            ->execute([$c['name'] ?? $cur['name'], $c['sport_id'], $c['base_price'], $c['peak_price'], $c['peak_start'], $c['peak_end'], $courtId, $arenaId]);
        return $courtId;
    }

    /** Soft-hide (active = 0). Refused with a future pending/confirmed booking or when it is the last active court. */
    public static function deleteCourt(PDO $pdo, int $ownerId, int $courtId, DateTimeImmutable $now): void {
        Bookings::expireHolds($pdo, $now); // a lapsed, unswept hold must not block the delete
        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare('SELECT c.id, c.arena_id FROM courts c JOIN arenas a ON a.id = c.arena_id
                WHERE c.id = ? AND c.active = 1 AND a.owner_id = ? FOR UPDATE');
            $st->execute([$courtId, $ownerId]);
            $c = $st->fetch(PDO::FETCH_ASSOC);
            if (!$c) {
                throw new ApiError('forbidden', 'This court is not yours', 403);
            }
            $st = $pdo->prepare('SELECT COUNT(*) FROM courts WHERE arena_id = ? AND active = 1');
            $st->execute([$c['arena_id']]);
            if ((int)$st->fetchColumn() <= 1) {
                throw new ApiError('bad_state', 'An arena must keep at least one court', 409);
            }
            $st = $pdo->prepare("SELECT slot_date, hours FROM bookings WHERE court_id = ? AND status IN ('pending_payment','confirmed')");
            $st->execute([$courtId]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $b) {
                $first = (int)explode(',', (string)$b['hours'])[0];
                if (Bookings::startAt((string)$b['slot_date'], $first, $now) > $now) {
                    throw new ApiError('court_has_bookings', 'This court has upcoming bookings. Cancel them first.', 409);
                }
            }
            $pdo->prepare('UPDATE courts SET active = 0 WHERE id = ?')->execute([$courtId]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function saveSettings(PDO $pdo, int $ownerId, int $arenaId, int $discountPct, int $depositRs): void {
        self::requireArena($pdo, $ownerId, $arenaId);
        if ($discountPct < 0 || $discountPct > 50) {
            self::bad('Online discount must be 0-50%');
        }
        if ($depositRs < 0 || $depositRs > 5000) {
            self::bad('Deposit must be Rs 0-5,000');
        }
        $pdo->prepare('UPDATE arenas SET online_discount_pct = ?, deposit_rs = ? WHERE id = ? AND owner_id = ?')
            ->execute([$discountPct, $depositRs, $arenaId, $ownerId]);
    }
}
