<?php
function admin_ids(array $rows): array { return array_map(fn($r) => $r['id'], $rows); }

function admin_find(array $rows, int $id): array { foreach ($rows as $r) { if ($r['id'] === $id) { return $r; } } throw new AssertionFailure("arena $id missing"); }

function test_pending_lists_pending_arena() {
    $pdo = resetDb();
    $p = Admin::pending($pdo);
    assertEq([41], admin_ids($p));
    assertEq('owner@kickslot.test', $p[0]['owner_email']);
    assertEq(1, count($p[0]['courts']));
    assertEq([], $p[0]['photos']);
    assertTrue(!in_array(41, admin_ids(Admin::recent($pdo)), true), 'pending not in recent');
}

function test_approve_makes_bookable() {
    $pdo = resetDb();
    Admin::approve($pdo, 41);
    $ids = admin_ids(Arenas::search($pdo, ['date' => '2026-12-01'], now('2026-12-01T10:00:00')));
    assertTrue(in_array(41, $ids, true), 'pending arena searchable');
    $rows = $pdo->query('SELECT to_email, subject FROM email_outbox')->fetchAll(PDO::FETCH_ASSOC);
    assertEq(1, count($rows));
    assertEq('owner@kickslot.test', $rows[0]['to_email']);
    assertTrue(strpos($rows[0]['subject'], 'is live on KickSlot') !== false);
    assertEq([], Admin::pending($pdo));
    assertEq('approved', admin_find(Admin::recent($pdo), 41)['status']);
}

function test_approve_needs_court() {
    $pdo = resetDb();
    $pdo->exec('UPDATE courts SET active = 0 WHERE id = 105');
    assertApiCode('bad_state', fn() => Admin::approve($pdo, 41));
    assertEq(0, (int)$pdo->query('SELECT COUNT(*) FROM email_outbox')->fetchColumn());
}

function test_reject_reason_bounds() {
    $pdo = resetDb();
    assertApiCode('bad_request', fn() => Admin::reject($pdo, 41, 'no'));
    assertApiCode('bad_request', fn() => Admin::reject($pdo, 41, str_repeat('x', 501)));
    assertApiCode('bad_request', fn() => Admin::reject($pdo, 41, '      '));
    assertEq('pending', $pdo->query('SELECT status FROM arenas WHERE id = 41')->fetchColumn());
    Admin::reject($pdo, 41, str_repeat('x', 500));
    assertEq('rejected', $pdo->query('SELECT status FROM arenas WHERE id = 41')->fetchColumn());
}

function test_reject_then_owner_edit_returns_to_pending() {
    $pdo = resetDb();
    Admin::reject($pdo, 41, '  Add a clearer address  ');
    $r = admin_find(Admin::recent($pdo), 41);
    assertEq('rejected', $r['status']);
    assertEq('Add a clearer address', $r['reject_reason']);
    $mail = $pdo->query('SELECT subject, body FROM email_outbox')->fetch(PDO::FETCH_ASSOC);
    assertTrue(strpos($mail['subject'], 'needs changes') !== false);
    assertTrue(strpos($mail['body'], 'Add a clearer address') !== false);
    $a = Owner::arenaFor($pdo, 2, 41);
    $a['facilities'] = array_values(array_filter(explode(',', (string)$a['facilities'])));
    Owner::saveArena($pdo, 2, $a, 41);
    assertEq(41, admin_ids(Admin::pending($pdo))[0]);
    assertEq(null, Owner::arenaFor($pdo, 2, 41)['reject_reason']);
}

function test_decide_twice_bad_state() {
    $pdo = resetDb();
    Admin::approve($pdo, 41);
    assertApiCode('bad_state', fn() => Admin::approve($pdo, 41));
    assertApiCode('bad_state', fn() => Admin::reject($pdo, 41, 'Too late now'));
    assertApiCode('not_found', fn() => Admin::approve($pdo, 9999));
    assertEq(1, (int)$pdo->query('SELECT COUNT(*) FROM email_outbox')->fetchColumn());
}

function adm_outbox(PDO $pdo, string $sent, string $skipped, int $attempts): int {
    $pdo->prepare("INSERT INTO email_outbox (to_email, subject, body, kind, attempts, sent_at, skipped_at, last_error)
        VALUES ('x@kickslot.test', 's', 'secret body', 'other', ?, ?, ?, 'boom')")
        ->execute([$attempts, $sent ?: null, $skipped ?: null]);
    return (int)$pdo->lastInsertId();
}

function test_banned_owner_arenas_hidden_everywhere() {
    $pdo = resetDb(); $now = now('2026-12-01T09:00:00');
    $before = Arenas::areas($pdo, $now)['areas'];
    $courtId = (int)$pdo->query('SELECT id FROM courts WHERE arena_id = 1 AND active = 1 ORDER BY id LIMIT 1')->fetchColumn();
    Admin::setBanned($pdo, 1, 2, true);
    assertTrue(!in_array(1, admin_ids(Arenas::search($pdo, ['date' => '2026-12-01'], $now)), true), 'search hides');
    assertApiCode('not_found', fn() => Arenas::detail($pdo, 1));
    assertApiCode('not_found', fn() => Slots::grid($pdo, $courtId, '2026-12-01', $now));
    assertApiCode('not_found', fn() => Bookings::create($pdo, 3, $courtId, '2026-12-01', [18], 'online', $now));
    $count = fn(array $areas) => array_sum(array_column($areas, 'arena_count'));
    assertTrue($count(Arenas::areas($pdo, $now)['areas']) < $count($before), 'areas count drops');
    assertTrue(!in_array(1, array_column(Stats::prices($pdo), 'arena_id'), true), 'prices hide');
    Admin::setBanned($pdo, 1, 2, false);
    assertEq($before, Arenas::areas($pdo, $now)['areas']);
    assertEq(1, Arenas::detail($pdo, 1)['id']);
    assertTrue(in_array(1, admin_ids(Arenas::search($pdo, ['date' => '2026-12-01'], $now)), true), 'search restored');
}

function test_cannot_ban_admin_or_self() {
    $pdo = resetDb();
    assertApiCode('bad_request', fn() => Admin::setBanned($pdo, 1, 1, true));
    $pdo->exec("INSERT INTO users (id, name, email, password_hash, role) VALUES (50, 'Admin Two', 'a2@kickslot.test', 'x', 'admin')");
    assertApiCode('bad_request', fn() => Admin::setBanned($pdo, 1, 50, true));
    assertApiCode('not_found', fn() => Admin::setBanned($pdo, 1, 9999, true));
    assertEq(0, (int)$pdo->query('SELECT COUNT(*) FROM users WHERE banned = 1')->fetchColumn());
}

function test_banned_user_cannot_log_in() {
    $pdo = resetDb();
    Admin::setBanned($pdo, 1, 3, true);
    $email = $pdo->query('SELECT email FROM users WHERE id = 3')->fetchColumn();
    assertApiCode('banned', fn() => (new Auth($pdo))->login($email, 'password123'));
}

function test_reset_no_shows_notifies() {
    $pdo = resetDb();
    $pdo->exec('UPDATE users SET no_show_count = 3 WHERE id = 3');
    Admin::resetNoShows($pdo, 3);
    assertEq(0, (int)$pdo->query('SELECT no_show_count FROM users WHERE id = 3')->fetchColumn());
    $n = $pdo->query("SELECT body, link FROM notifications WHERE user_id = 3 AND kind = 'no_show_reset'")->fetchAll(PDO::FETCH_ASSOC);
    assertEq(1, count($n));
    assertEq('bookings.html', $n[0]['link']);
    assertApiCode('not_found', fn() => Admin::resetNoShows($pdo, 9999));
}

function test_users_search_escapes_wildcards() {
    $pdo = resetDb();
    assertEq(5, Admin::users($pdo, '', 1)['total']);
    assertEq(1, Admin::users($pdo, 'player2@', 1)['total']);
    assertEq(0, Admin::users($pdo, '%', 1)['total']);
    assertEq(0, Admin::users($pdo, '_', 1)['total']);
    $u = Admin::users($pdo, 'Owner', 1);
    assertEq(2, $u['total']);
    assertEq(50, $u['per_page']);
    assertTrue(!array_key_exists('password_hash', $u['users'][0]));
}

function test_outbox_states_and_retry() {
    $pdo = resetDb();
    $pdo->exec('DELETE FROM email_outbox');
    $sent = adm_outbox($pdo, '2026-12-01 10:00:00', '', 1);
    $pend = adm_outbox($pdo, '', '', 2);
    $fail = adm_outbox($pdo, '', '', 5);
    $skip = adm_outbox($pdo, '', '2026-12-01 10:00:00', 0);
    assertEq(4, Admin::outbox($pdo, 'all', 1)['total']);
    foreach (['sent' => $sent, 'pending' => $pend, 'failed' => $fail, 'skipped' => $skip] as $s => $id) {
        $r = Admin::outbox($pdo, $s, 1);
        assertEq(1, $r['total'], $s);
        assertEq($id, $r['emails'][0]['id'], $s);
        assertEq($s, $r['emails'][0]['state'], $s);
        assertTrue(!array_key_exists('body', $r['emails'][0]), 'no body');
    }
    assertApiCode('bad_request', fn() => Admin::outbox($pdo, 'nope', 1));
    assertApiCode('bad_state', fn() => Admin::retry($pdo, $pend));
    assertApiCode('bad_state', fn() => Admin::retry($pdo, $sent));
    assertApiCode('bad_state', fn() => Admin::retry($pdo, $skip));
    assertApiCode('not_found', fn() => Admin::retry($pdo, 99999));
    Admin::retry($pdo, $fail);
    $r = $pdo->query("SELECT attempts, last_error FROM email_outbox WHERE id = $fail")->fetch(PDO::FETCH_ASSOC);
    assertEq(0, (int)$r['attempts']);
    assertEq(null, $r['last_error']);
}

function test_admin_actions_need_admin() {
    $pdo = resetDb();
    foreach ([2, 3] as $uid) {
        $_SESSION['uid'] = $uid;
        assertApiCode('forbidden', fn() => Auth::requireRole($pdo, 'admin'));
    }
    $_SESSION['uid'] = 1;
    assertEq(1, Auth::requireRole($pdo, 'admin')['id']);
    Admin::setBanned($pdo, 1, 3, true);
    $_SESSION['uid'] = 3;
    assertApiCode('login_required', fn() => Auth::requireRole($pdo, 'player'));
    unset($_SESSION['uid']);
}

function test_admin_bookings_filters_and_pages() {
    $pdo = resetDb();
    $ins = $pdo->prepare("INSERT INTO bookings (player_id, court_id, slot_date, hours, payment_mode, total_rs, pay_now_rs, due_at_ground_rs, status)
        VALUES (3, ?, ?, '18,19', 'ground', 4000, 0, 4000, ?)");
    for ($i = 0; $i < 55; $i++) {
        $ins->execute([1, '2026-12-01', 'confirmed']);
    }
    $ins->execute([105, '2026-12-03', 'cancelled']);
    $all = Admin::bookings($pdo, [], 1);
    assertEq(56, $all['total']);
    assertEq(50, count($all['bookings']));
    assertEq(6, count(Admin::bookings($pdo, [], 2)['bookings']));
    assertEq(['6 PM', '7 PM'], $all['bookings'][1]['labels']);
    assertEq(1, Admin::bookings($pdo, ['status' => 'cancelled'], 1)['total']);
    assertEq(1, Admin::bookings($pdo, ['from' => '2026-12-02'], 1)['total']);
    assertEq(55, Admin::bookings($pdo, ['to' => '2026-12-02'], 1)['total']);
    assertEq(1, Admin::bookings($pdo, ['arena_id' => '41'], 1)['total']);
    assertEq('Player One', $all['bookings'][0]['player_name']);
    assertApiCode('bad_request', fn() => Admin::bookings($pdo, ['status' => 'x'], 1));
    assertApiCode('bad_request', fn() => Admin::bookings($pdo, ['from' => '2026-13-45'], 1));
}

function test_admin_reviews_hide_recomputes() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    $pdo->exec("INSERT INTO bookings (player_id, court_id, slot_date, hours, payment_mode, total_rs, pay_now_rs, due_at_ground_rs, status)
        VALUES (3, 1, '2026-11-20', '19', 'online', 3500, 3500, 0, 'completed')");
    Reviews::create($pdo, 3, (int)$pdo->lastInsertId(), 4, 'Good', $now);
    $r = Admin::reviews($pdo, 1);
    assertTrue($r['total'] > 0, 'review created in test');
    $id = $r['reviews'][0]['id'];
    $arena = $r['reviews'][0]['arena_id'];
    $before = (int)$pdo->query("SELECT rating_count FROM arenas WHERE id = $arena")->fetchColumn();
    Admin::hideReview($pdo, $id, true);
    assertEq($before - 1, (int)$pdo->query("SELECT rating_count FROM arenas WHERE id = $arena")->fetchColumn());
    assertEq(true, Admin::reviews($pdo, 1)['reviews'][0]['hidden']);
    Admin::hideReview($pdo, $id, false);
    assertEq($before, (int)$pdo->query("SELECT rating_count FROM arenas WHERE id = $arena")->fetchColumn());
    assertApiCode('not_found', fn() => Admin::hideReview($pdo, 99999, true));
}


function test_add_sport_and_duplicate() {
    $pdo = resetDb();
    $id = Admin::addSport($pdo, ['name' => ' Squash ', 'slug' => 'squash', 'unit' => 'court']);
    assertEq(7, $id);
    $row = Sports::bySlug($pdo, 'squash');
    assertEq('Squash', $row['name']);
    assertEq(7, count(Admin::sports($pdo)));
    assertApiCode('bad_request', fn() => Admin::addSport($pdo, ['name' => 'Squash 2', 'slug' => 'squash', 'unit' => 'court']));
    foreach (['Bad Slug', 'x', '1ab', 'UPPER'] as $slug) {
        assertApiCode('bad_request', fn() => Admin::addSport($pdo, ['name' => 'Ok', 'slug' => $slug, 'unit' => 'court']));
    }
    assertApiCode('bad_request', fn() => Admin::addSport($pdo, ['name' => 'Ok', 'slug' => 'okay', 'unit' => 'arena']));
    assertApiCode('bad_request', fn() => Admin::addSport($pdo, ['name' => 'x', 'slug' => 'okay', 'unit' => 'court']));
}

function test_rename_sport() {
    $pdo = resetDb();
    Admin::renameSport($pdo, 1, '  Indoor Football ');
    assertEq('Indoor Football', Sports::bySlug($pdo, 'futsal')['name']);
    assertApiCode('bad_request', fn() => Admin::renameSport($pdo, 1, 'x'));
    assertApiCode('not_found', fn() => Admin::renameSport($pdo, 999, 'Whatever'));
}

function test_set_google_bounds() {
    $pdo = resetDb();
    assertApiCode('bad_request', fn() => Admin::setGoogle($pdo, 1, 5.1, 10, null));
    assertApiCode('bad_request', fn() => Admin::setGoogle($pdo, 1, -0.1, 10, null));
    assertApiCode('bad_request', fn() => Admin::setGoogle($pdo, 1, 4.5, -1, null));
    assertApiCode('bad_request', fn() => Admin::setGoogle($pdo, 1, 4.5, 10, 'javascript:alert(1)'));
    assertApiCode('not_found', fn() => Admin::setGoogle($pdo, 999, 4.5, 10, null));
    Admin::setGoogle($pdo, 1, 4.5, 120, 'https://g.example.com/p');
    $r = $pdo->query('SELECT google_rating, google_count, link_url FROM arenas WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
    assertEq('4.5', $r['google_rating']);
    assertEq(120, (int)$r['google_count']);
    assertEq('https://g.example.com/p', $r['link_url']);
    Admin::setGoogle($pdo, 1, null, null, '');
    $r = $pdo->query('SELECT google_rating, google_count, link_url FROM arenas WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
    assertEq([null, null, null], array_values($r));
}

function test_sports_admin_only() {
    $pdo = resetDb();
    foreach ([2, 3] as $uid) {
        $_SESSION['uid'] = $uid;
        assertApiCode('forbidden', fn() => Auth::requireRole($pdo, 'admin'));
    }
    $_SESSION['uid'] = 1;
    assertEq(6, count(Admin::sports($pdo)));
    unset($_SESSION['uid']);
}

function test_admin_venues_paginated_and_admin_only() {
    $pdo = resetDb();
    $ins = $pdo->prepare("INSERT INTO arenas (owner_id, area_id, name, open_hour, close_hour, status) VALUES (2, 1, ?, 10, 24, ?)");
    for ($i = 0; $i < 55; $i++) {
        $ins->execute(['Bulk Venue ' . $i, $i % 2 ? 'approved' : 'rejected']);
    }
    $base = (int)$pdo->query('SELECT COUNT(*) FROM arenas')->fetchColumn();
    $p1 = Admin::venues($pdo, '', 1);
    assertEq($base, $p1['total']);
    assertEq(50, count($p1['venues']));
    assertEq($base - 50, count(Admin::venues($pdo, '', 2)['venues']));
    assertEq(55, Admin::venues($pdo, 'Bulk Venue', 1)['total']);
    assertEq(0, Admin::venues($pdo, '%', 1)['total']);
    assertTrue(array_key_exists('google_rating', $p1['venues'][0]) && array_key_exists('link_url', $p1['venues'][0]), 'google fields');
    $statuses = array_unique(array_column($p1['venues'], 'status'));
    assertTrue(count($statuses) > 1, 'any status listed');
    foreach ([2, 3] as $uid) {
        $_SESSION['uid'] = $uid;
        assertApiCode('forbidden', fn() => Auth::requireRole($pdo, 'admin'));
    }
    unset($_SESSION['uid']);
}
