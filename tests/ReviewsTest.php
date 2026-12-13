<?php
function rv_booking(PDO $pdo, int $court, string $date, array $hours, string $status = 'confirmed', int $player = 3): int {
    $pdo->prepare('INSERT INTO bookings (player_id, court_id, slot_date, hours, payment_mode, total_rs, pay_now_rs, due_at_ground_rs, status)
        VALUES (?, ?, ?, ?, ?, 1000, 1000, 0, ?)')->execute([$player, $court, $date, implode(',', $hours), 'online', $status]);
    return (int)$pdo->lastInsertId();
}
function rv_arena(PDO $pdo, int $id): array {
    return $pdo->query("SELECT rating_avg, rating_count FROM arenas WHERE id=$id")->fetch(PDO::FETCH_ASSOC);
}
/** Fixture arena 41 (pending, court 105). The seed has no reviews, so counts start at zero. */
function rv_clean(): PDO {
    $pdo = resetDb();
    return $pdo;
}

function test_review_after_game_updates_rating() {
    $pdo = rv_clean(); $now = now('2026-12-01T12:00:00');
    $a = rv_booking($pdo, 105, '2026-11-25', [18]);
    $b = rv_booking($pdo, 105, '2026-11-26', [18]);
    Reviews::create($pdo, 3, $a, 4, 'Good', $now);
    $r = rv_arena($pdo, 41);
    assertEq(4.0, (float)$r['rating_avg']);
    assertEq(1, (int)$r['rating_count']);
    Reviews::create($pdo, 3, $b, 5, null, $now);
    $r = rv_arena($pdo, 41);
    assertEq(4.5, (float)$r['rating_avg']);
    assertEq(2, (int)$r['rating_count']);
}

function test_cannot_review_before_end_or_twice() {
    $pdo = rv_clean();
    $b = rv_booking($pdo, 105, '2026-12-01', [18, 19]);
    assertApiCode('bad_state', fn() => Reviews::create($pdo, 3, $b, 4, null, now('2026-12-01T19:59:00')));
    Reviews::create($pdo, 3, $b, 4, null, now('2026-12-01T20:00:00'));
    assertApiCode('bad_state', fn() => Reviews::create($pdo, 3, $b, 5, null, now('2026-12-02T10:00:00')));
}

function test_cannot_review_others_or_no_show_or_cancelled() {
    $pdo = rv_clean(); $now = now('2026-12-01T12:00:00');
    $b = rv_booking($pdo, 105, '2026-11-25', [18]);
    assertApiCode('forbidden', fn() => Reviews::create($pdo, 4, $b, 4, null, $now));
    $n = rv_booking($pdo, 105, '2026-11-26', [18], 'no_show');
    $c = rv_booking($pdo, 105, '2026-11-27', [18], 'cancelled');
    assertApiCode('bad_state', fn() => Reviews::create($pdo, 3, $n, 4, null, $now));
    assertApiCode('bad_state', fn() => Reviews::create($pdo, 3, $c, 4, null, $now));
}

function test_validation() {
    $pdo = rv_clean(); $now = now('2026-12-01T12:00:00');
    $b = rv_booking($pdo, 105, '2026-11-25', [18]);
    assertApiCode('bad_request', fn() => Reviews::create($pdo, 3, $b, 0, null, $now));
    assertApiCode('bad_request', fn() => Reviews::create($pdo, 3, $b, 6, null, $now));
    assertApiCode('bad_request', fn() => Reviews::create($pdo, 3, $b, 4, str_repeat('a', 1001), $now));
    assertEq(0, (int)$pdo->query('SELECT COUNT(*) FROM reviews WHERE arena_id = 41')->fetchColumn());
    Reviews::create($pdo, 3, $b, 4, "  \n ", $now);
    assertEq(null, $pdo->query("SELECT body FROM reviews WHERE booking_id=$b")->fetchColumn() ?: null);
}

function test_marking_no_show_hides_review() {
    $pdo = rv_clean(); $now = now('2026-12-01T12:00:00');
    $a = rv_booking($pdo, 105, '2026-11-25', [18]);
    $b = rv_booking($pdo, 105, '2026-11-26', [18], 'confirmed', 4);
    Reviews::create($pdo, 3, $a, 3, null, $now);
    Reviews::create($pdo, 4, $b, 5, null, $now);
    assertEq(4.0, (float)rv_arena($pdo, 41)['rating_avg']);
    $pdo->exec('UPDATE arenas SET owner_id = 2 WHERE id = 41');
    OwnerSchedule::mark($pdo, 2, $b, 'no_show', $now);
    assertEq(1, (int)$pdo->query("SELECT hidden FROM reviews WHERE booking_id=$b")->fetchColumn());
    $r = rv_arena($pdo, 41);
    assertEq(3.0, (float)$r['rating_avg']);
    assertEq(1, (int)$r['rating_count']);
}

function test_for_arena_hides_hidden_and_last_name() {
    $pdo = rv_clean(); $now = now('2026-12-01T12:00:00');
    $a = rv_booking($pdo, 105, '2026-11-25', [18]);
    $b = rv_booking($pdo, 105, '2026-11-26', [18], 'confirmed', 4);
    Reviews::create($pdo, 3, $a, 3, 'ok', $now);
    Reviews::create($pdo, 4, $b, 5, 'great', $now);
    $id = (int)$pdo->query("SELECT id FROM reviews WHERE booking_id=$b")->fetchColumn();
    Reviews::setHidden($pdo, $id, true);
    $out = Reviews::forArena($pdo, 41, 1);
    assertEq(1, $out['total']);
    assertEq(10, $out['per_page']);
    assertEq('Player', $out['reviews'][0]['player_first_name']);
    assertEq(3, $out['reviews'][0]['stars']);
    assertTrue(!array_key_exists('player_name', $out['reviews'][0]));
}

function test_seed_has_no_reviews_and_zero_ratings() {
    $pdo = resetDb();
    assertEq(0, (int)$pdo->query('SELECT COUNT(*) FROM reviews')->fetchColumn());
    assertEq(0, (int)$pdo->query('SELECT COUNT(*) FROM arenas WHERE rating_count <> 0 OR rating_avg <> 0')->fetchColumn());
    assertEq(41, (int)$pdo->query('SELECT COUNT(*) FROM arenas')->fetchColumn());
}

function test_for_player_can_review_and_review() {
    $pdo = rv_clean(); $now = now('2026-12-01T12:00:00');
    $a = rv_booking($pdo, 105, '2026-11-25', [18]);
    $f = rv_booking($pdo, 105, '2026-12-05', [18]);
    $by = fn() => array_column(Bookings::forPlayer($pdo, 3, $now), null, 'id');
    assertEq(true, $by()[$a]['can_review']);
    assertEq(null, $by()[$a]['review']);
    assertEq(false, $by()[$f]['can_review']);
    Reviews::create($pdo, 3, $a, 4, 'Nice', $now);
    assertEq(false, $by()[$a]['can_review']);
    assertEq(['stars' => 4, 'body' => 'Nice'], $by()[$a]['review']);
}
