<?php
function nt_pending(PDO $pdo, int $court = 1, string $date = '2026-12-01', array $hours = [20], int $player = 3): int {
    $pdo->prepare("INSERT INTO bookings (player_id, court_id, slot_date, hours, payment_mode, total_rs, pay_now_rs, due_at_ground_rs, status, hold_expires_at)
        VALUES (?, ?, ?, ?, 'online', 3600, 3600, 0, 'pending_payment', '2026-12-01 23:00:00')")
        ->execute([$player, $court, $date, implode(',', $hours)]);
    $id = (int)$pdo->lastInsertId();
    foreach ($hours as $h) {
        $pdo->prepare('INSERT INTO booking_slots (booking_id, court_id, slot_date, hour) VALUES (?, ?, ?, ?)')->execute([$id, $court, $date, $h]);
    }
    return $id;
}
function nt_gw(): Payments\Gateway {
    return new class implements Payments\Gateway {
        public function name(): string { return 'mock'; }
        public function start(array $payment, array $booking): string { return ''; }
        public function verify(array $request): array { return ['ref' => '', 'success' => true]; }
        public function refund(array $payment, int $amountRs): bool { return true; }
    };
}
function nt_notes(PDO $pdo, int $user): array {
    return Notify::list($pdo, $user)['items'];
}
function nt_confirmed(PDO $pdo, string $date, array $hours): int {
    // Booked the day before the game, whatever the real date is: late bookings get no reminder.
    $id = nt_pending($pdo, 1, $date, $hours);
    $pdo->exec("UPDATE bookings SET status = 'confirmed', hold_expires_at = NULL, created_at = '2026-11-30 12:00:00' WHERE id = $id");
    return $id;
}
function nt_charge(PDO $pdo, int $id, string $ref): void {
    $pdo->exec("INSERT INTO payments (booking_id, type, amount_rs, gateway, gateway_ref, status) VALUES ($id, 'charge', 3600, 'mock', '$ref', 'success')");
}

function test_confirm_notifies_player_and_owner() {
    $pdo = resetDb();
    $id = nt_pending($pdo);
    assertTrue(Bookings::confirm($pdo, $id, now('2026-12-01T12:00:00')));
    $p = nt_notes($pdo, 3);
    assertEq(1, count($p));
    assertEq('booking_confirmed', $p[0]['kind']);
    assertEq('bookings.html', $p[0]['link']);
    $o = nt_notes($pdo, 2);
    assertEq(1, count($o));
    assertTrue(str_contains((string)$o[0]['link'], 'owner-schedule.html'));
    assertTrue(str_starts_with($o[0]['body'], 'New booking:'));
    assertEq(1, (int)$pdo->query("SELECT COUNT(*) FROM email_outbox WHERE kind = 'booking_confirmed'")->fetchColumn());
}

function test_owner_cancel_mentions_refund() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    $id = nt_confirmed($pdo, '2026-12-01', [20]);
    nt_charge($pdo, $id, 'nt1');
    OwnerSchedule::cancel($pdo, 2, $id, $now, nt_gw());
    $n = nt_notes($pdo, 3);
    assertEq(1, count($n));
    assertEq('cancelled_by_owner', $n[0]['kind']);
    assertTrue(str_contains($n[0]['body'], 'Rs 3,600 refunded'));
    $mail = $pdo->query("SELECT body FROM email_outbox WHERE kind = 'cancelled_by_owner'")->fetchColumn();
    assertTrue(str_contains((string)$mail, 'Rs 3,600 refunded'));
    assertEq(0, count(nt_notes($pdo, 2)));
}

function test_player_cancel_notifies_owner() {
    $pdo = resetDb(); $now = now('2026-12-01T12:00:00');
    $id = nt_confirmed($pdo, '2026-12-01', [20]);
    nt_charge($pdo, $id, 'nt2');
    Bookings::cancelByPlayer($pdo, 3, $id, $now, nt_gw());
    $o = nt_notes($pdo, 2);
    assertEq(1, count($o));
    assertEq('cancelled_by_player', $o[0]['kind']);
    assertTrue(str_contains((string)$o[0]['link'], 'owner-schedule.html'));
    assertEq(1, (int)$pdo->query("SELECT COUNT(*) FROM email_outbox WHERE kind = 'cancelled_by_player'")->fetchColumn());
}

function test_no_show_notifies_player() {
    $pdo = resetDb(); $now = now('2026-12-01T22:00:00');
    $id = nt_confirmed($pdo, '2026-12-01', [20]);
    OwnerSchedule::mark($pdo, 2, $id, 'no_show', $now);
    $n = nt_notes($pdo, 3);
    assertEq(1, count($n));
    assertEq('no_show', $n[0]['kind']);
    assertEq(1, (int)$pdo->query("SELECT COUNT(*) FROM email_outbox WHERE kind = 'no_show'")->fetchColumn());
    OwnerSchedule::mark($pdo, 2, $id, 'completed', $now); // flipping back sends nothing new
    assertEq(1, count(nt_notes($pdo, 3)));
}

function test_arena_decision_notifies_owner() {
    $pdo = resetDb();
    Admin::approve($pdo, 41);
    $o = nt_notes($pdo, 2);
    assertEq('arena_approved', $o[0]['kind']);
    assertEq(1, (int)$pdo->query("SELECT COUNT(*) FROM email_outbox WHERE kind = 'arena_approved'")->fetchColumn());
}

function test_list_and_read_all() {
    $pdo = resetDb();
    for ($i = 1; $i <= 25; $i++) {
        Notify::add($pdo, 3, "n$i", 'info');
    }
    $l = Notify::list($pdo, 3);
    assertEq(20, count($l['items']));
    assertEq(25, $l['unread']);
    assertEq('n25', $l['items'][0]['body']);
    assertEq(false, $l['items'][0]['read']);
    Notify::readAll($pdo, 3);
    $l = Notify::list($pdo, 3);
    assertEq(0, $l['unread']);
    assertEq(true, $l['items'][0]['read']);
}

function test_reminder_window() {
    $pdo = resetDb();
    nt_confirmed($pdo, '2026-12-01', [20]);
    assertEq(0, Tick::reminders($pdo, now('2026-12-01T17:59:00')));
    assertEq(1, Tick::reminders($pdo, now('2026-12-01T18:00:00')));
    assertEq(0, Tick::reminders($pdo, now('2026-12-01T18:05:00')));
    assertEq(1, (int)$pdo->query("SELECT COUNT(*) FROM email_outbox WHERE kind = 'reminder'")->fetchColumn());
    assertEq('Your game at Backyard Football Club & Academy (Sitara Villas) starts at 8 PM today', nt_notes($pdo, 3)[0]['body']);
    $pdo = resetDb();
    nt_confirmed($pdo, '2026-12-01', [20]);
    assertEq(0, Tick::reminders($pdo, now('2026-12-01T20:30:00')));
}

function test_reminder_late_night() {
    $pdo = resetDb();
    nt_confirmed($pdo, '2026-12-01', [25]); // 1 AM on 2 Dec
    assertEq(0, Tick::reminders($pdo, now('2026-12-01T22:59:00')));
    assertEq(1, Tick::reminders($pdo, now('2026-12-01T23:00:00')));
    assertTrue(str_contains(nt_notes($pdo, 3)[0]['body'], 'starts at 1 AM tomorrow'));
}

function test_reminder_after_midnight_same_operating_day() {
    $pdo = resetDb();
    nt_confirmed($pdo, '2026-12-01', [26]); // 2 AM on 2 Dec
    assertEq(1, Tick::reminders($pdo, now('2026-12-02T00:30:00')));
}

function test_reminder_skips_cancelled() {
    $pdo = resetDb();
    $id = nt_confirmed($pdo, '2026-12-01', [20]);
    $pdo->exec("UPDATE bookings SET status = 'cancelled' WHERE id = $id");
    assertEq(0, Tick::reminders($pdo, now('2026-12-01T18:30:00')));
    assertEq(0, count(nt_notes($pdo, 3)));
}

function test_no_reminder_when_booked_under_2h_ahead() {
    $pdo = resetDb();
    nt_confirmed($pdo, '2026-12-01', [20]);
    $pdo->exec("UPDATE bookings SET created_at = '2026-12-01 18:30:00' WHERE status = 'confirmed' AND slot_date = '2026-12-01'");
    assertEq(0, Tick::reminders($pdo, now('2026-12-01T19:00:00')));
}
function test_confirmed_email_body_has_sport_court_label() {
    $pdo = resetDb();
    $id = nt_pending($pdo);
    assertTrue(Bookings::confirm($pdo, $id, now('2026-12-01T12:00:00')));
    $body = (string)$pdo->query("SELECT body FROM email_outbox WHERE kind = 'booking_confirmed' LIMIT 1")->fetchColumn();
    assertTrue(str_contains($body, "Sport: Futsal"), $body);
}

function test_confirmed_email_online_payment() {
    $pdo = resetDb();
    $pdo->exec("UPDATE arenas SET address = NULL, lat = 31.5, lng = 73.25 WHERE id = (SELECT arena_id FROM courts WHERE id = 1)");
    $id = nt_pending($pdo, 1, '2026-12-01', [21, 22]);
    $pdo->exec("UPDATE bookings SET total_rs = 9000, pay_now_rs = 8100 WHERE id = $id");
    Bookings::confirm($pdo, $id, now('2026-12-01T12:00:00'));
    $m = $pdo->query("SELECT subject, body FROM email_outbox WHERE kind = 'booking_confirmed'")->fetch();
    $name = $pdo->query('SELECT name FROM users WHERE id = 3')->fetchColumn();
    foreach (["👋 Assalam-o-Alaikum $name\n", "🆔 Ref: KS261201-$id\n", "📅 Date: Tuesday, 1 Dec 2026\n", "⏰ Time: 09:00 PM - 11:00 PM\n",
        "💰 Court Charges: Rs. 9,000\n", "🏷️ Discount: Rs. 900\n", "💰 Total: Rs. 8,100\n", "📥 Total Received: Rs. 8,100\n",
        "📤 Remaining: Rs. 0\n", "💳 Payment Status: Paid\n", ", Faisalabad\n", "🗺️ Map: https://www.google.com/maps?q=31.5%2C73.25\n", "⚡ Powered By KickSlot!"] as $line) {
        assertTrue(str_contains($m['body'], $line), "missing '$line' in\n" . $m['body']);
    }
    assertTrue(str_ends_with($m['subject'], ', Tue 1 Dec'), $m['subject']);
    assertEq("KS261201-$id", Bookings::forPlayer($pdo, 3, now('2026-12-01T12:00:00'))[0]['ref']);
}

function test_confirmed_email_deposit_at_ground() {
    $pdo = resetDb();
    $pdo->exec("UPDATE arenas SET lat = NULL, lng = NULL, map_url = NULL WHERE id = (SELECT arena_id FROM courts WHERE id = 1)");
    $id = nt_pending($pdo);
    $pdo->exec("UPDATE bookings SET payment_mode = 'ground', total_rs = 4500, pay_now_rs = 500, due_at_ground_rs = 4000 WHERE id = $id");
    Bookings::confirm($pdo, $id, now('2026-12-01T12:00:00'));
    $body = (string)$pdo->query("SELECT body FROM email_outbox WHERE kind = 'booking_confirmed'")->fetchColumn();
    foreach (["Discount: Rs. 0\n", "💰 Total: Rs. 4,500\n", "Total Received: Rs. 500\n", "Remaining: Rs. 4,000\n", "Payment Status: Partly Paid\n"] as $line) {
        assertTrue(str_contains($body, $line), $body);
    }
    assertTrue(!str_contains($body, 'Map:'), $body);
}

function test_booking_message_time_ranges() {
    assertEq('08:00 PM - 09:00 PM', BookingMessage::timeRange([20]));
    assertEq('06:00 PM - 07:00 PM, 09:00 PM - 11:00 PM', BookingMessage::timeRange([22, 18, 21]));
    assertEq('11:00 PM - 01:00 AM', BookingMessage::timeRange([23, 24]));
    assertEq('01:00 AM - 02:00 AM (after midnight)', BookingMessage::timeRange([25]));
    assertEq('12:00 PM - 01:00 PM', BookingMessage::timeRange([12]));
}
