<?php
// Builds deploy/: an upload-ready copy of KickSlot for a PHP + MySQL host where the site sits at the domain root.
//   php scripts/build-deploy.php          paid host (Gmail SMTP, cron, forced HTTPS)
//   php scripts/build-deploy.php --free   free host such as InfinityFree: no SMTP or cron, so mail goes to data/mail.log;
//                                         HTTPS is not forced until the host has issued a certificate
// Output (git-ignored):
//   deploy/site/          upload its contents into public_html/
//   deploy/kickslot.sql   import into the host's database (phpMyAdmin)
//   deploy/ADMIN-LOGIN.txt the admin login for the live site (keep private)
//   deploy/reset-admin.sql makes the live admin password match ADMIN-LOGIN.txt again (run in phpMyAdmin if login fails)
// Every seeded account gets a fresh random password, so the public site never accepts password123.
// Mail settings are copied from config/config.php; database settings are left as CHANGE_ME for you to fill on the host.

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__);
$out = $root . '/deploy';
$site = $out . '/site';
$free = in_array('--free', $argv, true);
// Optional host values: --db-host= --db-name= --db-user= --url=  (anything not given stays CHANGE_ME)
$opt = getopt('', ['free', 'db-host:', 'db-name:', 'db-user:', 'url:']);

function rrmdir(string $d): void {
    if (!is_dir($d)) { return; }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($d);
}
function copyTree(string $from, string $to, array $skip = []): void {
    @mkdir($to, 0777, true);
    foreach (new DirectoryIterator($from) as $f) {
        if ($f->isDot() || in_array($f->getFilename(), $skip, true)) { continue; }
        $dst = $to . '/' . $f->getFilename();
        $f->isDir() ? copyTree($f->getPathname(), $dst, $skip) : copy($f->getPathname(), $dst);
    }
}
function deny(string $dir): void { @mkdir($dir, 0777, true); file_put_contents($dir . '/.htaccess', "Require all denied\n"); }
function rnd(int $n): string { return bin2hex(random_bytes($n)); }

// Keep the admin password across rebuilds: the live database already uses it.
$keepAdmin = is_file("$out/ADMIN-LOGIN.txt") && preg_match('/^password: (\S+)$/m', file_get_contents("$out/ADMIN-LOGIN.txt"), $m) ? $m[1] : null;
rrmdir($out);
mkdir($site, 0777, true);

// Code
copy("$root/index.html", "$site/index.html");
foreach (['api', 'lib', 'src'] as $d) { copyTree("$root/$d", "$site/$d"); }
copyTree("$root/public", "$site/public");
rrmdir("$site/public/img/arenas"); // local test uploads stay local
mkdir("$site/public/img/arenas", 0777, true);
@mkdir("$site/scripts", 0777, true);
copy("$root/scripts/tick.php", "$site/scripts/tick.php");
@mkdir("$site/data", 0777, true);

// 404 page: the live site sits at the domain root
$p = "$site/public/404.html";
file_put_contents($p, str_replace('<base href="/kickslot/public/">', '<base href="/public/">', file_get_contents($p)));

// Root rules: HTTPS, 404 page, no caching surprises, internals never served
$ht = file_get_contents("$root/.htaccess");
$ht = str_replace('^/kickslot/(', '^/(', $ht);
$https = ($free && strpos($opt['url'] ?? '', 'https://') !== 0) ? '' : "<IfModule mod_rewrite.c>\n    RewriteEngine On\n    RewriteCond %{HTTPS} off\n    RewriteCond %{HTTP:X-Forwarded-Proto} !https\n    RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]\n</IfModule>\n\n";
$ht = "ErrorDocument 404 /public/404.html\n\n" . $https . $ht;
file_put_contents("$site/.htaccess", $ht);
foreach (['lib', 'src', 'config', 'data', 'scripts'] as $d) { deny("$site/$d"); }

// Config: mail copied from the local config, DB left for the host's values
$local = require "$root/config/config.php";
$liveMail = !empty($local['mail_live']['key']) && !empty($local['mail_live']['from']) ? $local['mail_live'] : null; // Brevo works on free hosts
$gmail = is_file("$root/config/gmail.php") ? require "$root/config/gmail.php" : [];
if (!empty($gmail['url']) && !empty($gmail['secret'])) { $liveMail = $gmail; } // your own Gmail wins once scripts/gmail-setup.php has tested it
$cfg = [
    'db' => ['host' => $opt['db-host'] ?? ($free ? 'CHANGE_ME' : 'localhost'), 'name' => $opt['db-name'] ?? 'CHANGE_ME', 'test_name' => '', 'user' => $opt['db-user'] ?? 'CHANGE_ME', 'pass' => 'PASTE_MYSQL_PASSWORD_HERE'],
    'app_url' => $opt['url'] ?? 'https://CHANGE_ME',
    'mail' => $free ? $liveMail ?? ['driver' => 'log', 'host' => '', 'port' => 587, 'user' => '', 'pass' => '', 'from_name' => 'KickSlot'] : $local['mail'],
    'oauth' => $local['oauth'] ?? [],
    'whatsapp' => $local['whatsapp'] ?? [],
    'mock_secret' => rnd(24),
];
file_put_contents("$site/config/config.php", "<?php\n// Live config. Fill the CHANGE_ME values with the host's database details and your site address (no trailing slash).\nreturn " . var_export($cfg, true) . ";\n");

// Database: schema + seed, then fresh passwords for every seeded account
$sql = "-- KickSlot live database. Import into an empty database.\n" . file_get_contents("$root/sql/schema.sql") . "\n" . file_get_contents("$root/sql/seed.sql") . "\n";
$adminPass = $keepAdmin ?? rnd(6);
$sql .= "UPDATE users SET password_hash='" . password_hash(rnd(16), PASSWORD_DEFAULT) . "' WHERE role <> 'admin';\n";
$sql .= "UPDATE users SET password_hash='" . password_hash($adminPass, PASSWORD_DEFAULT) . "' WHERE role = 'admin';\n";
file_put_contents("$out/kickslot.sql", $sql);
copy("$root/sql/migrations/2026-12-12-user-identities.sql", "$out/add-signin-table.sql"); // for a live site that is already installed
copy("$root/sql/migrations/2026-12-12-whatsapp.sql", "$out/add-whatsapp.sql"); // same: run once before turning WhatsApp on

// One-time web installer for hosts without a shell: loads data/kickslot.sql (not web-readable), then deletes both.
// Its name carries a random token, so nobody can guess it before you run it.
copy("$out/kickslot.sql", "$site/data/kickslot.sql");
$installer = 'install-' . rnd(8) . '.php';
file_put_contents("$site/$installer", <<<'PHP'
<?php
// KickSlot one-time installer: creates the tables and venues, then deletes itself.
header('Content-Type: text/plain; charset=utf-8');
set_time_limit(300);
$sqlFile = __DIR__ . '/data/kickslot.sql';
if (!is_file($sqlFile)) { exit("Already installed (data/kickslot.sql is gone).\n"); }
try {
    $c = (require __DIR__ . '/config/config.php')['db'];
    $pdo = new PDO("mysql:host={$c['host']};dbname={$c['name']};charset=utf8mb4", $c['user'], $c['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $sql = preg_replace('/^--.*$/m', '', file_get_contents($sqlFile));
    $n = 0;
    foreach (preg_split('/;\s*\n/', $sql) as $stmt) {
        if (trim($stmt) !== '') { $pdo->exec($stmt); $n++; }
    }
    $arenas = $pdo->query('SELECT COUNT(*) FROM arenas')->fetchColumn();
    echo "OK: ran $n statements, $arenas venues loaded.\n";
    unlink($sqlFile);
    unlink(__FILE__);
    echo "Installer deleted. Open the site: /public/index.html\n";
} catch (Throwable $e) {
    http_response_code(500);
    echo "FAILED: " . $e->getMessage() . "\nFix config/config.php and reload this page.\n";
}
PHP);
file_put_contents("$out/INSTALLER.txt", "$installer\n");
file_put_contents("$out/ADMIN-LOGIN.txt", "KickSlot live admin\nemail: admin@kickslot.test\npassword: $adminPass\nChange nothing else here; keep this file private.\n");
// If the live admin login stops matching ADMIN-LOGIN.txt (for example the database was installed from an older build),
// run this one statement in the host's phpMyAdmin. It changes only the admin's password, nothing else.
file_put_contents("$out/reset-admin.sql", "-- Sets the live admin password to the one in ADMIN-LOGIN.txt. Run in phpMyAdmin (SQL tab) on the KickSlot database.\n"
    . "UPDATE users SET password_hash = '" . password_hash($adminPass, PASSWORD_DEFAULT) . "', banned = 0 WHERE email = 'admin@kickslot.test' AND role = 'admin';\n");

echo 'Email on the live site: ' . $cfg['mail']['driver'] . "\n";
echo "Built deploy/site, deploy/kickslot.sql, deploy/ADMIN-LOGIN.txt, deploy/reset-admin.sql\n";
