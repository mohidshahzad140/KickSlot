<?php
/** Inserts a booking (+ slots, + success charge when money was paid) directly, no Bookings::create. */
function os_booking(PDO $pdo, int $court, string $date, array $hours, string $status = 'confirmed', string $mode = 'online',
        int $payNow = 6300, int $total = 7000, int $player = 3): int {
    $due = $mode === 'ground' ? $total - $payNow : 0;
    $hold = $status === 'pending_payment' ? '2026-12-01 23:00:00' : null;
    $pdo->prepare('INSERT INTO bookings (player_id, court_id, slot_date, hours, payment_mode, total_rs, pay_now_rs, due_at_ground_rs, status, hold_expires_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$player, $court, $date, implode(',', $hours), $mode, $total, $payNow, $due, $status, $hold]);
    $id = (int)$pdo->lastInsertId();
    if (!in_array($status, ['cancelled', 'expired'], true)) {
        foreach ($hours as $h) {
            $pdo->prepare('INSERT INTO booking_slots (booking_id, court_id, slot_date, hour) VALUES (?, ?, ?, ?)')->execute([$id, $court, $date, $h]);
        }
    }
    if ($payNow > 0 && in_array($status, ['confirmed', 'completed', 'no_show'], true)) {
        $pdo->prepare("INSERT INTO payments (booking_id, type, amount_rs, gateway, gateway_ref, status) VALUES (?, 'charge', ?, 'mock', ?, 'success')")
            ->execute([$id, $payNow, "os$id"]);
    }
    return $id;
}
function os_gw(bool $ok = true): Payments\Gateway {
    return new class($ok) implements Payments\Gateway {
        public function __construct(private bool $ok) {}
        public function name(): string { return 'mock'; }
        public function start(array $payment, array $booking): string { return ''; }
        public function verify(array $request): array { return ['ref' => '', 'success' => true]; }
        public function refund(array $payment, int $amountRs): bool { return $this->ok; }
    };
}
function os_status(PDO $pdo, int $id): string { return (string)$pdo->query("SELECT status FROM bookings WHERE id=$id")->fetchColumn(); }
function os_noshow(PDO $pdo, int $p = 3): int { return (int)$pdo->query("SELECT no_show_count FROM users WHERE id=$p")->fetchColumn(); }

function test_day_shows_free_blocked_booked() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    $b = os_booking($pdo, 1, '2026-12-01', [18, 19]);
    $pdo->exec("INSERT INTO blocked_slots (court_id, slot_date, hour, reason) VALUES (1, '2026-12-01', 20, 'Maintenance')");
    $d = OwnerSchedule::day($pdo, 2, 1, '2026-12-01', $now);
    assertEq(range(10, 28), array_column($d['hours'], 'hour'));
    $by = array_column($d['hours'], null, 'hour');
    assertEq('blocked', $by[20]['state']);
    assertEq('Maintenance', $by[20]['reason']);
    assertEq('free', $by[21]['state']);
    foreach ([18, 19] as $h) {
        assertEq('booked', $by[$h]['state']);
        assertEq('Player One', $by[$h]['booking']['player_name']);
        assertEq($b, $by[$h]['booking']['id']);
        assertEq(['cancel'], $by[$h]['booking']['actions']);
    }
}

function test_day_includes_booked_hours_outside_hours_and_checks_date() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    os_booking($pdo, 1, '2026-12-01', [8]); // before the 10:00 opening
    $by = array_column(OwnerSchedule::day($pdo, 2, 1, '2026-12-01', $now)['hours'], null, 'hour');
    assertEq('booked', $by[8]['state']);
    assertApiCode('bad_request', fn() => OwnerSchedule::day($pdo, 2, 1, '2026-12-09', $now));
    assertApiCode('bad_request', fn() => OwnerSchedule::day($pdo, 2, 1, '2026-10-01', $now));
    assertApiCode('bad_request', fn() => OwnerSchedule::day($pdo, 2, 1, 'nope', $now));
    OwnerSchedule::day($pdo, 2, 1, '2026-11-01', $now); // 30 days back is fine
}

function test_block_unblock_and_reason() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    OwnerSchedule::block($pdo, 2, 1, '2026-12-01', 20, 'Rain', $now);
    OwnerSchedule::block($pdo, 2, 1, '2026-12-01', 20, 'Rain', $now); // idempotent
    assertEq(1, (int)$pdo->query('SELECT COUNT(*) FROM blocked_slots')->fetchColumn());
    assertApiCode('bad_request', fn() => OwnerSchedule::block($pdo, 2, 1, '2026-12-01', 21, str_repeat('x', 256), $now));
    assertApiCode('bad_request', fn() => OwnerSchedule::block($pdo, 2, 1, '2026-12-01', 9, null, $now)); // before opening
    assertApiCode('bad_request', fn() => OwnerSchedule::block($pdo, 2, 1, '2026-12-01', 29, null, $now)); // at closing
    OwnerSchedule::unblock($pdo, 2, 1, '2026-12-01', 20);
    assertEq(0, (int)$pdo->query('SELECT COUNT(*) FROM blocked_slots')->fetchColumn());
}

function test_block_booked_hour_is_slot_taken() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    os_booking($pdo, 1, '2026-12-01', [18]);
    os_booking($pdo, 1, '2026-12-01', [19], 'pending_payment', 'online', 6300, 7000, 4);
    assertApiCode('slot_taken', fn() => OwnerSchedule::block($pdo, 2, 1, '2026-12-01', 18, null, $now));
    assertApiCode('slot_taken', fn() => OwnerSchedule::block($pdo, 2, 1, '2026-12-01', 19, null, $now));
    assertEq(0, (int)$pdo->query('SELECT COUNT(*) FROM blocked_slots')->fetchColumn());
}

function test_block_ignores_expired_unswept_hold() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    $id = os_booking($pdo, 1, '2026-12-01', [18], 'pending_payment');
    $pdo->exec("UPDATE bookings SET hold_expires_at = '2026-12-01 11:00:00' WHERE id = $id");
    OwnerSchedule::block($pdo, 2, 1, '2026-12-01', 18, null, $now);
    assertEq('expired', os_status($pdo, $id));
}

function test_block_past_hour_rejected() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    assertApiCode('bad_request', fn() => OwnerSchedule::block($pdo, 2, 1, '2026-12-01', 11, null, $now));
    assertApiCode('bad_request', fn() => OwnerSchedule::block($pdo, 2, 1, '2026-11-30', 18, null, $now));
    assertApiCode('bad_request', fn() => OwnerSchedule::block($pdo, 2, 1, '2026-12-08', 18, null, $now));
}

function test_owner_cancel_refunds_full_even_within_3h() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    $id = os_booking($pdo, 1, '2026-12-01', [13]); // starts in 1 hour
    $r = OwnerSchedule::cancel($pdo, 2, $id, $now, os_gw());
    assertEq(['refunded_rs' => 6300, 'refund' => 'success'], $r);
    assertEq('cancelled', os_status($pdo, $id));
    assertEq('owner', $pdo->query("SELECT cancelled_by FROM bookings WHERE id=$id")->fetchColumn());
    assertEq(0, (int)$pdo->query("SELECT COUNT(*) FROM booking_slots WHERE booking_id=$id")->fetchColumn());
    assertEq(6300, (int)$pdo->query("SELECT SUM(amount_rs) FROM payments WHERE booking_id=$id AND type='refund' AND status='success'")->fetchColumn());
}

function test_owner_cancel_nets_prior_refunds_and_failed_refund_recorded() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    $id = os_booking($pdo, 1, '2026-12-01', [18]);
    $pdo->exec("INSERT INTO payments (booking_id, type, amount_rs, gateway, gateway_ref, status) VALUES ($id, 'refund', 300, 'mock', 'pre$id', 'success')");
    $r = OwnerSchedule::cancel($pdo, 2, $id, $now, os_gw(false));
    assertEq('failed', $r['refund']);
    assertEq(6000, $r['owed_rs']);
    assertEq('cancelled', os_status($pdo, $id));
    // ground booking with no money paid: nothing to refund
    $g = os_booking($pdo, 2, '2026-12-01', [18], 'confirmed', 'ground', 0, 7000);
    assertEq(['refunded_rs' => 0, 'refund' => 'none'], OwnerSchedule::cancel($pdo, 2, $g, $now, os_gw()));
}

function test_cancel_pending_or_started_is_bad_state() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    $p = os_booking($pdo, 1, '2026-12-01', [18], 'pending_payment');
    $s = os_booking($pdo, 1, '2026-12-01', [11]); // started at 11:00
    assertApiCode('bad_state', fn() => OwnerSchedule::cancel($pdo, 2, $p, $now, os_gw()));
    assertApiCode('bad_state', fn() => OwnerSchedule::cancel($pdo, 2, $s, $now, os_gw()));
    assertEq('pending_payment', os_status($pdo, $p));
    assertEq('confirmed', os_status($pdo, $s));
}

function test_mark_no_show_and_correct() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    $id = os_booking($pdo, 1, '2026-12-01', [11, 12]);
    $future = os_booking($pdo, 1, '2026-12-01', [18]);
    assertApiCode('bad_state', fn() => OwnerSchedule::mark($pdo, 2, $future, 'no_show', $now));
    assertApiCode('bad_request', fn() => OwnerSchedule::mark($pdo, 2, $id, 'cancelled', $now));
    OwnerSchedule::mark($pdo, 2, $id, 'no_show', $now);
    assertEq(1, os_noshow($pdo));
    OwnerSchedule::mark($pdo, 2, $id, 'completed', $now);
    assertEq(0, os_noshow($pdo));
    OwnerSchedule::mark($pdo, 2, $id, 'no_show', $now);
    assertEq(1, os_noshow($pdo));
    assertApiCode('bad_state', fn() => OwnerSchedule::mark($pdo, 2, $id, 'no_show', $now)); // same state
    $pdo->exec('UPDATE users SET no_show_count = 0 WHERE id = 3');
    OwnerSchedule::mark($pdo, 2, $id, 'completed', $now);
    assertEq(0, os_noshow($pdo)); // never below 0
}

function test_cash_only_ground() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    $on = os_booking($pdo, 1, '2026-12-01', [18]);
    $gr = os_booking($pdo, 1, '2026-12-01', [19], 'confirmed', 'ground', 500, 3500);
    $pe = os_booking($pdo, 1, '2026-12-01', [20], 'pending_payment', 'ground', 500, 3500);
    assertApiCode('bad_state', fn() => OwnerSchedule::cash($pdo, 2, $on, true, $now));
    assertApiCode('bad_state', fn() => OwnerSchedule::cash($pdo, 2, $pe, true, $now));
    OwnerSchedule::cash($pdo, 2, $gr, true, $now);
    assertEq(1, (int)$pdo->query("SELECT cash_received FROM bookings WHERE id=$gr")->fetchColumn());
    OwnerSchedule::cash($pdo, 2, $gr, false, $now);
    assertEq(0, (int)$pdo->query("SELECT cash_received FROM bookings WHERE id=$gr")->fetchColumn());
    $by = array_column(OwnerSchedule::day($pdo, 2, 1, '2026-12-01', $now)['hours'], null, 'hour');
    assertEq(['cancel', 'cash'], $by[19]['booking']['actions']);
    assertEq([], $by[20]['booking']['actions']);
}

function test_actions_on_changed_booking_are_bad_state() {
    $pdo = resetDb(); $now = now('2026-12-01T09:00:00');
    $b = Bookings::create($pdo, 3, 1, '2026-12-01', [11], 'ground', $now);
    Bookings::confirm($pdo, (int)$b['id'], $now);
    Bookings::cancelByPlayer($pdo, 3, (int)$b['id'], $now, os_gw());
    $later = now('2026-12-01T12:00:00');
    assertApiCode('bad_state', fn() => OwnerSchedule::cancel($pdo, 2, (int)$b['id'], $later, os_gw()));
    assertApiCode('bad_state', fn() => OwnerSchedule::mark($pdo, 2, (int)$b['id'], 'no_show', $later));
    assertApiCode('bad_state', fn() => OwnerSchedule::cash($pdo, 2, (int)$b['id'], true, $now));
    assertEq('cancelled', os_status($pdo, (int)$b['id']));
    assertEq(0, os_noshow($pdo));
}

function test_late_night_hours_follow_operating_day() {
    $pdo = resetDb();
    $id = os_booking($pdo, 1, '2026-12-01', [25]); // starts 2026-12-02 01:00
    $at30 = now('2026-12-02T00:30:00');
    $by = array_column(OwnerSchedule::day($pdo, 2, 1, '2026-12-01', $at30)['hours'], null, 'hour');
    assertEq(['cancel'], $by[25]['booking']['actions']);
    assertApiCode('bad_state', fn() => OwnerSchedule::mark($pdo, 2, $id, 'no_show', $at30));
    $at105 = now('2026-12-02T01:05:00');
    $by = array_column(OwnerSchedule::day($pdo, 2, 1, '2026-12-01', $at105)['hours'], null, 'hour');
    assertEq(['completed', 'no_show'], $by[25]['booking']['actions']);
    assertApiCode('bad_state', fn() => OwnerSchedule::cancel($pdo, 2, $id, $at105, os_gw()));
    OwnerSchedule::mark($pdo, 2, $id, 'no_show', $at105);
    assertEq('no_show', os_status($pdo, $id));
    // cancel at 00:30 is allowed on a fresh booking
    $pdo->exec("DELETE FROM booking_slots WHERE booking_id = $id");
    $id2 = os_booking($pdo, 1, '2026-12-01', [25], 'confirmed', 'online', 6300, 7000, 4);
    OwnerSchedule::cancel($pdo, 2, $id2, $at30, os_gw());
    assertEq('cancelled', os_status($pdo, $id2));
}

function test_bookings_list_filters_and_pages() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    $a = os_booking($pdo, 1, '2026-12-01', [18]);
    $b = os_booking($pdo, 2, '2026-12-02', [19]);
    $c = os_booking($pdo, 1, '2026-12-02', [20, 21], 'cancelled');
    $r = OwnerSchedule::bookings($pdo, 2, 1, [], 1, $now);
    assertEq(3, $r['total']); assertEq(50, $r['per_page']); assertEq(1, $r['page']);
    assertEq([$c, $b, $a], array_column($r['bookings'], 'id')); // date DESC, first hour DESC
    assertEq("Futsal, Turf 2", $r['bookings'][1]['court_name']);
    assertEq('Player One', $r['bookings'][0]['player_name']);
    assertEq(1, OwnerSchedule::bookings($pdo, 2, 1, ['court_id' => 2], 1, $now)['total']);
    assertEq([$c], array_column(OwnerSchedule::bookings($pdo, 2, 1, ['status' => 'cancelled'], 1, $now)['bookings'], 'id'));
    assertEq(2, OwnerSchedule::bookings($pdo, 2, 1, ['from' => '2026-12-02'], 1, $now)['total']);
    assertEq(1, OwnerSchedule::bookings($pdo, 2, 1, ['to' => '2026-12-01'], 1, $now)['total']);
    assertEq([], OwnerSchedule::bookings($pdo, 2, 1, [], 2, $now)['bookings']);
    assertApiCode('bad_request', fn() => OwnerSchedule::bookings($pdo, 2, 1, ['status' => 'weird'], 1, $now));
    assertApiCode('bad_request', fn() => OwnerSchedule::bookings($pdo, 2, 1, ['from' => 'x'], 1, $now));
    assertApiCode('forbidden', fn() => OwnerSchedule::bookings($pdo, 2, 1, ['court_id' => 10], 1, $now)); // another arena's court
    // a hidden court's history stays listed
    Owner::deleteCourt($pdo, 2, 2, now('2026-12-05T12:00:00'));
    assertEq(3, OwnerSchedule::bookings($pdo, 2, 1, [], 1, $now)['total']);
    assertEq(1, OwnerSchedule::bookings($pdo, 2, 1, ['court_id' => 2], 1, $now)['total']);
}

function os_snapshot(PDO $pdo): string {
    $out = [];
    foreach (['bookings', 'blocked_slots', 'payments', 'booking_slots'] as $t) {
        $out[$t] = $pdo->query("SELECT * FROM $t ORDER BY 1, 2")->fetchAll(PDO::FETCH_ASSOC);
    }
    $out['u'] = $pdo->query('SELECT id, no_show_count FROM users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    return json_encode($out);
}

function test_owner2_forbidden_everywhere() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    $b = os_booking($pdo, 1, '2026-12-01', [11]);
    $g = os_booking($pdo, 1, '2026-12-01', [18], 'confirmed', 'ground', 500, 3500);
    $pdo->exec("INSERT INTO blocked_slots (court_id, slot_date, hour) VALUES (1, '2026-12-01', 22)");
    $before = os_snapshot($pdo);
    $calls = [
        'day' => fn() => OwnerSchedule::day($pdo, 5, 1, '2026-12-01', $now),
        'block' => fn() => OwnerSchedule::block($pdo, 5, 1, '2026-12-01', 20, null, $now),
        'unblock' => fn() => OwnerSchedule::unblock($pdo, 5, 1, '2026-12-01', 22),
        'cancel' => fn() => OwnerSchedule::cancel($pdo, 5, $g, $now, os_gw()),
        'mark' => fn() => OwnerSchedule::mark($pdo, 5, $b, 'no_show', $now),
        'cash' => fn() => OwnerSchedule::cash($pdo, 5, $g, true, $now),
        'bookings' => fn() => OwnerSchedule::bookings($pdo, 5, 1, [], 1, $now),
        'nonexistent booking' => fn() => OwnerSchedule::cancel($pdo, 5, 99999, $now, os_gw()),
    ];
    foreach ($calls as $label => $fn) {
        try { $fn(); throw new AssertionFailure("$label allowed"); }
        catch (ApiError $e) { assertEq('forbidden', $e->errorCode, $label); }
    }
    assertEq($before, os_snapshot($pdo));
}

function test_delete_court_ignores_expired_unswept_hold() {
    $pdo = resetDb();
    $b = Bookings::create($pdo, 3, 2, '2026-12-02', [18], 'online', now('2026-12-01T09:00:00'));
    Owner::deleteCourt($pdo, 2, 2, now('2026-12-01T09:30:00')); // hold lapsed at 09:10, nothing swept it yet
    assertEq(0, (int)$pdo->query('SELECT active FROM courts WHERE id=2')->fetchColumn());
    assertEq('expired', os_status($pdo, (int)$b['id']));
}

function test_owner_cancel_failed_refund() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    $id = os_booking($pdo, 1, '2026-12-01', [18]);
    $r = OwnerSchedule::cancel($pdo, 2, $id, $now, os_gw(false));
    assertEq(['refunded_rs' => 0, 'refund' => 'failed', 'owed_rs' => 6300], $r);
    assertEq('cancelled', os_status($pdo, $id));
    assertEq(1, (int)$pdo->query("SELECT COUNT(*) FROM payments WHERE booking_id=$id AND type='refund' AND status='failed' AND amount_rs=6300")->fetchColumn());
    assertEq(0, (int)$pdo->query("SELECT COUNT(*) FROM booking_slots WHERE booking_id=$id")->fetchColumn());
}

function test_double_cancel_bad_state_single_refund() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    $id = os_booking($pdo, 1, '2026-12-01', [18]);
    OwnerSchedule::cancel($pdo, 2, $id, $now, os_gw());
    assertApiCode('bad_state', fn() => OwnerSchedule::cancel($pdo, 2, $id, $now, os_gw()));
    assertEq(1, (int)$pdo->query("SELECT COUNT(*) FROM payments WHERE booking_id=$id AND type='refund'")->fetchColumn());
}

function test_huge_page_does_not_break() {
    $pdo = resetDb();
    $r = OwnerSchedule::bookings($pdo, 2, 1, [], PHP_INT_MAX, now('2026-12-01T12:00:00'));
    assertEq([], $r['bookings']);
}
