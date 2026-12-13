<?php
class Reviews {
    public const PER_PAGE = 10;
    private const MAX_BODY = 1000;

    /** $booking needs status, slot_date, hours and review_id (null when not reviewed). */
    public static function canReview(array $booking, DateTimeImmutable $now): bool {
        if (!in_array($booking['status'], ['confirmed', 'completed'], true) || ($booking['review_id'] ?? null) !== null) {
            return false;
        }
        if ((string)$booking['hours'] === '') {
            return false;
        }
        $hours = array_map('intval', explode(',', (string)$booking['hours']));
        $end = Bookings::startAt((string)$booking['slot_date'], max($hours), $now)->modify('+1 hour');
        return $end <= $now;
    }

    public static function create(PDO $pdo, int $playerId, int $bookingId, int $stars, ?string $body, DateTimeImmutable $now): array {
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            // Lock only the booking row (a court X-lock would invert the order Bookings::create uses).
            $st = $pdo->prepare('SELECT * FROM bookings WHERE id = ? FOR UPDATE');
            $st->execute([$bookingId]);
            $b = $st->fetch(PDO::FETCH_ASSOC);
            if (!$b || (int)$b['player_id'] !== $playerId) {
                throw new ApiError('forbidden', 'This booking is not yours', 403);
            }
            $c = $pdo->prepare('SELECT arena_id FROM courts WHERE id = ?');
            $c->execute([$b['court_id']]);
            $b['arena_id'] = (int)$c->fetchColumn();
            // Plain read: the booking lock already serialises reviews of one booking and the snapshot starts after it,
            // so a review committed while we waited is seen. FOR UPDATE here takes a gap lock that deadlocks two inserts.
            $r = $pdo->prepare('SELECT id FROM reviews WHERE booking_id = ?');
            $r->execute([$bookingId]);
            $b['review_id'] = $r->fetchColumn() ?: null;
            if (!self::canReview($b, $now)) {
                throw new ApiError('bad_state', 'You can review a game after it has been played, once.', 409);
            }
            if ($stars < 1 || $stars > 5) {
                throw new ApiError('bad_request', 'Stars must be between 1 and 5');
            }
            $body = $body === null ? null : trim($body);
            if ($body === '') {
                $body = null;
            }
            if ($body !== null && mb_strlen($body) > self::MAX_BODY) {
                throw new ApiError('bad_request', 'Review must be at most 1000 characters');
            }
            // Booking then arena, the same order as OwnerSchedule::mark. Taking the arena X-lock before the insert
            // stops two reviews of one arena both holding the FK share lock and deadlocking on the upgrade.
            $pdo->prepare('SELECT id FROM arenas WHERE id = ? FOR UPDATE')->execute([$b['arena_id']]);
            try {
                $pdo->prepare('INSERT INTO reviews (booking_id, arena_id, player_id, stars, body, created_at) VALUES (?, ?, ?, ?, ?, ?)')
                    ->execute([$bookingId, $b['arena_id'], $playerId, $stars, $body, $now->format('Y-m-d H:i:s')]);
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') {
                    throw new ApiError('bad_state', 'You can review a game after it has been played, once.', 409);
                }
                throw $e;
            }
            $id = (int)$pdo->lastInsertId();
            self::recompute($pdo, (int)$b['arena_id']);
            if ($own) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return ['id' => $id, 'stars' => $stars, 'body' => $body];
    }

    /** Locks the arena row, then rewrites its rating from the visible reviews. Call inside the transaction that changed them. */
    public static function recompute(PDO $pdo, int $arenaId): void {
        $pdo->prepare('SELECT id FROM arenas WHERE id = ? FOR UPDATE')->execute([$arenaId]);
        $st = $pdo->prepare('SELECT COALESCE(ROUND(AVG(stars), 1), 0), COUNT(*) FROM reviews WHERE arena_id = ? AND hidden = 0');
        $st->execute([$arenaId]);
        [$avg, $n] = $st->fetch(PDO::FETCH_NUM);
        $pdo->prepare('UPDATE arenas SET rating_avg = ?, rating_count = ? WHERE id = ?')->execute([$avg, (int)$n, $arenaId]);
    }

    public static function forArena(PDO $pdo, int $arenaId, int $page): array {
        $st = $pdo->prepare('SELECT COUNT(*) FROM reviews WHERE arena_id = ? AND hidden = 0');
        $st->execute([$arenaId]);
        $total = (int)$st->fetchColumn();
        $page = min(max(1, $page), 100000);
        $offset = ($page - 1) * self::PER_PAGE;
        $st = $pdo->prepare('SELECT r.stars, r.body, r.created_at, u.name FROM reviews r JOIN users u ON u.id = r.player_id
            WHERE r.arena_id = ? AND r.hidden = 0 ORDER BY r.created_at DESC, r.id DESC LIMIT ' . self::PER_PAGE . " OFFSET $offset");
        $st->execute([$arenaId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $first = preg_split('/\s+/', trim((string)$r['name']))[0] ?? '';
            $out[] = ['stars' => (int)$r['stars'], 'body' => $r['body'], 'player_first_name' => $first, 'created_at' => $r['created_at']];
        }
        return ['reviews' => $out, 'total' => $total, 'per_page' => self::PER_PAGE];
    }

    /** Joins the caller's transaction when there is one. */
    public static function setHidden(PDO $pdo, int $reviewId, bool $hidden): void {
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $st = $pdo->prepare('SELECT arena_id FROM reviews WHERE id = ?');
            $st->execute([$reviewId]);
            $arenaId = $st->fetchColumn();
            if ($arenaId === false) {
                throw new ApiError('not_found', 'Review not found', 404);
            }
            $pdo->prepare('SELECT id FROM arenas WHERE id = ? FOR UPDATE')->execute([$arenaId]);
            $pdo->prepare('UPDATE reviews SET hidden = ? WHERE id = ?')->execute([$hidden ? 1 : 0, $reviewId]);
            self::recompute($pdo, (int)$arenaId);
            if ($own) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
