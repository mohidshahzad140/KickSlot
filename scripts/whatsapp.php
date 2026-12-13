<?php
// WhatsApp setup helper. Full steps: docs/whatsapp-setup.md. Never prints the token.
//   C:\xampp\php\php.exe scripts\whatsapp.php template           asks Meta to approve our message
//   C:\xampp\php\php.exe scripts\whatsapp.php status             shows if it is approved yet
//   C:\xampp\php\php.exe scripts\whatsapp.php test 03XXXXXXXXX   sends one sample message to that number
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../src/bootstrap.php';

$do = $argv[1] ?? '';
$c = (require __DIR__ . '/../config/config.php')['whatsapp'] ?? [];
$need = ['template' => ['token', 'account_id'], 'status' => ['token', 'account_id'], 'test' => ['token', 'phone_id']][$do] ?? null;
if ($need === null) { echo "Use: template, status, or test 03XXXXXXXXX\n"; exit(1); }
foreach ($need as $k) {
    if (trim((string)($c[$k] ?? '')) === '') { echo "Missing: fill in whatsapp > $k in config/config.php, then run this again.\n"; exit(1); }
}
$sample = BookingMessage::values([
    'id' => 76, 'slot_date' => '2026-11-29', 'hours' => '21,22', 'total_rs' => 10000, 'pay_now_rs' => 500, 'due_at_ground_rs' => 9500,
    'player_name' => 'Ali Khan', 'arena_name' => 'Padel Pavilion', 'address' => 'Main Sargodha Rd, adjacent FDA City, Faisalabad', 'area_name' => 'Sargodha Road',
    'lat' => '31.4698', 'lng' => '73.0888', 'map_url' => null, 'sport_name' => 'Padel', 'court_only' => 'Court 1',
]);
try {
    if ($do === 'template') {
        $r = WhatsApp::createTemplate($sample);
        echo 'Sent to Meta for approval. Status now: ' . ($r['status'] ?? 'unknown') . ".\nCheck later with: scripts\\whatsapp.php status\n";
    } elseif ($do === 'status') {
        $rows = WhatsApp::templateStatus()['data'] ?? [];
        if (!$rows) { echo "Not created yet. Run: scripts\\whatsapp.php template\n"; }
        foreach ($rows as $t) { echo "{$t['name']}: {$t['status']}, category {$t['category']}" . (($t['rejected_reason'] ?? 'NONE') !== 'NONE' ? ", reason {$t['rejected_reason']}" : '') . "\n"; }
    } else {
        $to = WhatsApp::number($argv[2] ?? null);
        if ($to === null) { echo "Give a Pakistani mobile like 03001234567.\n"; exit(1); }
        WhatsApp::send($to, $sample);
        echo "Meta accepted it. Check WhatsApp on that phone.\n";
    }
} catch (Throwable $e) {
    echo 'Did not work. ' . $e->getMessage() . "\n";
    exit(1);
}
