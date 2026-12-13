<?php
function test_seed_loaded() {
    $pdo = resetDb();
    assertEq(1, (int)$pdo->query("SELECT COUNT(*) FROM cities WHERE active=1")->fetchColumn());
    assertEq(40, (int)$pdo->query("SELECT COUNT(*) FROM arenas WHERE status='approved'")->fetchColumn()); // real venues
    assertEq(1, (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='admin'")->fetchColumn());
    assertEq('Backyard Football Club & Academy (Sitara Villas)', $pdo->query("SELECT name FROM arenas WHERE id=1")->fetchColumn());
    assertEq(2, (int)$pdo->query("SELECT COUNT(*) FROM courts WHERE arena_id=1 AND id IN (1,2)")->fetchColumn());
    assertEq('pending', $pdo->query("SELECT status FROM arenas WHERE id=41")->fetchColumn());
}

function test_booking_slot_unique() {
    $pdo = resetDb();
    $pdo->exec("INSERT INTO bookings (player_id, court_id, slot_date, payment_mode, total_rs, pay_now_rs, due_at_ground_rs, status)
        SELECT id, 1, '2026-12-01', 'ground', 3500, 500, 3000, 'confirmed' FROM users WHERE role='player' LIMIT 1");
    $bid = (int)$pdo->lastInsertId();
    $ins = $pdo->prepare("INSERT INTO booking_slots (booking_id, court_id, slot_date, hour) VALUES (?, 1, '2026-12-01', 18)");
    $ins->execute([$bid]);
    assertThrows(PDOException::class, fn() => $ins->execute([$bid]));
}

function test_phase3_columns() {
    $pdo = resetDb();
    $cols = function (string $t) use ($pdo) {
        $o = [];
        foreach ($pdo->query("SHOW COLUMNS FROM $t") as $c) { $o[$c['Field']] = $c['Default']; }
        return $o;
    };
    $ob = $cols('email_outbox');
    foreach (['kind', 'ref_id', 'attempts', 'last_error', 'skipped_at'] as $c) { assertTrue(array_key_exists($c, $ob), "email_outbox.$c"); }
    assertEq('0', (string)$ob['attempts']);
    assertTrue(array_key_exists('reminded_at', $cols('bookings')), 'bookings.reminded_at');
    $n = $cols('notifications');
    assertTrue(array_key_exists('kind', $n) && array_key_exists('link', $n), 'notifications kind/link');
    assertEq('0', (string)$cols('reviews')['hidden']);
    assertEq(1, (int)$pdo->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name='email_outbox' AND index_name='idx_pending' AND seq_in_index=1")->fetchColumn());
}

function test_multisport_columns() {
    $pdo = resetDb();
    $cols = function (string $t) use ($pdo) {
        $o = [];
        foreach ($pdo->query("SHOW COLUMNS FROM $t") as $c) { $o[$c['Field']] = $c['Default']; }
        return $o;
    };
    foreach (['id', 'slug', 'name', 'unit', 'sort'] as $c) { assertTrue(array_key_exists($c, $cols('sports')), "sports.$c"); }
    assertEq('1', (string)$cols('courts')['sport_id']);
    foreach (['google_rating', 'google_count', 'link_url'] as $c) { assertTrue(array_key_exists($c, $cols('arenas')), "arenas.$c"); }
}

function test_seed_venues_cover_all_sports_and_rules() {
    $pdo = resetDb();
    $live = $pdo->query("SELECT s.slug, COUNT(DISTINCT a.id) FROM courts c JOIN sports s ON s.id = c.sport_id JOIN arenas a ON a.id = c.arena_id
        WHERE a.status = 'approved' AND c.active = 1 GROUP BY s.slug")->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach (['futsal', 'padel', 'cricket', 'badminton', 'table-tennis', 'snooker'] as $slug) { assertTrue(($live[$slug] ?? 0) >= 1, "live venue for $slug"); }
    assertEq(0, (int)$pdo->query("SELECT COUNT(*) FROM arenas WHERE status = 'approved' AND (phone IS NOT NULL AND phone NOT REGEXP '^(03[0-9]{9}|041[0-9]{7})$' OR google_rating IS NULL OR map_url NOT LIKE 'https://www.google.com/maps/search/%')")->fetchColumn());
    assertEq([2, 6, 31, 32, 37], array_map('intval', $pdo->query("SELECT id FROM arenas WHERE phone IS NULL ORDER BY id")->fetchAll(PDO::FETCH_COLUMN))); // no listed phone
    assertEq(0, (int)$pdo->query("SELECT COUNT(*) FROM arenas WHERE whatsapp IS NOT NULL AND whatsapp NOT REGEXP '^03[0-9]{9}$'")->fetchColumn());
    assertEq(5, (int)$pdo->query("SELECT owner_id FROM arenas WHERE name = 'SA Cricket Arena'")->fetchColumn());
    assertEq(0, (int)$pdo->query('SELECT COUNT(*) FROM reviews')->fetchColumn());
    $ranges = ['futsal' => [3000, 5000], 'padel' => [4000, 6000], 'cricket' => [2500, 4500], 'badminton' => [1000, 1500], 'table-tennis' => [400, 600], 'snooker' => [300, 500]];
    foreach ($pdo->query("SELECT s.slug, c.base_price, c.peak_price FROM courts c JOIN sports s ON s.id = c.sport_id JOIN arenas a ON a.id = c.arena_id WHERE a.status = 'approved'") as $c) {
        [$lo, $hi] = $ranges[$c['slug']];
        foreach (['base_price', 'peak_price'] as $k) { assertTrue($c[$k] === null || ($c[$k] >= $lo && $c[$k] <= $hi), "{$c['slug']} $k {$c[$k]}"); }
    }
}
