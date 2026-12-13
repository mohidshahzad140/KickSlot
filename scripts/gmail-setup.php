<?php
// Connects the live site's email to your Gmail. Steps: docs/gmail-setup.md
//   php scripts/gmail-setup.php              copies the Google script (with its secret) to your clipboard
//   php scripts/gmail-setup.php <web address>  saves the script's address and sends one test email to you
// Saves into config/gmail.php (git-ignored). Never prints the secret.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit; }
$root = dirname(__DIR__);
foreach (['Http', 'Mailer', 'GmailScriptMailer'] as $c) { require_once "$root/src/$c.php"; }
$file = "$root/config/gmail.php";
$g = is_file($file) ? require $file : ['driver' => 'gmail_script', 'url' => '', 'secret' => bin2hex(random_bytes(24)), 'from_name' => 'KickSlot'];
$save = fn(array $g) => file_put_contents($file, "<?php\n// Live email through your Gmail. Made by scripts/gmail-setup.php. Keep private.\nreturn " . var_export($g, true) . ";\n");

$url = trim((string)($argv[1] ?? ''));
if ($url === '') {
    $save($g);
    $clip = popen('clip', 'w');
    fwrite($clip, str_replace('PASTE_SECRET_HERE', $g['secret'], file_get_contents("$root/scripts/gmail-script.js")));
    if (pclose($clip) !== 0) { echo "Could not copy to the clipboard.\n"; exit(1); }
    echo "Copied. Paste it into a new project at https://script.google.com (replace everything there).\n";
    exit;
}
if (!GmailScriptMailer::isScriptUrl($url)) {
    echo "That is not the web app address. It looks like https://script.google.com/macros/s/.../exec\n";
    exit(1);
}
$config = require "$root/config/config.php";
$to = (string)(($config['mail_live']['from'] ?? '') ?: ($config['mail']['user'] ?? ''));
if ($to === '') { echo "No address to test with: fill mail > user in config/config.php.\n"; exit(1); }
try {
    (new GmailScriptMailer(['url' => $url] + $g))->send($to, 'KickSlot test email', 'Gmail works. KickSlot can send email now. Sent ' . date('Y-m-d H:i:s') . "\n");
} catch (Throwable $e) {
    echo 'Not sent, nothing saved. ' . $e->getMessage() . "\n";
    exit(1);
}
$save(['url' => $url] + $g);
echo "Sent and saved. Check your inbox. Next: rebuild and upload the site (docs/gmail-setup.md, step 4).\n";
