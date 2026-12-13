<?php
// Called in the background by api.js after a save and on page load (at most once a minute).
// It does what scripts/tick.php does, so reminders and emails also work on hosts with no timer.
require __DIR__ . '/../src/bootstrap.php';

ignore_user_abort(true);
http_response_code(204);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    exit;
}
try {
    $pdo = DB::connect();
    if (!Tick::acquire($pdo)) {
        exit;
    }
    try {
        $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Karachi'));
        Bookings::expireHolds($pdo, $now);
        Tick::reminders($pdo, $now);
        Tick::sendOutbox($pdo, Mail::fromConfig(require __DIR__ . '/../config/config.php'), $now, 5, true);
        WhatsApp::sendOutbox($pdo, $now);
    } finally {
        Tick::release($pdo);
    }
} catch (Throwable $e) {
    error_log((string)$e);
}
