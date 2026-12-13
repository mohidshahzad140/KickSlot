<?php
function test_register_and_login() {
    $a = new Auth(resetDb());
    $u = $a->register('Ali', 'ALI@x.com', '03001234567', 'secret123', 'player');
    assertEq('ali@x.com', $u['email']);
    assertEq($u['id'], $a->login('ali@x.com', 'secret123')['id']);
}
function test_register_rejects_admin_role_dup_email_short_password_bad_phone() {
    $a = new Auth(resetDb());
    assertApiCode('bad_role', fn() => $a->register('X','x@x.com','03001234567','secret123','admin'));
    assertApiCode('email_taken', fn() => $a->register('X','player@kickslot.test','03001234567','secret123','player'));
    assertApiCode('bad_password', fn() => $a->register('X','y@x.com','03001234567','short','player'));
    assertApiCode('bad_phone', fn() => $a->register('X','z@x.com','12345','secret123','player'));
}
function test_login_wrong_password_and_banned() {
    $pdo = resetDb(); $a = new Auth($pdo);
    assertApiCode('bad_login', fn() => $a->login('player@kickslot.test', 'nope'));
    assertApiCode('bad_login', fn() => $a->login('nobody@x.com', 'nope'));
    $pdo->exec("UPDATE users SET banned=1 WHERE email='player2@kickslot.test'");
    assertApiCode('banned', fn() => $a->login('player2@kickslot.test', 'password123'));
}
