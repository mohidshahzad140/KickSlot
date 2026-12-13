<?php
/** Direct-SQL fixture booking. $charged/$refunded: success payment rows (refund status via $refundStatus). */
function ost_booking(PDO $pdo, int $court, string $date, array $hours, string $status, string $mode, int $payNow, int $due,
        int $charged, int $refunded = 0, string $refundStatus = 'success', int $cash = 0, int $player = 3): int {
    $pdo->prepare('INSERT INTO bookings (player_id, court_id, slot_date, hours, payment_mode, total_rs, pay_now_rs, due_at_ground_rs, status, cash_received)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$player, $court, $date, implode(',', $hours), $mode, $payNow + $due, $payNow, $due, $status, $cash]);
    $id = (int)$pdo->lastInsertId();
    if (!in_array($status, ['cancelled', 'expired'], true)) {
        foreach ($hours as $h) {
            $pdo->prepare('INSERT INTO booking_slots (booking_id, court_id, slot_date, hour) VALUES (?, ?, ?, ?)')->execute([$id, $court, $date, $h]);
        }
    }
    $pay = $pdo->prepare('INSERT INTO payments (booking_id, type, amount_rs, gateway, gateway_ref, status) VALUES (?, ?, ?, \'mock\', ?, ?)');
    if ($charged > 0) {
        $pay->execute([$id, 'charge', $charged, "c$id", 'success']);
    }
    if ($refunded > 0) {
        $pay->execute([$id, 'refund', $refunded, "r$id", $refundStatus]);
    }
    return $id;
}

function ost_fixture(PDO $pdo, string $refundStatus = 'success'): void {
    ost_booking($pdo, 1, '2026-12-03', [18, 19], 'confirmed', 'online', 7200, 0, 7200);                       // A
    ost_booking($pdo, 1, '2026-12-02', [20], 'completed', 'ground', 500, 4000, 500, 0, 'success', 1);         // B
    ost_booking($pdo, 1, '2026-12-01', [21], 'cancelled', 'online', 4050, 0, 4050, 4050, $refundStatus);      // C
    ost_booking($pdo, 1, '2026-11-20', [18], 'confirmed', 'online', 6300, 0, 6300);                           // D
}

function test_dashboard_numbers_on_fixture() {
    $pdo = resetDb(); $now = now('2026-12-03T12:00:00');
    ost_fixture($pdo);
    $t = OwnerStats::dashboard($pdo, 2, 1, 'today', $now);
    assertEq(['2026-12-03', '2026-12-03'], [$t['from'], $t['to']]);
    assertEq([1, 2, 7200, 5], [$t['bookings'], $t['hours'], $t['revenue_rs'], $t['occupancy_pct']]);
    $w = OwnerStats::dashboard($pdo, 2, 1, '7d', $now);
    assertEq('2026-11-27', $w['from']);
    assertEq([2, 3, 11700, 1], [$w['bookings'], $w['hours'], $w['revenue_rs'], $w['occupancy_pct']]);
    $m = OwnerStats::dashboard($pdo, 2, 1, '30d', $now);
    assertEq('2026-11-04', $m['from']);
    assertEq(3, $m['bookings']); // A, B and D (C is cancelled) are inside 30 days
    assertEq(11700 + 6300, $m['revenue_rs']);
    assertEq('approved', $m['status']);
    assertEq(null, $m['reject_reason']);
    // busiest: one entry per open hour, 10..28
    assertEq(range(10, 28), array_column($w['busiest'], 'hour'));
    $by = array_column($w['busiest'], 'booked', 'hour');
    assertEq([1, 1, 1], [$by[18], $by[19], $by[20]]);
    assertEq(0, $by[21]); // cancelled C is not counted
    assertEq('6 PM', $w['busiest'][8]['label']);
}

function test_failed_refund_still_counts() {
    $pdo = resetDb(); $now = now('2026-12-03T12:00:00');
    ost_fixture($pdo, 'failed');
    $w = OwnerStats::dashboard($pdo, 2, 1, '7d', $now);
    assertEq(11700 + 4050, $w['revenue_rs']); // money still held
    assertEq(2, $w['bookings']);
}

function test_no_show_counts_and_cash_needs_flag() {
    $pdo = resetDb(); $now = now('2026-12-03T12:00:00');
    ost_booking($pdo, 1, '2026-12-03', [10], 'no_show', 'online', 3000, 0, 3000);
    ost_booking($pdo, 1, '2026-12-03', [11], 'confirmed', 'ground', 500, 3000, 500, 0, 'success', 0); // cash not received
    $t = OwnerStats::dashboard($pdo, 2, 1, 'today', $now);
    assertEq([2, 2, 3500], [$t['bookings'], $t['hours'], $t['revenue_rs']]);
}

function test_today_after_midnight_is_previous_day() {
    $pdo = resetDb();
    $t = OwnerStats::dashboard($pdo, 2, 1, 'today', now('2026-12-04T01:00:00'));
    assertEq(['2026-12-03', '2026-12-03'], [$t['from'], $t['to']]);
    // a 1 AM booking dated the previous operating day belongs to "today"
    ost_booking($pdo, 1, '2026-12-03', [25], 'confirmed', 'online', 500, 0, 500);
    $t = OwnerStats::dashboard($pdo, 2, 1, 'today', now('2026-12-04T01:00:00'));
    assertEq([1, 1, 500], [$t['bookings'], $t['hours'], $t['revenue_rs']]);
}

function test_occupancy_uses_active_courts() {
    $pdo = resetDb(); $now = now('2026-12-03T12:00:00');
    ost_booking($pdo, 1, '2026-12-03', [18, 19, 20, 21], 'confirmed', 'online', 100, 0, 100);
    assertEq(11, OwnerStats::dashboard($pdo, 2, 1, 'today', $now)['occupancy_pct']); // 4/38
    Owner::deleteCourt($pdo, 2, 2, $now);
    assertEq(21, OwnerStats::dashboard($pdo, 2, 1, 'today', $now)['occupancy_pct']); // 4/19
}

function test_upcoming_next_five_in_order() {
    $pdo = resetDb(); $now = now('2026-12-03T12:00:00');
    ost_booking($pdo, 1, '2026-12-03', [10], 'confirmed', 'online', 100, 0, 100);            // started, not upcoming
    ost_booking($pdo, 1, '2026-12-03', [25], 'confirmed', 'online', 100, 0, 100, 0, 'success', 0, 4);
    ost_booking($pdo, 2, '2026-12-03', [14], 'pending_payment', 'online', 100, 0, 0);
    ost_booking($pdo, 1, '2026-12-03', [13], 'confirmed', 'online', 100, 0, 100);
    ost_booking($pdo, 1, '2026-12-04', [10], 'confirmed', 'online', 100, 0, 100);
    ost_booking($pdo, 1, '2026-12-04', [11], 'confirmed', 'online', 100, 0, 100);
    ost_booking($pdo, 1, '2026-12-05', [11], 'confirmed', 'online', 100, 0, 100);
    ost_booking($pdo, 2, '2026-12-03', [18], 'cancelled', 'online', 100, 0, 100, 100);
    $u = OwnerStats::dashboard($pdo, 2, 1, 'today', $now)['upcoming'];
    assertEq(5, count($u));
    assertEq(['1 PM', '2 PM', '1 AM', '10 AM', '11 AM'], array_column($u, 'label'));
    assertEq('pending_payment', $u[1]['status']);
    assertEq("Futsal, Turf 2", $u[1]['court_name']);
    assertEq('Player Two', $u[2]['player_name']);
    assertEq('2026-12-03', $u[2]['slot_date']);
}

function test_dashboard_forbidden_for_other_owner() {
    $pdo = resetDb();
    assertApiCode('forbidden', fn() => OwnerStats::dashboard($pdo, 5, 1, 'today', now('2026-12-03T12:00:00')));
}

function test_bad_period() {
    $pdo = resetDb();
    assertApiCode('bad_request', fn() => OwnerStats::dashboard($pdo, 2, 1, 'year', now('2026-12-03T12:00:00')));
}
