<?php
class Admin {
    private const SELECT = "SELECT a.id, a.name, a.status, a.reject_reason, a.address, a.phone, a.whatsapp, a.map_url, a.description,
            a.facilities, a.open_hour, a.close_hour, a.created_at, a.google_rating, a.google_count, a.link_url, ar.name AS area,
            u.name AS owner_name, u.email AS owner_email, u.phone AS owner_phone
        FROM arenas a JOIN areas ar ON ar.id = a.area_id JOIN users u ON u.id = a.owner_id";

    private static function detail(PDO $pdo, array $a): array {
        $a['id'] = (int)$a['id'];
        $a['open_hour'] = (int)$a['open_hour'];
        $a['close_hour'] = (int)$a['close_hour'];
        $st = $pdo->prepare('SELECT c.id, c.name, s.name AS sport_name, c.base_price, c.peak_price, c.peak_start, c.peak_end FROM courts c JOIN sports s ON s.id = c.sport_id WHERE c.arena_id = ? AND c.active = 1 ORDER BY c.id');
        $st->execute([$a['id']]);
        $a['courts'] = array_map(function ($c) {
            foreach (['id', 'base_price'] as $k) {
                $c[$k] = (int)$c[$k];
            }
            foreach (['peak_price', 'peak_start', 'peak_end'] as $k) {
                $c[$k] = $c[$k] === null ? null : (int)$c[$k];
            }
            return $c;
        }, $st->fetchAll(PDO::FETCH_ASSOC));
        $st = $pdo->prepare('SELECT id, path FROM arena_photos WHERE arena_id = ? ORDER BY id');
        $st->execute([$a['id']]);
        $a['photos'] = array_map(fn($p) => ['id' => (int)$p['id'], 'path' => $p['path']], $st->fetchAll(PDO::FETCH_ASSOC));
        return $a;
    }

    public static function pending(PDO $pdo): array {
        $rows = $pdo->query(self::SELECT . " WHERE a.status = 'pending' ORDER BY a.id")->fetchAll(PDO::FETCH_ASSOC);
        return array_map(function ($r) {
            unset($r['status'], $r['reject_reason']);
            return $r;
        }, array_map(fn($r) => self::detail($pdo, $r), $rows));
    }

    public static function recent(PDO $pdo, int $limit = 20): array {
        $limit = max(1, min(100, $limit));
        $rows = $pdo->query(self::SELECT . " WHERE a.status IN ('approved','rejected') ORDER BY a.id DESC LIMIT $limit")->fetchAll(PDO::FETCH_ASSOC);
        return array_map(fn($r) => self::detail($pdo, $r), $rows);
    }

    /** Locks the arena row; returns it with the owner email, or throws bad_state unless pending. */
    private static function lockPending(PDO $pdo, int $arenaId): array {
        $st = $pdo->prepare('SELECT a.id, a.name, a.status, a.owner_id, u.email AS owner_email
            FROM arenas a JOIN users u ON u.id = a.owner_id WHERE a.id = ? FOR UPDATE');
        $st->execute([$arenaId]);
        $a = $st->fetch(PDO::FETCH_ASSOC);
        if (!$a) {
            throw new ApiError('not_found', 'Arena not found', 404);
        }
        if ($a['status'] !== 'pending') {
            throw new ApiError('bad_state', 'This arena was already decided', 409);
        }
        return $a;
    }

    public static function approve(PDO $pdo, int $arenaId): void {
        $pdo->beginTransaction();
        try {
            $a = self::lockPending($pdo, $arenaId);
            $st = $pdo->prepare('SELECT COUNT(*) FROM courts WHERE arena_id = ? AND active = 1');
            $st->execute([$arenaId]);
            if ((int)$st->fetchColumn() < 1) {
                throw new ApiError('bad_state', 'This arena has no active court to approve', 409);
            }
            $pdo->prepare("UPDATE arenas SET status = 'approved', reject_reason = NULL WHERE id = ?")->execute([$arenaId]);
            Mail::queue($pdo, $a['owner_email'], "Your arena {$a['name']} is live on KickSlot",
                "Good news. {$a['name']} was approved and players can now book it on KickSlot.\n", 'arena_approved', $arenaId);
            Notify::add($pdo, (int)$a['owner_id'], "{$a['name']} was approved and is live", 'arena_approved', 'owner.html');
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function reject(PDO $pdo, int $arenaId, string $reason): void {
        $reason = trim($reason);
        $len = mb_strlen($reason);
        if ($len < 5 || $len > 500) {
            throw new ApiError('bad_request', 'Give a reason of 5-500 characters');
        }
        $pdo->beginTransaction();
        try {
            $a = self::lockPending($pdo, $arenaId);
            $pdo->prepare("UPDATE arenas SET status = 'rejected', reject_reason = ? WHERE id = ?")->execute([$reason, $arenaId]);
            Mail::queue($pdo, $a['owner_email'], "Your arena {$a['name']} needs changes",
                "We could not approve {$a['name']} yet.\n\nReason: $reason\n\nEdit the arena in your dashboard and it will go back for review.\n", 'arena_rejected', $arenaId);
            Notify::add($pdo, (int)$a['owner_id'], "{$a['name']} needs changes: $reason", 'arena_rejected', 'owner.html');
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private const PER_PAGE = 50;
    private const FAILED = 'attempts >= 5 AND sent_at IS NULL AND skipped_at IS NULL';

    private static function offset(int $page): int {
        return (min(max(1, $page), 100000) - 1) * self::PER_PAGE;
    }

    public static function users(PDO $pdo, string $q, int $page): array {
        $offset = self::offset($page);
        $where = '';
        $args = [];
        $q = trim($q);
        if ($q !== '') {
            $like = '%' . addcslashes(mb_substr($q, 0, 100), '\\%_') . '%';
            $where = ' WHERE name LIKE ? OR email LIKE ?';
            $args = [$like, $like];
        }
        $st = $pdo->prepare("SELECT COUNT(*) FROM users$where");
        $st->execute($args);
        $total = (int)$st->fetchColumn();
        $st = $pdo->prepare("SELECT id, name, email, phone, role, banned, no_show_count, created_at FROM users$where
            ORDER BY id DESC LIMIT " . self::PER_PAGE . " OFFSET $offset");
        $st->execute($args);
        $users = array_map(function ($r) {
            $r['id'] = (int)$r['id'];
            $r['banned'] = (int)$r['banned'] === 1;
            $r['no_show_count'] = (int)$r['no_show_count'];
            return $r;
        }, $st->fetchAll(PDO::FETCH_ASSOC));
        return ['users' => $users, 'total' => $total, 'per_page' => self::PER_PAGE];
    }

    /** All arenas, any status, newest first, with Google fields. Optional name search. */
    public static function venues(PDO $pdo, string $q, int $page): array {
        $offset = self::offset($page);
        $where = '';
        $args = [];
        $q = trim($q);
        if ($q !== '') {
            $where = ' WHERE a.name LIKE ?';
            $args = ['%' . addcslashes(mb_substr($q, 0, 100), '\\%_') . '%'];
        }
        $st = $pdo->prepare("SELECT COUNT(*) FROM arenas a$where");
        $st->execute($args);
        $total = (int)$st->fetchColumn();
        $st = $pdo->prepare("SELECT a.id, a.name, a.status, a.google_rating, a.google_count, a.link_url, ar.name AS area
            FROM arenas a JOIN areas ar ON ar.id = a.area_id$where ORDER BY a.id DESC LIMIT " . self::PER_PAGE . " OFFSET $offset");
        $st->execute($args);
        $rows = array_map(function ($r) {
            $r['id'] = (int)$r['id'];
            $r['google_rating'] = $r['google_rating'] === null ? null : (float)$r['google_rating'];
            $r['google_count'] = $r['google_count'] === null ? null : (int)$r['google_count'];
            return $r;
        }, $st->fetchAll(PDO::FETCH_ASSOC));
        return ['venues' => $rows, 'total' => $total, 'per_page' => self::PER_PAGE];
    }

    public static function setBanned(PDO $pdo, int $adminId, int $userId, bool $banned): void {
        $st = $pdo->prepare('SELECT role FROM users WHERE id = ?');
        $st->execute([$userId]);
        $role = $st->fetchColumn();
        if ($role === false) {
            throw new ApiError('not_found', 'User not found', 404);
        }
        if ($role === 'admin' || $userId === $adminId) {
            throw new ApiError('bad_request', 'Admins cannot be banned.');
        }
        $pdo->prepare('UPDATE users SET banned = ? WHERE id = ?')->execute([$banned ? 1 : 0, $userId]);
    }

    public static function resetNoShows(PDO $pdo, int $userId): void {
        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'player' FOR UPDATE");
            $st->execute([$userId]);
            if ($st->fetchColumn() === false) {
                throw new ApiError('not_found', 'Player not found', 404);
            }
            $pdo->prepare('UPDATE users SET no_show_count = 0 WHERE id = ?')->execute([$userId]);
            Notify::add($pdo, $userId, 'An admin reset your no-shows. You can pay at the ground again.', 'no_show_reset', 'bookings.html');
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function bookings(PDO $pdo, array $f, int $page): array {
        $offset = self::offset($page);
        $where = [];
        $args = [];
        $status = (string)($f['status'] ?? '');
        if ($status !== '') {
            if (!in_array($status, ['pending_payment', 'confirmed', 'cancelled', 'expired', 'completed', 'no_show'], true)) {
                throw new ApiError('bad_request', 'Unknown status');
            }
            $where[] = 'b.status = ?';
            $args[] = $status;
        }
        foreach (['from' => 'b.slot_date >= ?', 'to' => 'b.slot_date <= ?'] as $k => $cond) {
            $v = (string)($f[$k] ?? '');
            if ($v !== '') {
                $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
                if (!$d || $d->format('Y-m-d') !== $v) {
                    throw new ApiError('bad_request', "Bad $k date");
                }
                $where[] = $cond;
                $args[] = $v;
            }
        }
        $arenaId = (string)($f['arena_id'] ?? '');
        if ($arenaId !== '') {
            if (!ctype_digit($arenaId)) {
                throw new ApiError('bad_request', 'Bad arena_id');
            }
            $where[] = 'a.id = ?';
            $args[] = (int)$arenaId;
        }
        $w = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $from = ' FROM bookings b JOIN courts c ON c.id = b.court_id JOIN sports s ON s.id = c.sport_id JOIN arenas a ON a.id = c.arena_id JOIN users u ON u.id = b.player_id';
        $st = $pdo->prepare("SELECT COUNT(*)$from$w");
        $st->execute($args);
        $total = (int)$st->fetchColumn();
        $st = $pdo->prepare("SELECT b.id, a.name AS arena, CONCAT(s.name, ', ', c.name) AS court, u.name AS player_name, u.email AS player_email,
                b.slot_date, b.hours, b.status, b.payment_mode, b.total_rs$from$w
            ORDER BY b.id DESC LIMIT " . self::PER_PAGE . " OFFSET $offset");
        $st->execute($args);
        $rows = array_map(function ($r) {
            $hours = array_values(array_map('intval', array_filter(explode(',', (string)$r['hours']), 'strlen')));
            $r['id'] = (int)$r['id'];
            $r['total_rs'] = (int)$r['total_rs'];
            $r['labels'] = array_map([Slots::class, 'hourLabel'], $hours);
            unset($r['hours']);
            return $r;
        }, $st->fetchAll(PDO::FETCH_ASSOC));
        return ['bookings' => $rows, 'total' => $total, 'per_page' => self::PER_PAGE];
    }

    /** Never selects the body: it can hold personal details. */
    public static function outbox(PDO $pdo, string $state, int $page): array {
        $offset = self::offset($page);
        $where = match ($state) {
            'all', '' => '1=1',
            'sent' => 'sent_at IS NOT NULL',
            'pending' => 'sent_at IS NULL AND skipped_at IS NULL AND attempts < 5',
            'failed' => self::FAILED,
            'skipped' => 'skipped_at IS NOT NULL AND sent_at IS NULL',
            default => throw new ApiError('bad_request', 'Unknown state'),
        };
        $total = (int)$pdo->query("SELECT COUNT(*) FROM email_outbox WHERE $where")->fetchColumn();
        $rows = $pdo->query("SELECT id, to_email, subject, kind, attempts, last_error, created_at, sent_at, skipped_at
            FROM email_outbox WHERE $where ORDER BY id DESC LIMIT " . self::PER_PAGE . " OFFSET $offset")->fetchAll(PDO::FETCH_ASSOC);
        $out = array_map(function ($r) {
            $r['state'] = $r['sent_at'] !== null ? 'sent' : ($r['skipped_at'] !== null ? 'skipped' : ((int)$r['attempts'] >= 5 ? 'failed' : 'pending'));
            $r['id'] = (int)$r['id'];
            $r['attempts'] = (int)$r['attempts'];
            unset($r['skipped_at']);
            return $r;
        }, $rows);
        return ['emails' => $out, 'total' => $total, 'per_page' => self::PER_PAGE];
    }

    public static function retry(PDO $pdo, int $id): void {
        $st = $pdo->prepare('UPDATE email_outbox SET attempts = 0, last_error = NULL WHERE id = ? AND ' . self::FAILED);
        $st->execute([$id]);
        if ($st->rowCount() === 1) {
            return;
        }
        $st = $pdo->prepare('SELECT COUNT(*) FROM email_outbox WHERE id = ?');
        $st->execute([$id]);
        if ((int)$st->fetchColumn() === 0) {
            throw new ApiError('not_found', 'Email not found', 404);
        }
        throw new ApiError('bad_state', 'Only failed emails can be retried', 409);
    }

    public static function reviews(PDO $pdo, int $page): array {
        $offset = self::offset($page);
        $total = (int)$pdo->query('SELECT COUNT(*) FROM reviews')->fetchColumn();
        $rows = $pdo->query('SELECT r.id, r.arena_id, a.name AS arena, u.name AS player_name, r.stars, r.body, r.hidden, r.created_at
            FROM reviews r JOIN arenas a ON a.id = r.arena_id JOIN users u ON u.id = r.player_id
            ORDER BY r.id DESC LIMIT ' . self::PER_PAGE . " OFFSET $offset")->fetchAll(PDO::FETCH_ASSOC);
        $out = array_map(function ($r) {
            $r['id'] = (int)$r['id'];
            $r['arena_id'] = (int)$r['arena_id'];
            $r['stars'] = (int)$r['stars'];
            $r['hidden'] = (int)$r['hidden'] === 1;
            return $r;
        }, $rows);
        return ['reviews' => $out, 'total' => $total, 'per_page' => self::PER_PAGE];
    }

    public static function hideReview(PDO $pdo, int $id, bool $hidden): void {
        Reviews::setHidden($pdo, $id, $hidden);
    }

    public static function sports(PDO $pdo): array {
        return Sports::all($pdo);
    }

    /** @return int new sport id. name 2-40, slug a-z and dashes (2-30, starts with a letter), unit turf|net|court|table. */
    public static function addSport(PDO $pdo, array $in): int {
        $name = is_string($in['name'] ?? null) ? trim($in['name']) : '';
        $slug = is_string($in['slug'] ?? null) ? trim($in['slug']) : '';
        $unit = $in['unit'] ?? null;
        if (mb_strlen($name) < 2 || mb_strlen($name) > 40) {
            throw new ApiError('bad_request', 'Sport name must be 2-40 characters');
        }
        if (!preg_match('/^[a-z][a-z-]{1,29}$/', $slug)) {
            throw new ApiError('bad_request', 'Slug must be 2-30 lowercase letters or dashes');
        }
        if (!in_array($unit, ['turf', 'net', 'court', 'table'], true)) {
            throw new ApiError('bad_request', 'Unit must be turf, net, court or table');
        }
        if (Sports::bySlug($pdo, $slug) !== null) {
            throw new ApiError('bad_request', 'That sport already exists');
        }
        $sort = (int)$pdo->query('SELECT COALESCE(MAX(sort), 0) + 1 FROM sports')->fetchColumn();
        try {
            $pdo->prepare('INSERT INTO sports (slug, name, unit, sort) VALUES (?, ?, ?, ?)')->execute([$slug, $name, $unit, $sort]);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? 0) === 1062) {
                throw new ApiError('bad_request', 'That sport already exists');
            }
            throw $e;
        }
        return (int)$pdo->lastInsertId();
    }

    public static function renameSport(PDO $pdo, int $id, string $name): void {
        $name = trim($name);
        if (mb_strlen($name) < 2 || mb_strlen($name) > 40) {
            throw new ApiError('bad_request', 'Sport name must be 2-40 characters');
        }
        $st = $pdo->prepare('SELECT COUNT(*) FROM sports WHERE id = ?');
        $st->execute([$id]);
        if ((int)$st->fetchColumn() !== 1) {
            throw new ApiError('not_found', 'Sport not found', 404);
        }
        $pdo->prepare('UPDATE sports SET name = ? WHERE id = ?')->execute([$name, $id]);
    }

    /** Google rating 0.0-5.0 (one decimal) and review count, both nullable, plus the arena's own link. */
    public static function setGoogle(PDO $pdo, int $arenaId, ?float $rating, ?int $count, ?string $link): void {
        if ($rating !== null && ($rating < 0 || $rating > 5)) {
            throw new ApiError('bad_request', 'Rating must be between 0 and 5');
        }
        if ($count !== null && $count < 0) {
            throw new ApiError('bad_request', 'Review count cannot be negative');
        }
        $link = Owner::cleanUrl($link);
        $st = $pdo->prepare('SELECT COUNT(*) FROM arenas WHERE id = ?');
        $st->execute([$arenaId]);
        if ((int)$st->fetchColumn() !== 1) {
            throw new ApiError('not_found', 'Arena not found', 404);
        }
        $pdo->prepare('UPDATE arenas SET google_rating = ?, google_count = ?, link_url = ? WHERE id = ?')
            ->execute([$rating === null ? null : round($rating, 1), $count, $link, $arenaId]);
    }
}
