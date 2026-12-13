<?php
/** Runs $fn with WhatsApp turned on (fake keys, nothing is sent), then turns it off again. */
function wa_with(callable $fn, array $cfg = ['token' => 't', 'phone_id' => '123', 'account_id' => '9']): void {
    $old = WhatsApp::$cfg;
    WhatsApp::$cfg = $cfg;
    try { $fn(); } finally { WhatsApp::$cfg = $old; }
}
function wa_booking(PDO $pdo, string $email = 'ali@gmail.com', int $ok = 1): int {
    $pdo->prepare('UPDATE users SET email = ?, phone = ?, whatsapp_ok = ? WHERE id = 3')->execute([$email, '03001234567', $ok]);
    $b = Bookings::create($pdo, 3, 1, '2026-12-01', [20, 21], 'online', now('2026-12-01T12:00:00'));
    assertTrue(Bookings::confirm($pdo, (int)$b['id'], now('2026-12-01T12:01:00')));
    return (int)$b['id'];
}
function wa_count(PDO $pdo): int { return (int)$pdo->query('SELECT COUNT(*) FROM whatsapp_outbox')->fetchColumn(); }

function test_wa_queued_only_when_on_and_agreed() {
    wa_with(function () { $pdo = resetDb(); wa_booking($pdo); assertEq(1, wa_count($pdo)); });
    wa_with(function () { $pdo = resetDb(); wa_booking($pdo, 'ali@gmail.com', 0); assertEq(0, wa_count($pdo)); }); // said no
    wa_with(function () { $pdo = resetDb(); wa_booking($pdo, 'ali@kickslot.test'); assertEq(0, wa_count($pdo)); }); // demo account
    wa_with(function () { $pdo = resetDb(); wa_booking($pdo); assertEq(0, wa_count($pdo)); assertEq(null, WhatsApp::prefs($pdo, 3)); }, []); // no keys
}
function test_wa_values_match_the_email_and_template() {
    wa_with(function () {
        $pdo = resetDb();
        $id = wa_booking($pdo);
        $r = $pdo->query('SELECT * FROM whatsapp_outbox')->fetch();
        assertEq('+923001234567', $r['to_phone']);
        $p = json_decode($r['params'], true);
        assertEq("KS261201-$id", $p['ref']);
        assertEq('08:00 PM - 10:00 PM', $p['time']);
        preg_match_all('/{{(\w+)}}/', BookingMessage::TEMPLATE, $m);
        assertEq($m[1], array_keys($p));
        $text = BookingMessage::TEMPLATE;
        foreach ($p as $k => $v) { assertTrue($v !== '' && !preg_match('/[\r\n\t]/', $v), $k); $text = str_replace('{{' . $k . '}}', $v, $text); }
        assertEq(trim(str_replace("\r", '', $text)), trim((string)$pdo->query("SELECT body FROM email_outbox WHERE kind = 'booking_confirmed'")->fetchColumn()));
    });
}
function test_wa_template_follows_meta_rules() {
    $t = trim(BookingMessage::TEMPLATE);
    assertTrue(mb_strlen($t) <= 1024 && !str_starts_with($t, '{{') && !str_ends_with($t, '}}'));
    $p = WhatsApp::templatePayload(['ref' => 'KS1', 'map' => '']);
    assertEq('UTILITY', $p['category']);
    assertEq([['param_name' => 'ref', 'example' => 'KS1'], ['param_name' => 'map', 'example' => 'Not added yet']], $p['components'][0]['example']['body_text_named_params']);
    $m = WhatsApp::payload('+923001234567', ['ref' => 'KS1']);
    assertEq(['type' => 'text', 'parameter_name' => 'ref', 'text' => 'KS1'], $m['template']['components'][0]['parameters'][0]);
}
function test_wa_number() {
    assertEq('+923001234567', WhatsApp::number('03001234567'));
    foreach ([null, '', '3001234567', '0411234567', "03001234567\n"] as $bad) { assertEq(null, WhatsApp::number($bad)); }
}
function test_wa_outbox_sends_once_and_retries() {
    wa_with(function () {
        $pdo = resetDb(); wa_booking($pdo);
        $pdo->exec("UPDATE whatsapp_outbox SET created_at = '2026-12-01 10:00:00'");
        $boom = function () { throw new RuntimeException('boom'); };
        assertEq(1, WhatsApp::sendOutbox($pdo, now('2026-12-01T10:00:05'), 5, $boom)['failed']);
        assertEq(0, WhatsApp::sendOutbox($pdo, now('2026-12-01T10:00:10'), 5, $boom)['failed']); // waits
        assertEq('boom', $pdo->query('SELECT last_error FROM whatsapp_outbox')->fetchColumn());
        $got = [];
        $ok = function ($to, $p) use (&$got) { $got[] = $to; return 'wamid.1'; };
        assertEq(1, WhatsApp::sendOutbox($pdo, now('2026-12-01T10:03:00'), 5, $ok)['sent']);
        assertEq(0, WhatsApp::sendOutbox($pdo, now('2026-12-01T10:30:00'), 5, $ok)['sent']);
        assertEq(['+923001234567'], $got);
        assertEq('wamid.1', $pdo->query('SELECT wa_id FROM whatsapp_outbox')->fetchColumn());
    });
}
function test_wa_problem_never_stops_a_booking() {
    wa_with(function () {
        $pdo = resetDb();
        $pdo->exec('DROP TABLE whatsapp_outbox'); // like a live site where the new table was not added yet
        $log = ini_set('error_log', sys_get_temp_dir() . '/ks-wa-test.log');
        $id = wa_booking($pdo);
        ini_set('error_log', (string)$log);
        assertEq('confirmed', $pdo->query("SELECT status FROM bookings WHERE id = $id")->fetchColumn());
        assertEq(1, (int)$pdo->query("SELECT COUNT(*) FROM email_outbox WHERE kind = 'booking_confirmed'")->fetchColumn());
    });
}
function test_wa_prefs_remember_the_choice() {
    wa_with(function () {
        $pdo = resetDb();
        $pdo->exec("UPDATE users SET phone = '03001234567' WHERE id = 3");
        assertEq(['phone' => '03001234567', 'on' => false], WhatsApp::prefs($pdo, 3));
        WhatsApp::setOk($pdo, 3, true);
        assertEq(true, WhatsApp::prefs($pdo, 3)['on']);
        $pdo->exec('UPDATE users SET phone = NULL WHERE id = 3');
        assertEq(null, WhatsApp::prefs($pdo, 3));
    });
}
