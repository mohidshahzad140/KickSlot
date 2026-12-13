<?php
function bk_court(PDO $pdo, int $id = 1): array {
    return $pdo->query("SELECT * FROM courts WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
}
function bk_count(PDO $pdo, int $playerId): int {
    return (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE player_id = $playerId")->fetchColumn();
}

function bk_gw(): Payments\MockGateway {
    return new Payments\MockGateway('test-secret', 'http://localhost/kickslot');
}
/** Confirms a booking and records the successful charge a real payment would have left behind. */
function bk_confirm(PDO $pdo, int $id, DateTimeImmutable $now): void {
    Bookings::confirm($pdo, $id, $now);
    $pdo->exec("INSERT INTO payments (booking_id, type, amount_rs, gateway, gateway_ref, status)
        SELECT id, 'charge', pay_now_rs, 'mock', CONCAT('bk', id), 'success' FROM bookings WHERE id = $id");
}
function test_quote_online_and_ground() {
    $pdo = resetDb();
    $court1 = bk_court($pdo);
    $arena = ['online_discount_pct' => 10, 'deposit_rs' => 500];
    assertEq(['total_rs' => 8000, 'pay_now_rs' => 7200, 'due_at_ground_rs' => 0], Bookings::quote($arena, $court1, [16, 17], 'online'));
    assertEq(['total_rs' => 8000, 'pay_now_rs' => 500, 'due_at_ground_rs' => 7500], Bookings::quote($arena, $court1, [16, 17], 'ground'));
    // deposit capped at total
    assertEq(['total_rs' => 300, 'pay_now_rs' => 300, 'due_at_ground_rs' => 0],
        Bookings::quote($arena, ['base_price' => 300, 'peak_price' => null, 'peak_start' => null, 'peak_end' => null], [12], 'ground'));
}

function test_create_holds_slots() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    $b = Bookings::create($pdo, 3, 1, '2026-12-01', [18, 19], 'online', $now);
    assertEq('pending_payment', $b['status']);
    assertEq(9000, (int)$b['total_rs']);
    assertEq('2026-12-01 12:10:00', $b['hold_expires_at']);
    $g = array_column(Slots::grid($pdo, 1, '2026-12-01', $now, 4), 'status', 'hour');
    assertEq('held', $g[18]);
    $g = array_column(Slots::grid($pdo, 1, '2026-12-01', $now, 3), 'status', 'hour');
    assertEq('mine', $g[18]); assertEq('mine', $g[19]); assertEq('free', $g[20]);
}

function test_second_booking_same_slot_conflicts() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    Bookings::create($pdo, 3, 1, '2026-12-01', [18], 'online', $now);
    try {
        Bookings::create($pdo, 4, 1, '2026-12-01', [18, 19], 'online', $now);
        throw new AssertionFailure('expected slot_taken');
    } catch (ApiError $e) {
        assertEq('slot_taken', $e->errorCode);
        assertEq('6 PM was just booked by someone else. Nothing was charged. Pick another slot.', $e->getMessage());
    }
    assertEq(0, bk_count($pdo, 4));
    assertEq(1, (int)$pdo->query('SELECT COUNT(*) FROM booking_slots')->fetchColumn());
    // own overlapping hold also conflicts
    assertApiCode('slot_taken', fn() => Bookings::create($pdo, 3, 1, '2026-12-01', [18], 'online', $now));
}

function test_cannot_book_blocked_or_past_hour() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    $pdo->exec("INSERT INTO blocked_slots (court_id, slot_date, hour) VALUES (1, '2026-12-01', 20)");
    assertApiCode('slot_unavailable', fn() => Bookings::create($pdo, 3, 1, '2026-12-01', [11], 'online', $now));
    assertApiCode('slot_unavailable', fn() => Bookings::create($pdo, 3, 1, '2026-12-01', [20], 'online', $now));
    assertApiCode('slot_unavailable', fn() => Bookings::create($pdo, 3, 1, '2026-12-01', [30], 'online', $now));
    assertApiCode('slot_unavailable', fn() => Bookings::create($pdo, 3, 1, '2026-12-01', [9], 'online', $now));
    assertApiCode('bad_date', fn() => Bookings::create($pdo, 3, 1, '2026-12-09', [18], 'online', $now));
    assertApiCode('bad_request', fn() => Bookings::create($pdo, 3, 1, '2026-12-01', [], 'online', $now));
    assertApiCode('bad_request', fn() => Bookings::create($pdo, 3, 1, '2026-12-01', [18, 18], 'online', $now));
    assertApiCode('bad_request', fn() => Bookings::create($pdo, 3, 1, '2026-12-01', [18], 'cash', $now));
    assertEq(0, bk_count($pdo, 3));
}

function test_create_rejects_unapproved_arena() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    $pdo->exec("UPDATE arenas SET status = 'pending' WHERE id = 1");
    assertApiCode('not_found', fn() => Bookings::create($pdo, 3, 1, '2026-12-01', [18], 'online', $now));
    assertApiCode('not_found', fn() => Bookings::create($pdo, 3, 999, '2026-12-01', [18], 'online', $now));
}

function test_hold_expiry_frees_slot() {
    $pdo = resetDb();
    $b = Bookings::create($pdo, 3, 1, '2026-12-01', [18], 'online', now('2026-12-01T12:00:00'));
    assertEq(0, Bookings::expireHolds($pdo, now('2026-12-01T12:09:59')));
    assertEq(1, Bookings::expireHolds($pdo, now('2026-12-01T12:10:00')));
    assertEq('expired', $pdo->query("SELECT status FROM bookings WHERE id = {$b['id']}")->fetchColumn());
    $b2 = Bookings::create($pdo, 4, 1, '2026-12-01', [18], 'online', now('2026-12-01T12:10:00'));
    assertEq('pending_payment', $b2['status']);
}

function test_create_expires_stale_holds_itself() {
    $pdo = resetDb();
    Bookings::create($pdo, 3, 1, '2026-12-01', [18], 'online', now('2026-12-01T12:00:00'));
    $b2 = Bookings::create($pdo, 4, 1, '2026-12-01', [18], 'online', now('2026-12-01T12:11:00'));
    assertEq('pending_payment', $b2['status']);
}

function test_grid_expires_holds() {
    $pdo = resetDb();
    Bookings::create($pdo, 3, 1, '2026-12-01', [18], 'online', now('2026-12-01T12:00:00'));
    $g = array_column(Slots::grid($pdo, 1, '2026-12-01', now('2026-12-01T12:20:00'), 4), 'status', 'hour');
    assertEq('free', $g[18]);
}

function test_confirm() {
    $pdo = resetDb();
    $b = Bookings::create($pdo, 3, 1, '2026-12-01', [18], 'online', now('2026-12-01T12:00:00'));
    assertEq(false, Bookings::confirm($pdo, (int)$b['id'], now('2026-12-01T12:10:00')));
    assertEq('expired', $pdo->query("SELECT status FROM bookings WHERE id = {$b['id']}")->fetchColumn());
    $b = Bookings::create($pdo, 3, 1, '2026-12-01', [18], 'online', now('2026-12-01T12:20:00'));
    assertEq(true, Bookings::confirm($pdo, (int)$b['id'], now('2026-12-01T12:25:00')));
    $r = $pdo->query("SELECT status, hold_expires_at FROM bookings WHERE id = {$b['id']}")->fetch(PDO::FETCH_ASSOC);
    assertEq('confirmed', $r['status']); assertEq(null, $r['hold_expires_at']);
    assertEq(false, Bookings::confirm($pdo, (int)$b['id'], now('2026-12-01T12:26:00')));
}

function test_no_show_player_cannot_pay_at_ground() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    $pdo->exec('UPDATE users SET no_show_count = 2 WHERE id = 3');
    assertApiCode('pay_online_only', fn() => Bookings::create($pdo, 3, 1, '2026-12-01', [18], 'ground', $now));
    assertEq(0, bk_count($pdo, 3));
    $b = Bookings::create($pdo, 3, 1, '2026-12-01', [18], 'online', $now);
    assertEq('pending_payment', $b['status']);
    $pdo->exec('UPDATE users SET no_show_count = 1 WHERE id = 4');
    $g = Bookings::create($pdo, 4, 1, '2026-12-01', [20], 'ground', $now);
    assertEq(500, (int)$g['pay_now_rs']);
}

function test_cancel_refund_boundary() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    $a = Bookings::create($pdo, 3, 1, '2026-12-01', [18], 'online', $now);
    $b = Bookings::create($pdo, 3, 1, '2026-12-01', [19], 'online', $now);
    bk_confirm($pdo, (int)$a['id'], $now); bk_confirm($pdo, (int)$b['id'], $now);
    assertApiCode('not_found', fn() => Bookings::cancelByPlayer($pdo, 4, (int)$a['id'], now('2026-12-01T15:00:00'), bk_gw()));
    $r = Bookings::cancelByPlayer($pdo, 3, (int)$a['id'], now('2026-12-01T15:00:00'), bk_gw());
    assertEq((int)$a['pay_now_rs'], $r['refund_rs']);
    $r = Bookings::cancelByPlayer($pdo, 3, (int)$b['id'], now('2026-12-01T16:01:00'), bk_gw());
    assertEq(0, $r['refund_rs']);
    assertApiCode('not_cancellable', fn() => Bookings::cancelByPlayer($pdo, 3, (int)$a['id'], now('2026-12-01T15:00:00'), bk_gw()));
    $row = $pdo->query("SELECT status, cancelled_by FROM bookings WHERE id = {$a['id']}")->fetch(PDO::FETCH_ASSOC);
    assertEq('cancelled', $row['status']); assertEq('player', $row['cancelled_by']);
    assertEq(0, (int)$pdo->query('SELECT COUNT(*) FROM booking_slots')->fetchColumn());
    // slot is free again
    $c = Bookings::create($pdo, 4, 1, '2026-12-01', [18], 'online', now('2026-12-01T15:00:00'));
    assertEq('pending_payment', $c['status']);
    assertApiCode('not_found', fn() => Bookings::cancelByPlayer($pdo, 3, 9999, $now, bk_gw()));
}

function test_for_player_lists_with_cancel_flags() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    $a = Bookings::create($pdo, 3, 1, '2026-12-01', [18, 19], 'online', $now);
    bk_confirm($pdo, (int)$a['id'], $now);
    $p = Bookings::create($pdo, 3, 1, '2026-12-02', [18], 'online', $now);
    Bookings::create($pdo, 4, 1, '2026-12-02', [20], 'online', $now);
    $list = Bookings::forPlayer($pdo, 3, now('2026-12-01T12:05:00'));
    assertEq(2, count($list));
    $by = array_column($list, null, 'id');
    $x = $by[(int)$a['id']];
    assertEq(['6 PM', '7 PM'], $x['labels']);
    assertTrue(str_starts_with($x['arena_name'], 'Backyard Football'));
    assertTrue(str_starts_with($x['court_name'], "Futsal, "));
    assertEq(true, $x['can_cancel']);
    assertEq((int)$a['pay_now_rs'], $x['refund_if_cancelled']);
    assertEq(false, $by[(int)$p['id']]['can_cancel']);
    $late = Bookings::forPlayer($pdo, 3, now('2026-12-01T16:00:00'));
    $x = array_column($late, null, 'id')[(int)$a['id']];
    assertEq(true, $x['can_cancel']); assertEq(0, $x['refund_if_cancelled']);
    $started = Bookings::forPlayer($pdo, 3, now('2026-12-01T18:30:00'));
    assertEq(false, array_column($started, null, 'id')[(int)$a['id']]['can_cancel']);
}

function test_cannot_cancel_after_game_started() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    $a = Bookings::create($pdo, 3, 1, '2026-12-01', [18], 'online', $now);
    bk_confirm($pdo, (int)$a['id'], $now);
    assertApiCode('not_cancellable', fn() => Bookings::cancelByPlayer($pdo, 3, (int)$a['id'], now('2026-12-01T18:00:00'), bk_gw()));
    assertApiCode('not_cancellable', fn() => Bookings::cancelByPlayer($pdo, 3, (int)$a['id'], now('2026-12-01T18:30:00'), bk_gw()));
    assertEq('confirmed', $pdo->query("SELECT status FROM bookings WHERE id = {$a['id']}")->fetchColumn());
}

function test_partial_insert_rolled_back_on_later_hour_conflict() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    Bookings::create($pdo, 3, 1, '2026-12-01', [20], 'online', $now);
    try {
        Bookings::create($pdo, 4, 1, '2026-12-01', [18, 19, 20], 'online', $now);
        throw new AssertionFailure('expected slot_taken');
    } catch (ApiError $e) {
        assertEq('slot_taken', $e->errorCode);
        assertEq('8 PM was just booked by someone else. Nothing was charged. Pick another slot.', $e->getMessage());
    }
    assertEq(0, bk_count($pdo, 4));
    assertEq(1, (int)$pdo->query('SELECT COUNT(*) FROM booking_slots')->fetchColumn());
    $g = array_column(Slots::grid($pdo, 1, '2026-12-01', $now, 4), 'status', 'hour');
    assertEq('free', $g[18]); assertEq('free', $g[19]);
}

function test_after_midnight_hour_refund_boundary() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    $a = Bookings::create($pdo, 3, 1, '2026-12-01', [25], 'online', $now); // starts 2026-12-02 01:00
    bk_confirm($pdo, (int)$a['id'], $now);
    $l = Bookings::forPlayer($pdo, 3, now('2026-12-01T22:00:00'));
    assertEq((int)$a["pay_now_rs"], $l[0]["refund_if_cancelled"]);
    assertEq(0, Bookings::cancelByPlayer($pdo, 3, (int)$a['id'], now('2026-12-01T22:00:01'), bk_gw())['refund_rs']);
    $b = Bookings::create($pdo, 3, 1, '2026-12-01', [25], 'online', now('2026-12-01T22:00:02'));
    bk_confirm($pdo, (int)$b['id'], now('2026-12-01T22:00:02'));
    assertEq((int)$b['pay_now_rs'], Bookings::cancelByPlayer($pdo, 3, (int)$b['id'], now('2026-12-01T22:00:00'), bk_gw())['refund_rs']);
}

function test_for_player_includes_cancelled_and_expired() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    $a = Bookings::create($pdo, 3, 1, '2026-12-01', [18, 19], 'online', $now);
    bk_confirm($pdo, (int)$a['id'], $now);
    Bookings::cancelByPlayer($pdo, 3, (int)$a['id'], now('2026-12-01T13:00:00'), bk_gw());
    Bookings::create($pdo, 3, 1, '2026-12-01', [21], 'online', now('2026-12-01T13:00:00'));
    $list = Bookings::forPlayer($pdo, 3, now('2026-12-01T14:00:00'));
    $by = array_column($list, null, 'id');
    assertEq('cancelled', $by[(int)$a['id']]['status']);
    assertEq(['6 PM', '7 PM'], $by[(int)$a['id']]['labels']);
    assertEq(false, $by[(int)$a['id']]['can_cancel']);
    assertEq(0, $by[(int)$a['id']]['refund_if_cancelled']);
    $statuses = array_column($list, 'status');
    assertTrue(in_array('expired', $statuses, true));
}
