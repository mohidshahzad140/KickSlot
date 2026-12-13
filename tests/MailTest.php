<?php
class FakeMailer implements Mailer {
    public array $sent = [];
    public ?string $fail = null;
    public function send(string $to, string $subject, string $body): void {
        if ($this->fail !== null) {
            throw new RuntimeException($this->fail);
        }
        $this->sent[] = [$to, $subject, $body];
    }
}

function test_queue_strips_newlines_and_stores_kind() {
    $pdo = resetDb();
    Mail::queue($pdo, 'a@gmail.com', "Hi\r\nBcc: x", 'body', 'booking_confirmed', 7);
    $r = $pdo->query('SELECT * FROM email_outbox')->fetch(PDO::FETCH_ASSOC);
    assertEq('Hi Bcc: x', $r['subject']);
    assertEq('booking_confirmed', $r['kind']);
    assertEq(7, (int)$r['ref_id']);
    assertEq(0, (int)$r['attempts']);
}

function test_is_test_address() {
    assertTrue(Mail::isTestAddress('p@kickslot.test'));
    assertTrue(Mail::isTestAddress('x@foo.example'));
    assertTrue(Mail::isTestAddress('x@example.com'));
    assertTrue(!Mail::isTestAddress('a@gmail.com'));
}

function test_tick_sends_pending_and_marks_sent() {
    $pdo = resetDb(); $m = new FakeMailer();
    Mail::queue($pdo, 'a@gmail.com', 'One', 'b', 'other');
    Mail::queue($pdo, 'a@gmail.com', 'Two', 'b', 'other');
    $r = Tick::sendOutbox($pdo, $m, now('2026-12-01T10:00:00'));
    assertEq(['sent' => 2, 'failed' => 0, 'skipped' => 0], $r);
    assertEq(2, (int)$pdo->query('SELECT COUNT(*) FROM email_outbox WHERE sent_at IS NOT NULL')->fetchColumn());
    assertEq(2, count($m->sent));
}

function test_tick_skips_test_domains() {
    $pdo = resetDb(); $m = new FakeMailer();
    Mail::queue($pdo, 'p@kickslot.test', 'One', 'b', 'other');
    Mail::queue($pdo, 'x@foo.example', 'Two', 'b', 'other');
    $r = Tick::sendOutbox($pdo, $m, now('2026-12-01T10:00:00'));
    assertEq(['sent' => 0, 'failed' => 0, 'skipped' => 2], $r);
    assertEq(0, count($m->sent));
    assertEq(2, (int)$pdo->query('SELECT COUNT(*) FROM email_outbox WHERE skipped_at IS NOT NULL')->fetchColumn());
}

function test_tick_failure_counts_attempts_and_gives_up_at_5() {
    $pdo = resetDb(); $m = new FakeMailer(); $m->fail = 'boom';
    Mail::queue($pdo, 'a@gmail.com', 'One', 'b', 'other');
    for ($i = 0; $i < 5; $i++) {
        $r = Tick::sendOutbox($pdo, $m, now('2026-12-01T10:00:00'));
        assertEq(1, $r['failed']);
    }
    $row = $pdo->query('SELECT attempts, last_error, sent_at FROM email_outbox')->fetch(PDO::FETCH_ASSOC);
    assertEq(5, (int)$row['attempts']);
    assertEq('boom', $row['last_error']);
    assertEq(null, $row['sent_at']);
    $r = Tick::sendOutbox($pdo, $m, now('2026-12-01T10:00:00'));
    assertEq(['sent' => 0, 'failed' => 0, 'skipped' => 0], $r);
    assertEq(5, (int)$pdo->query('SELECT attempts FROM email_outbox')->fetchColumn());
}

function test_tick_never_resends_sent_rows() {
    $pdo = resetDb(); $m = new FakeMailer();
    Mail::queue($pdo, 'a@gmail.com', 'One', 'b', 'other');
    Tick::sendOutbox($pdo, $m, now('2026-12-01T10:00:00'));
    Tick::sendOutbox($pdo, $m, now('2026-12-01T10:05:00'));
    assertEq(1, count($m->sent));
}

function test_second_tick_is_locked_out() {
    $pdo = resetDb();
    $other = DB::connect(true);
    assertEq(1, (int)$other->query("SELECT GET_LOCK(CONCAT('ks_tick_', DATABASE()), 0)")->fetchColumn());
    assertTrue(!Tick::acquire($pdo), 'lock held elsewhere');
    $other->query("SELECT RELEASE_LOCK(CONCAT('ks_tick_', DATABASE()))")->closeCursor();
    assertTrue(Tick::acquire($pdo), 'free after release');
    Tick::release($pdo);
}

function test_existing_emails_use_queue() {
    $pdo = resetDb();
    Admin::approve($pdo, 41);
    assertEq('arena_approved', $pdo->query('SELECT kind FROM email_outbox')->fetchColumn());
    $g = new Payments\MockGateway('test-secret', 'http://localhost/kickslot');
    $b = Bookings::create($pdo, 3, 1, '2026-12-01', [18, 19], 'online', now('2026-12-01T12:00:00'));
    $url = Payments::begin($pdo, $g, 3, (int)$b['id'], now('2026-12-01T12:01:00'));
    parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
    Payments::complete($pdo, $g, ['ref' => $q['ref'], 'result' => 'success', 'sig' => $g->sign($q['ref'], 'success')], now('2026-12-01T12:02:00'));
    $kinds = $pdo->query('SELECT kind FROM email_outbox ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    assertEq(['arena_approved', 'booking_confirmed'], $kinds);
}

function test_test_address_edge_cases() {
    assertTrue(Mail::isTestAddress('P@KickSlot.TEST'), 'uppercase');
    assertTrue(Mail::isTestAddress('x@foo.test.'), 'trailing dot');
    assertTrue(!Mail::isTestAddress("x@foo.test\n.com"), 'newline trick');
    assertTrue(!Mail::isTestAddress('a@x.test.com'), 'subdomain of real tld');
    assertTrue(!Mail::isTestAddress('someone@gmail.com'), 'real');
}

function test_queue_rejects_line_breaks_in_address() {
    $pdo = resetDb();
    assertThrows(InvalidArgumentException::class, fn() => Mail::queue($pdo, "a@gmail.com\r\nBcc: b@gmail.com", 's', 'b', 'other'));
}

class FirstFailMailer implements Mailer {
    public array $sent = [];
    private bool $failed = false;
    public function send(string $to, string $subject, string $body): void {
        if (!$this->failed) { $this->failed = true; throw new RuntimeException(str_repeat('e', 900)); }
        $this->sent[] = $to;
    }
}

function test_one_failure_does_not_stop_batch_and_error_truncated() {
    $pdo = resetDb();
    Mail::queue($pdo, 'a@gmail.com', 's', 'b', 'other');
    Mail::queue($pdo, 'b@gmail.com', 's', 'b', 'other');
    $m = new FirstFailMailer();
    $r = Tick::sendOutbox($pdo, $m, now('2026-12-01 10:00:00'));
    assertEq(1, $r['sent']);
    assertEq(1, $r['failed']);
    assertEq(['b@gmail.com'], $m->sent);
    assertEq(500, strlen((string)$pdo->query("SELECT last_error FROM email_outbox WHERE to_email='a@gmail.com'")->fetchColumn()));
}
