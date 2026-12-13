<?php
// Sends one test email through Brevo, to your own sender address. Run: C:\xampp\php\php.exe scripts\test-email.php
// Uses mail_live in config/config.php. Never prints the key.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit; }
$root = dirname(__DIR__);
foreach (['Http', 'Mailer', 'BrevoMailer'] as $c) { require_once "$root/src/$c.php"; }
$m = (require "$root/config/config.php")['mail_live'] ?? [];
foreach (['key' => 'the API key', 'from' => 'your verified sender email'] as $k => $what) {
    if (trim((string)($m[$k] ?? '')) === '') { echo "Missing: put $what in mail_live > $k in config/config.php, then run this again.\n"; exit(1); }
}
try {
    (new BrevoMailer($m))->send((string)$m['from'], 'KickSlot test email', "Brevo works. KickSlot can send email now.\n");
    echo "Sent. Check the inbox (and spam) of your sender address.\n";
} catch (Throwable $e) {
    echo 'Not sent. ' . $e->getMessage() . "\n";
    exit(1);
}
