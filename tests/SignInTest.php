<?php
function signInCfg(): array {
    return ['app_url' => 'https://site.test/', 'oauth' => ['google' => ['id' => 'gid', 'secret' => 's'], 'domailit' => ['id' => 'did', 'secret' => '']]];
}
function googleProfile(string $email, string $sub = 'g-1'): array {
    return SignIn::readProfile('google', ['sub' => $sub, 'email' => $email, 'email_verified' => true, 'name' => 'Sana']);
}
function test_signin_button_needs_id_and_secret() {
    assertEq(['google'], SignIn::enabled(signInCfg()));
    assertEq([], SignIn::enabled([]));
}
function test_signin_start_saves_state_and_pkce() {
    $s = [];
    parse_str((string)parse_url(SignIn::start(signInCfg(), 'google', $s, 'arena.html?id=1'), PHP_URL_QUERY), $q);
    assertEq($s['oauth']['state'], $q['state']);
    assertEq('https://site.test/api/google.php', $q['redirect_uri']);
    assertEq(rtrim(strtr(base64_encode(hash('sha256', $s['oauth']['verifier'], true)), '+/', '-_'), '='), $q['code_challenge']);
    assertEq('arena.html?id=1', $s['oauth']['next']);
    assertEq('', SignIn::safeNext('https://evil.com'));
    assertEq('', SignIn::safeNext('//evil.com'));
}
function test_signin_rejects_wrong_state_or_provider() {
    $saved = ['provider' => 'google', 'state' => 'abc', 'verifier' => 'v'];
    assertApiCode('bad_state', fn() => SignIn::profile(signInCfg(), 'google', $saved, 'nope', 'c'));
    assertApiCode('bad_state', fn() => SignIn::profile(signInCfg(), 'google', [], '', 'c'));
    assertApiCode('bad_state', fn() => SignIn::profile(signInCfg(), 'domailit', $saved, 'abc', 'c'));
}
function test_signin_rejects_unverified_email() {
    assertApiCode('no_email', fn() => SignIn::readProfile('google', ['sub' => '1', 'email' => 'a@b.com', 'email_verified' => false]));
    assertApiCode('no_email', fn() => SignIn::readProfile('google', ['sub' => '1', 'email' => 'a@b.com', 'email_verified' => 'false']));
}
function test_signin_new_person_then_login() {
    $pdo = resetDb();
    $p = googleProfile('sana@gmail.com');
    assertEq('new', SignIn::resolve($pdo, $p)['status']);
    assertApiCode('bad_phone', fn() => SignIn::finish($pdo, $p, '123', 'player'));
    assertApiCode('bad_role', fn() => SignIn::finish($pdo, $p, '03001234567', 'admin'));
    $u = SignIn::finish($pdo, $p, '03001234567', 'owner');
    assertEq('owner', $u['role']);
    assertEq(['status' => 'login', 'user_id' => $u['id']], SignIn::resolve($pdo, $p));
}
function test_signin_existing_email_is_not_linked_automatically() {
    $pdo = resetDb();
    $p = googleProfile('player@kickslot.test');
    assertEq(['status' => 'link'], SignIn::resolve($pdo, $p));
    $id = (int)$pdo->query("SELECT id FROM users WHERE email='player@kickslot.test'")->fetchColumn();
    SignIn::link($pdo, $id, $p);
    assertEq($id, SignIn::resolve($pdo, $p)['user_id']);
    $pdo->exec("UPDATE users SET banned=1 WHERE id=$id");
    assertApiCode('banned', fn() => SignIn::resolve($pdo, $p));
}
function test_signin_pending_expires() {
    assertTrue(SignIn::pending(['signin' => ['at' => 1000]], 1900) !== null);
    assertEq(null, SignIn::pending(['signin' => ['at' => 1000]], 1901));
    assertEq(null, SignIn::pending([], 1));
}
function test_outbox_backoff_waits_between_attempts() {
    $pdo = resetDb(); $m = new FakeMailer(); $m->fail = 'boom';
    Mail::queue($pdo, 'a@gmail.com', 'One', 'b', 'other');
    $pdo->exec("UPDATE email_outbox SET created_at = '2026-12-01 10:00:00'");
    assertEq(1, Tick::sendOutbox($pdo, $m, now('2026-12-01T10:00:05'), 5, true)['failed']);
    assertEq(0, Tick::sendOutbox($pdo, $m, now('2026-12-01T10:00:10'), 5, true)['failed']);
    assertEq(1, Tick::sendOutbox($pdo, $m, now('2026-12-01T10:02:05'), 5, true)['failed']);
}
function test_brevo_payload_and_driver() {
    assertTrue(Mail::fromConfig(['mail' => ['driver' => 'brevo']]) instanceof BrevoMailer);
    $p = (new BrevoMailer(['from' => 'me@x.com']))->payload('a@b.com', 'Hi', 'Body');
    assertEq('me@x.com', $p['sender']['email']);
    assertEq([['email' => 'a@b.com']], $p['to']);
}
