<?php
class Sports {
    /** @return list<array{id:int,slug:string,name:string,unit:string,sort:int}> */
    public static function all(PDO $pdo): array {
        return self::rows($pdo->query('SELECT id, slug, name, unit, sort FROM sports ORDER BY sort, id'));
    }

    /** Sports with at least one active court in a live arena. */
    public static function live(PDO $pdo): array {
        return self::rows($pdo->query('SELECT s.id, s.slug, s.name, s.unit, s.sort FROM sports s
            WHERE EXISTS (SELECT 1 FROM courts c JOIN arenas a ON a.id = c.arena_id
                WHERE c.sport_id = s.id AND c.active = 1 AND ' . Arenas::LIVE . ')
            ORDER BY s.sort, s.id'));
    }

    public static function bySlug(PDO $pdo, string $slug): ?array {
        $st = $pdo->prepare('SELECT id, slug, name, unit, sort FROM sports WHERE slug = ?');
        $st->execute([$slug]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? self::row($r) : null;
    }

    public static function defaultCourtName(PDO $pdo, int $arenaId, int $sportId): string {
        $st = $pdo->prepare('SELECT unit FROM sports WHERE id = ?');
        $st->execute([$sportId]);
        $unit = (string)($st->fetchColumn() ?: 'court');
        // Highest "<Unit> N" among all courts (soft-deleted too) so a default never repeats a name.
        $st = $pdo->prepare('SELECT name, active FROM courts WHERE arena_id = ? AND sport_id = ?');
        $st->execute([$arenaId, $sportId]);
        $count = 0; $max = 0; $re = '/^' . preg_quote(ucfirst($unit), '/') . ' (\d+)$/i';
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ((int)$r['active'] === 1) { $count++; }
            if (preg_match($re, (string)$r['name'], $m)) { $max = max($max, (int)$m[1]); }
        }
        return ucfirst($unit) . ' ' . ($max > 0 ? $max + 1 : $count + 1);
    }

    private static function rows(PDOStatement $st): array {
        return array_map([self::class, 'row'], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    private static function row(array $r): array {
        return ['id' => (int)$r['id'], 'slug' => $r['slug'], 'name' => $r['name'], 'unit' => $r['unit'], 'sort' => (int)$r['sort']];
    }
}
