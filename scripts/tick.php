<?php
// Cron entry point: php scripts/tick.php (every minute or so).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../src/bootstrap.php';

$cfg = require __DIR__ . '/../config/config.php';
$pdo = DB::connect();
if (!Tick::acquire($pdo)) {
    echo "busy\n";
    exit(0);
}
try {
    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Karachi'));
    Bookings::expireHolds($pdo, $now);
    $reminded = Tick::reminders($pdo, $now);
    $r = Tick::sendOutbox($pdo, Mail::fromConfig($cfg), $now);
    echo "reminded $reminded, sent {$r['sent']}, failed {$r['failed']}, skipped {$r['skipped']}\n";
    $w = WhatsApp::sendOutbox($pdo, $now, 20);
    echo "whatsapp: sent {$w['sent']}, failed {$w['failed']}\n";
} finally {
    Tick::release($pdo);
}
