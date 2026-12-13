<?php
use Payments\MockGateway;

function pay_gw(): MockGateway {
    return new MockGateway('test-secret', 'http://localhost/kickslot');
}
/** Builds the request a gateway callback would carry. */
function pay_req(MockGateway $g, string $ref, string $result): array {
    return ['ref' => $ref, 'result' => $result, 'sig' => $g->sign($ref, $result)];
}
function pay_ref(string $url): string {
    parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
    return $q['ref'];
}
function pay_status(PDO $pdo, int $id): string {
    return (string)$pdo->query("SELECT status FROM bookings WHERE id = $id")->fetchColumn();
}

function test_successful_payment_confirms_booking() {
    $pdo = resetDb(); $g = pay_gw();
    $b = Bookings::create($pdo, 3, 1, '2026-12-01', [18, 19], 'online', now('2026-12-01T12:00:00'));
    $url = Payments::begin($pdo, $g, 3, (int)$b['id'], now('2026-12-01T12:01:00'));
    assertEq('http://localhost/kickslot/public/pay-mock.html?ref=', substr($url, 0, 51));
    $ref = pay_ref($url);
    $r = Payments::complete($pdo, $g, pay_req($g, $ref, 'success'), now('2026-12-01T12:02:00'));
    assertEq(['booking_id' => (int)$b['id'], 'status' => 'confirmed'], $r);
    assertEq('confirmed', pay_status($pdo, (int)$b['id']));
    $p = $pdo->query("SELECT * FROM payments WHERE booking_id = {$b['id']}")->fetchAll(PDO::FETCH_ASSOC);
    assertEq(1, count($p));
    assertEq('success', $p[0]['status']); assertEq('charge', $p[0]['type']);
    assertEq((int)$b['pay_now_rs'], (int)$p[0]['amount_rs']); assertEq('mock', $p[0]['gateway']);
    $mail = $pdo->query('SELECT * FROM email_outbox')->fetchAll(PDO::FETCH_ASSOC);
    assertEq(1, count($mail));
    assertTrue(str_starts_with((string)$mail[0]['subject'], 'Booking confirmed: '));
    assertTrue(str_contains($mail[0]['body'], '06:00 PM - 08:00 PM') && str_contains($mail[0]['body'], '1 Dec 2026'), 'body has hours+date');
}

function test_failed_payment_frees_slots() {
    $pdo = resetDb(); $g = pay_gw();
    $b = Bookings::create($pdo, 3, 1, '2026-12-01', [18], 'online', now('2026-12-01T12:00:00'));
    $ref = pay_ref(Payments::begin($pdo, $g, 3, (int)$b['id'], now('2026-12-01T12:01:00')));
    $r = Payments::complete($pdo, $g, pay_req($g, $ref, 'fail'), now('2026-12-01T12:02:00'));
    assertEq('payment_failed', $r['status']);
    $r2 = Payments::complete($pdo, $g, pay_req($g, $ref, 'fail'), now('2026-12-01T12:02:30'));
    assertEq('payment_failed', $r2['status']);
    assertEq('expired', pay_status($pdo, (int)$b['id']));
    assertEq(0, (int)$pdo->query("SELECT COUNT(*) FROM booking_slots WHERE booking_id = {$b['id']}")->fetchColumn());
    assertEq('failed', $pdo->query("SELECT status FROM payments WHERE gateway_ref = '$ref'")->fetchColumn());
    assertEq(0, (int)$pdo->query('SELECT COUNT(*) FROM email_outbox')->fetchColumn());
}

function test_callback_after_hold_expiry_does_not_confirm() {
    $pdo = resetDb(); $g = pay_gw();
    $b = Bookings::create($pdo, 3, 1, '2026-12-01', [18], 'online', now('2026-12-01T12:00:00'));
    $ref = pay_ref(Payments::begin($pdo, $g, 3, (int)$b['id'], now('2026-12-01T12:00:00')));
    $r = Payments::complete($pdo, $g, pay_req($g, $ref, 'success'), now('2026-12-01T12:11:00'));
    assertEq('expired_refunded', $r['status']);
    assertEq('expired', pay_status($pdo, (int)$b['id']));
    $rf = $pdo->query("SELECT * FROM payments WHERE booking_id = {$b['id']} AND type = 'refund'")->fetchAll(PDO::FETCH_ASSOC);
    assertEq(1, count($rf));
    assertEq((int)$b['pay_now_rs'], (int)$rf[0]['amount_rs']); assertEq('success', $rf[0]['status']);
    assertEq('success', $pdo->query("SELECT status FROM payments WHERE gateway_ref = '$ref'")->fetchColumn());
    assertEq(0, (int)$pdo->query('SELECT COUNT(*) FROM booking_slots')->fetchColumn());
    assertEq(0, (int)$pdo->query('SELECT COUNT(*) FROM email_outbox')->fetchColumn());
    // repeat is idempotent: no second refund
    $r = Payments::complete($pdo, $g, pay_req($g, $ref, 'success'), now('2026-12-01T12:12:00'));
    assertEq('expired_refunded', $r['status']);
    assertEq(1, (int)$pdo->query("SELECT COUNT(*) FROM payments WHERE type = 'refund'")->fetchColumn());
}

function test_complete_is_idempotent_and_checks_signature() {
    $pdo = resetDb(); $g = pay_gw();
    $b = Bookings::create($pdo, 3, 1, '2026-12-01', [18], 'online', now('2026-12-01T12:00:00'));
    $ref = pay_ref(Payments::begin($pdo, $g, 3, (int)$b['id'], now('2026-12-01T12:01:00')));
    $bad = ['ref' => $ref, 'result' => 'success', 'sig' => str_repeat('0', 64)];
    assertApiCode('bad_signature', fn() => Payments::complete($pdo, $g, $bad, now('2026-12-01T12:02:00')));
    // sig for "fail" cannot be reused for "success"
    $swap = ['ref' => $ref, 'result' => 'success', 'sig' => $g->sign($ref, 'fail')];
    assertApiCode('bad_signature', fn() => Payments::complete($pdo, $g, $swap, now('2026-12-01T12:02:00')));
    assertApiCode('bad_request', fn() => Payments::complete($pdo, $g, ['ref' => $ref, 'result' => 'maybe', 'sig' => $g->sign($ref, 'maybe')], now('2026-12-01T12:02:00')));
    assertEq('pending_payment', pay_status($pdo, (int)$b['id']));
    $req = pay_req($g, $ref, 'success');
    Payments::complete($pdo, $g, $req, now('2026-12-01T12:02:00'));
    $r = Payments::complete($pdo, $g, $req, now('2026-12-01T12:03:00'));
    assertEq('confirmed', $r['status']);
    assertEq(1, (int)$pdo->query("SELECT COUNT(*) FROM payments WHERE status = 'success'")->fetchColumn());
    assertEq(1, (int)$pdo->query('SELECT COUNT(*) FROM email_outbox')->fetchColumn());
    assertApiCode('not_found', fn() => Payments::complete($pdo, $g, pay_req($g, 'nope', 'success'), now('2026-12-01T12:02:00')));
}

function test_begin_guards() {
    $pdo = resetDb(); $g = pay_gw();
    $b = Bookings::create($pdo, 3, 1, '2026-12-01', [18], 'online', now('2026-12-01T12:00:00'));
    assertApiCode('not_found', fn() => Payments::begin($pdo, $g, 4, (int)$b['id'], now('2026-12-01T12:01:00')));
    assertApiCode('hold_expired', fn() => Payments::begin($pdo, $g, 3, (int)$b['id'], now('2026-12-01T12:10:00')));
    assertEq(0, (int)$pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn());
}

function test_player_cancel_records_refund() {
    $pdo = resetDb(); $g = pay_gw();
    $b = Bookings::create($pdo, 3, 1, '2026-12-01', [20], 'online', now('2026-12-01T12:00:00'));
    $ref = pay_ref(Payments::begin($pdo, $g, 3, (int)$b['id'], now('2026-12-01T12:01:00')));
    Payments::complete($pdo, $g, pay_req($g, $ref, 'success'), now('2026-12-01T12:02:00'));
    $r = Bookings::cancelByPlayer($pdo, 3, (int)$b['id'], now('2026-12-01T13:00:00'), $g);
    assertEq((int)$b['pay_now_rs'], $r['refund_rs']);
    $rf = $pdo->query("SELECT * FROM payments WHERE booking_id = {$b['id']} AND type = 'refund'")->fetchAll(PDO::FETCH_ASSOC);
    assertEq(1, count($rf));
    assertEq((int)$b['pay_now_rs'], (int)$rf[0]['amount_rs']); assertEq('success', $rf[0]['status']);
}

function test_late_cancel_records_no_refund() {
    $pdo = resetDb(); $g = pay_gw();
    $b = Bookings::create($pdo, 3, 1, '2026-12-01', [20], 'online', now('2026-12-01T12:00:00'));
    $ref = pay_ref(Payments::begin($pdo, $g, 3, (int)$b['id'], now('2026-12-01T12:01:00')));
    Payments::complete($pdo, $g, pay_req($g, $ref, 'success'), now('2026-12-01T12:02:00'));
    $r = Bookings::cancelByPlayer($pdo, 3, (int)$b['id'], now('2026-12-01T19:00:00'), $g);
    assertEq(0, $r['refund_rs']);
    assertEq(0, (int)$pdo->query("SELECT COUNT(*) FROM payments WHERE type = 'refund'")->fetchColumn());
}

/** Gateway whose refunds are always rejected. */
class RefundRejectingGateway extends MockGateway {
    public function refund(array $payment, int $amountRs): bool {
        return false;
    }
}
function pay_second_charge(PDO $pdo, int $bookingId, string $ref): void {
    $pdo->exec("INSERT INTO payments (booking_id, type, amount_rs, gateway, gateway_ref, status)
        SELECT id, 'charge', pay_now_rs, 'mock', '$ref', 'initiated' FROM bookings WHERE id = $bookingId");
}

function test_double_begin_returns_same_ref() {
    $pdo = resetDb(); $g = pay_gw();
    $b = Bookings::create($pdo, 3, 1, '2026-12-01', [18], 'online', now('2026-12-01T12:00:00'));
    $u1 = Payments::begin($pdo, $g, 3, (int)$b['id'], now('2026-12-01T12:01:00'));
    $u2 = Payments::begin($pdo, $g, 3, (int)$b['id'], now('2026-12-01T12:02:00'));
    assertEq($u1, $u2);
    assertEq(1, (int)$pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn());
}

function test_begin_after_expiry_commits_the_expiry() {
    $pdo = resetDb(); $g = pay_gw();
    $b = Bookings::create($pdo, 3, 1, '2026-12-01', [18], 'online', now('2026-12-01T12:00:00'));
    assertApiCode('hold_expired', fn() => Payments::begin($pdo, $g, 3, (int)$b['id'], now('2026-12-01T12:10:00')));
    assertEq('expired', pay_status($pdo, (int)$b['id']));
    assertEq(0, (int)$pdo->query('SELECT COUNT(*) FROM booking_slots')->fetchColumn());
}

function test_success_then_fail_on_second_charge_keeps_confirmed_booking_and_slots() {
    $pdo = resetDb(); $g = pay_gw();
    $b = Bookings::create($pdo, 3, 1, '2026-12-01', [18, 19], 'online', now('2026-12-01T12:00:00'));
    $a = pay_ref(Payments::begin($pdo, $g, 3, (int)$b['id'], now('2026-12-01T12:01:00')));
    pay_second_charge($pdo, (int)$b['id'], 'second');
    assertEq('confirmed', Payments::complete($pdo, $g, pay_req($g, $a, 'success'), now('2026-12-01T12:02:00'))['status']);
    $r = Payments::complete($pdo, $g, pay_req($g, 'second', 'fail'), now('2026-12-01T12:03:00'));
    assertEq('confirmed', $r['status']);
    assertEq('confirmed', pay_status($pdo, (int)$b['id']));
    assertEq(2, (int)$pdo->query("SELECT COUNT(*) FROM booking_slots WHERE booking_id = {$b['id']}")->fetchColumn());
    assertEq('failed', $pdo->query("SELECT status FROM payments WHERE gateway_ref = 'second'")->fetchColumn());
}

function test_fail_then_success_does_not_confirm() {
    $pdo = resetDb(); $g = pay_gw();
    $b = Bookings::create($pdo, 3, 1, '2026-12-01', [18], 'online', now('2026-12-01T12:00:00'));
    $ref = pay_ref(Payments::begin($pdo, $g, 3, (int)$b['id'], now('2026-12-01T12:01:00')));
    Payments::complete($pdo, $g, pay_req($g, $ref, 'fail'), now('2026-12-01T12:02:00'));
    $r = Payments::complete($pdo, $g, pay_req($g, $ref, 'success'), now('2026-12-01T12:03:00'));
    assertEq('payment_failed', $r['status']);
    assertEq('expired', pay_status($pdo, (int)$b['id']));
    assertEq('failed', $pdo->query("SELECT status FROM payments WHERE gateway_ref = '$ref'")->fetchColumn());
    assertEq(0, (int)$pdo->query("SELECT COUNT(*) FROM payments WHERE type = 'refund'")->fetchColumn());
}

function test_duplicate_success_refunds_the_duplicate_and_stays_confirmed() {
    $pdo = resetDb(); $g = pay_gw();
    $b = Bookings::create($pdo, 3, 1, '2026-12-01', [18], 'online', now('2026-12-01T12:00:00'));
    $a = pay_ref(Payments::begin($pdo, $g, 3, (int)$b['id'], now('2026-12-01T12:01:00')));
    pay_second_charge($pdo, (int)$b['id'], 'second');
    Payments::complete($pdo, $g, pay_req($g, $a, 'success'), now('2026-12-01T12:02:00'));
    $r = Payments::complete($pdo, $g, pay_req($g, 'second', 'success'), now('2026-12-01T12:03:00'));
    assertEq('confirmed', $r['status']);
    $rf = $pdo->query("SELECT * FROM payments WHERE type = 'refund'")->fetchAll(PDO::FETCH_ASSOC);
    assertEq(1, count($rf));
    assertEq((int)$b['pay_now_rs'], (int)$rf[0]['amount_rs']); assertEq('success', $rf[0]['status']);
    assertEq(1, (int)$pdo->query('SELECT COUNT(*) FROM email_outbox')->fetchColumn());
    // replay of the duplicate's callback adds nothing
    assertEq('confirmed', Payments::complete($pdo, $g, pay_req($g, 'second', 'success'), now('2026-12-01T12:04:00'))['status']);
    assertEq(1, (int)$pdo->query("SELECT COUNT(*) FROM payments WHERE type = 'refund'")->fetchColumn());
}

function test_rejected_refund_is_recorded_as_failed() {
    $pdo = resetDb(); $g = new RefundRejectingGateway('test-secret', 'http://localhost/kickslot');
    // paid after hold expiry, refund rejected -> refund_pending, failed refund row, replay stays refund_pending
    $b = Bookings::create($pdo, 3, 1, '2026-12-01', [18], 'online', now('2026-12-01T12:00:00'));
    $ref = pay_ref(Payments::begin($pdo, $g, 3, (int)$b['id'], now('2026-12-01T12:00:00')));
    $r = Payments::complete($pdo, $g, pay_req($g, $ref, 'success'), now('2026-12-01T12:11:00'));
    assertEq('refund_pending', $r['status']);
    $rf = $pdo->query("SELECT * FROM payments WHERE type = 'refund'")->fetchAll(PDO::FETCH_ASSOC);
    assertEq(1, count($rf)); assertEq('failed', $rf[0]['status']); assertEq((int)$b['pay_now_rs'], (int)$rf[0]['amount_rs']);
    assertEq('refund_pending', Payments::complete($pdo, $g, pay_req($g, $ref, 'success'), now('2026-12-01T12:12:00'))['status']);
    // player cancel: still cancels, reports the failed refund
    $c = Bookings::create($pdo, 4, 1, '2026-12-01', [20], 'online', now('2026-12-01T12:12:00'));
    $ref = pay_ref(Payments::begin($pdo, $g, 4, (int)$c['id'], now('2026-12-01T12:12:00')));
    Payments::complete($pdo, $g, pay_req($g, $ref, 'success'), now('2026-12-01T12:13:00'));
    $r = Bookings::cancelByPlayer($pdo, 4, (int)$c['id'], now('2026-12-01T13:00:00'), $g);
    assertEq(['refund_rs' => (int)$c['pay_now_rs'], 'refund_status' => 'failed'], $r);
    assertEq('cancelled', pay_status($pdo, (int)$c['id']));
    assertEq('failed', $pdo->query("SELECT status FROM payments WHERE booking_id = {$c['id']} AND type = 'refund'")->fetchColumn());
}

function test_refund_without_charge_is_a_programming_error() {
    $pdo = resetDb(); $g = pay_gw();
    $b = Bookings::create($pdo, 3, 1, '2026-12-01', [18], 'online', now('2026-12-01T12:00:00'));
    assertThrows(LogicException::class, fn() => Payments::refund($pdo, $g, (int)$b['id'], 100));
    assertEq('none', Payments::refund($pdo, $g, (int)$b['id'], 0));
}

function test_mock_gateway_refuses_missing_or_placeholder_secret() {
    $example = (require __DIR__ . '/../config/config.example.php')['mock_secret'];
    assertThrows(RuntimeException::class, fn() => Payments::mockGateway(['app_url' => 'http://x']));
    assertThrows(RuntimeException::class, fn() => Payments::mockGateway(['mock_secret' => '', 'app_url' => 'http://x']));
    assertThrows(RuntimeException::class, fn() => Payments::mockGateway(['mock_secret' => $example, 'app_url' => 'http://x']));
    assertEq('mock', Payments::mockGateway(['mock_secret' => 'real-random', 'app_url' => 'http://x'])->name());
    assertEq('mock', Payments::defaultGateway()->name());
}

function test_mock_gateway_works_without_example_config() {
    // The live build ships only config.php; a missing config.example.php must not crash payments.
    $missing = __DIR__ . '/no-such-config.example.php';
    assertEq('mock', Payments::mockGateway(['mock_secret' => 'real-random', 'app_url' => 'http://x'], $missing)->name());
    assertThrows(RuntimeException::class, fn() => Payments::mockGateway(['mock_secret' => '', 'app_url' => 'http://x'], $missing));
    // The example path is honoured when given: its placeholder is still refused.
    $tmp = sys_get_temp_dir() . '/ks-example-' . bin2hex(random_bytes(4)) . '.php';
    file_put_contents($tmp, "<?php return ['mock_secret' => 'placeholder-xyz'];");
    try {
        assertThrows(RuntimeException::class, fn() => Payments::mockGateway(['mock_secret' => 'placeholder-xyz', 'app_url' => 'http://x'], $tmp));
    } finally { unlink($tmp); }
}

function test_replay_after_cancel_reports_real_status() {
    $pdo = resetDb(); $g = pay_gw();
    $b = Bookings::create($pdo, 3, 1, '2026-12-01', [20], 'online', now('2026-12-01T12:00:00'));
    $ref = pay_ref(Payments::begin($pdo, $g, 3, (int)$b['id'], now('2026-12-01T12:01:00')));
    $req = pay_req($g, $ref, 'success');
    assertEq('confirmed', Payments::complete($pdo, $g, $req, now('2026-12-01T12:02:00'))['status']);
    $c = Bookings::cancelByPlayer($pdo, 3, (int)$b['id'], now('2026-12-01T19:00:00'), $g);
    assertEq(0, $c['refund_rs']);
    $before = (int)$pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn();
    $r = Payments::complete($pdo, $g, $req, now('2026-12-01T19:05:00'));
    assertEq(['booking_id' => (int)$b['id'], 'status' => 'cancelled'], $r);
    assertEq($before, (int)$pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn());
    assertEq(0, (int)$pdo->query("SELECT COUNT(*) FROM payments WHERE type = 'refund'")->fetchColumn());
}
