<?php
function test_hour_price_peak() {
    $c = ['base_price'=>3500,'peak_price'=>4500,'peak_start'=>17,'peak_end'=>23];
    assertEq(3500, Slots::hourPrice($c, 16));
    assertEq(4500, Slots::hourPrice($c, 17));
    assertEq(3500, Slots::hourPrice($c, 23));
}
function test_hour_label_after_midnight() {
    assertEq('10 AM', Slots::hourLabel(10)); assertEq('12 AM', Slots::hourLabel(24)); assertEq('1 AM', Slots::hourLabel(25));
    assertEq('12 PM', Slots::hourLabel(12)); assertEq('11 PM', Slots::hourLabel(23));
}
function test_grid_marks_past_blocked_and_late_night() {
    $pdo = resetDb(); $now = now('2026-12-01T15:30:00');
    $pdo->exec("INSERT INTO blocked_slots (court_id, slot_date, hour) VALUES (1, '2026-12-01', 20)");
    $g = array_column(Slots::grid($pdo, 1, '2026-12-01', $now), 'status', 'hour');
    assertEq('past', $g[15]); assertEq('free', $g[16]); assertEq('blocked', $g[20]); assertEq('free', $g[25]);
    assertEq(19, count($g)); // arena 1 is open 10 to 29
}
function test_grid_marks_booked_held_mine() {
    $pdo = resetDb(); $now = now('2026-12-01T09:00:00');
    $pdo->exec("INSERT INTO bookings (player_id, court_id, slot_date, payment_mode, total_rs, pay_now_rs, due_at_ground_rs, status)
        VALUES (3, 1, '2026-12-01', 'ground', 3500, 0, 3500, 'confirmed'), (4, 1, '2026-12-01', 'online', 3500, 500, 3000, 'pending_payment')");
    $ids = $pdo->query("SELECT id FROM bookings ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    $pdo->exec("INSERT INTO booking_slots (booking_id, court_id, slot_date, hour) VALUES ({$ids[0]},1,'2026-12-01',12), ({$ids[1]},1,'2026-12-01',13)");
    $g = array_column(Slots::grid($pdo, 1, '2026-12-01', $now, 5), 'status', 'hour');
    assertEq('booked', $g[12]); assertEq('held', $g[13]);
    $g = array_column(Slots::grid($pdo, 1, '2026-12-01', $now, 3), 'status', 'hour');
    assertEq('mine', $g[12]); assertEq('held', $g[13]);
    $g = array_column(Slots::grid($pdo, 1, '2026-12-01', $now, 4), 'status', 'hour');
    assertEq('mine', $g[13]); assertEq('booked', $g[12]);
}
function test_grid_rejects_date_outside_window() {
    assertApiCode('bad_date', fn() => Slots::grid(resetDb(), 1, '2026-12-08', now('2026-12-01T10:00:00')));
    assertApiCode('bad_date', fn() => Slots::grid(resetDb(), 1, 'nonsense', now('2026-12-01T10:00:00')));
}
function test_window_has_seven_days() {
    $w = Slots::window(now('2026-12-01T10:00:00'));
    assertEq(7, count($w)); assertEq('2026-12-01', $w[0]); assertEq('2026-12-07', $w[6]);
}
function test_window_uses_operating_day_after_midnight() {
    $now = now('2026-12-02T00:30:00');
    assertEq('2026-12-01', Slots::window($now)[0]);
    $g = array_column(Slots::grid(resetDb(), 1, '2026-12-01', $now), 'status', 'hour');
    assertEq('past', $g[24]); assertEq('free', $g[25]);
    assertEq('2026-12-02', Slots::window(now('2026-12-02T06:00:00'))[0]);
}
function test_grid_hides_pending_arena_courts() {
    $pdo = resetDb();
    $pdo->exec("INSERT INTO courts (id, arena_id, name, base_price) VALUES (900, 41, 'Hidden', 3000)");
    assertApiCode('not_found', fn() => Slots::grid($pdo, 900, '2026-12-01', now('2026-12-01T09:00:00')));
}
function test_grid_ignores_cancelled_booking_slot_rows() {
    $pdo = resetDb();
    $pdo->exec("INSERT INTO bookings (player_id, court_id, slot_date, payment_mode, total_rs, pay_now_rs, due_at_ground_rs, status)
        VALUES (3, 1, '2026-12-01', 'ground', 3500, 0, 3500, 'cancelled')");
    $id = (int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO booking_slots (booking_id, court_id, slot_date, hour) VALUES ($id,1,'2026-12-01',12)");
    $g = array_column(Slots::grid($pdo, 1, '2026-12-01', now('2026-12-01T09:00:00')), 'status', 'hour');
    assertEq('free', $g[12]);
}
