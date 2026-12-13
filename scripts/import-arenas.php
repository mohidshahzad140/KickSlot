<?php
// Usage: php scripts/import-arenas.php data/arenas.csv > sql/arenas-import.sql
// CLI only. Validates every row, then prints INSERTs (approved arenas owned by the seed owner, plus courts).
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}
$path = $argv[1] ?? '';
if ($path === '' || !is_file($path)) {
    fwrite(STDERR, "Usage: php scripts/import-arenas.php data/arenas.csv\n");
    exit(1);
}
const COLS = ['name', 'area', 'address', 'map_url', 'phone', 'whatsapp', 'lat', 'lng', 'open_hour', 'close_hour',
    'courts', 'base_price', 'peak_price', 'peak_start', 'peak_end', 'facilities', 'description',
    'google_rating', 'google_count', 'link_url'];
// Sport slug => unit word for default court names. Must match the sports table.
const SPORT_UNITS = ['futsal' => 'turf', 'padel' => 'court', 'cricket' => 'net', 'badminton' => 'court',
    'table-tennis' => 'table', 'snooker' => 'table'];
const AREAS = ['Canal Expressway', 'Canal Road', 'Daewoo Road', 'Samundri Road', 'Narwala Road', 'Sargodha Road', 'Susan Road',
    'Samanabad', 'Saleemi Chowk', 'Satiana Road', 'Chak 208 Road', 'G.M Abad', 'Other Faisalabad'];

function sqlText(string $v): string {
    return "'" . str_replace(["\\", "'"], ["\\\\", "''"], $v) . "'";
}

$fh = fopen($path, 'r');
$header = fgetcsv($fh, 0, ',', '"', '');
if (isset($header[0])) {
    $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]); // Excel BOM
}
if ($header !== COLS) {
    fwrite(STDERR, 'Row 1: header must be exactly: ' . implode(',', COLS) . "\n");
    exit(1);
}
$errors = [];
$sql = [];
$n = 1;
while (($r = fgetcsv($fh, 0, ',', '"', '')) !== false) {
    $n++;
    if (count(array_filter($r, fn($x) => trim((string)$x) !== '')) === 0) {
        continue; // blank line
    }
    $r = array_map('trim', $r);
    if (count($r) !== count(COLS)) {
        $errors[] = "Row $n: expected " . count(COLS) . ' columns, got ' . count($r);
        continue;
    }
    $v = array_combine(COLS, $r);
    $err = null;
    // The project's SQL splitter breaks on ; -- and #, so refuse them in free text.
    foreach (['name', 'address', 'map_url', 'description', 'link_url'] as $f) {
        if (preg_match('/;|--|#/', $v[$f])) { $err = "$f contains ; -- or #"; break; }
    }
    // facilities uses ; as its CSV separator, so only -- and # are refused there.
    if (!$err && preg_match('/--|#/', $v['facilities'])) { $err = 'facilities contains ; -- or #'; }
    if (!$err) {
        foreach (['name', 'address', 'map_url', 'description', 'facilities'] as $f) {
            if (preg_match('/[\r\n]/', $v[$f])) { $err = "$f contains a line break"; break; }
        }
    }
    if (!$err && $v['name'] === '') { $err = 'name is required'; }
    if (!$err && !in_array($v['area'], AREAS, true)) { $err = 'area must be one of ' . implode(', ', AREAS); }
    if (!$err && $v['phone'] !== '' && !preg_match('/^(03\d{9}|041\d{7})$/', $v['phone'])) { $err = 'phone must match 03XXXXXXXXX or 041XXXXXXX, or be empty'; }
    if (!$err && $v['whatsapp'] !== '' && !preg_match('/^03\d{9}$/', $v['whatsapp'])) { $err = 'whatsapp must match 03XXXXXXXXX or be empty'; }
    foreach (['lat', 'lng'] as $f) {
        if (!$err && $v[$f] !== '' && !is_numeric($v[$f])) { $err = "$f must be numeric"; }
    }
    if (!$err && (($v['lat'] === '') !== ($v['lng'] === ''))) { $err = 'lat and lng must both be set or both empty'; }
    foreach (['open_hour', 'close_hour', 'base_price'] as $f) {
        if (!$err && !preg_match('/^\d+$/', $v[$f])) { $err = "$f must be a whole number"; }
    }
    foreach (['peak_price', 'peak_start', 'peak_end'] as $f) {
        if (!$err && $v[$f] !== '' && !preg_match('/^\d+$/', $v[$f])) { $err = "$f must be a whole number or empty"; }
    }
    if (!$err) {
        $peak = [$v['peak_price'] !== '', $v['peak_start'] !== '', $v['peak_end'] !== ''];
        if (count(array_unique($peak)) !== 1) { $err = 'peak_price, peak_start and peak_end must all be set or all empty'; }
    }
    if (!$err && !((int)$v['open_hour'] >= 0 && (int)$v['open_hour'] < (int)$v['close_hour'] && (int)$v['close_hour'] <= 30)) {
        $err = 'hours must satisfy 0 <= open_hour < close_hour <= 30';
    }
    if (!$err && ((int)$v['base_price'] < 100 || (int)$v['base_price'] > 50000)) { $err = 'base_price must be Rs 100-50,000'; }
    if (!$err && $v['peak_price'] !== '' && ((int)$v['peak_price'] < 100 || (int)$v['peak_price'] > 50000)) { $err = 'peak_price must be Rs 100-50,000'; }
    // courts: N (futsal at base_price) or sport:count:price pairs joined by |.
    $groups = [];
    if (!$err) {
        if (preg_match('/^\d+$/', $v['courts'])) {
            $groups[] = ['futsal', (int)$v['courts'], (int)$v['base_price']];
        } else {
            foreach (explode('|', $v['courts']) as $pair) {
                if (!preg_match('/^([a-z][a-z-]*):(\d+):(\d+)$/', trim($pair), $m)) { $err = 'courts must be a number or sport:count:price pairs joined by |'; break; }
                if (!isset(SPORT_UNITS[$m[1]])) { $err = 'unknown sport'; break; }
                if ((int)$m[3] < 100 || (int)$m[3] > 50000) { $err = 'court price must be Rs 100-50,000'; break; }
                $groups[] = [$m[1], (int)$m[2], (int)$m[3]];
            }
        }
    }
    if (!$err) {
        $total = array_sum(array_column($groups, 1));
        if ($total < 1 || $total > 20 || min(array_column($groups, 1)) < 1) { $err = 'courts must be 1 to 20'; }
    }
    if (!$err && ($v['google_rating'] === '') !== ($v['google_count'] === '')) { $err = 'google_rating and google_count must both be set or both empty'; }
    if (!$err && $v['google_rating'] !== '' && !(preg_match('/^[0-5](\.\d)?$/', $v['google_rating']) && (float)$v['google_rating'] <= 5)) { $err = 'google_rating must be 0 to 5 with one decimal'; }
    if (!$err && $v['google_count'] !== '' && !preg_match('/^\d{1,9}$/', $v['google_count'])) { $err = 'google_count must be a whole number or empty'; }
    if (!$err && $v['link_url'] !== '' && !preg_match('~^https?://\S{1,480}$~i', $v['link_url'])) { $err = 'link_url must start with http:// or https://'; }
    if ($err) {
        $errors[] = "Row $n: $err";
        continue;
    }
    $opt = fn($s) => $s === '' ? 'NULL' : sqlText($s);
    $num = fn($s) => $s === '' ? 'NULL' : (string)(float)$s;
    $int = fn($s) => $s === '' ? 'NULL' : (string)(int)$s;
    $fac = implode(',', array_filter(array_map('trim', explode(';', $v['facilities'])), fn($x) => $x !== ''));
    $sql[] = 'INSERT INTO arenas (owner_id, area_id, name, address, map_url, phone, whatsapp, description, lat, lng, facilities, open_hour, close_hour, status, google_rating, google_count, link_url) VALUES ('
        . "(SELECT id FROM users WHERE email='owner@kickslot.test'), "
        . '(SELECT id FROM areas WHERE name = ' . sqlText($v['area']) . '), '
        . sqlText($v['name']) . ', ' . $opt($v['address']) . ', ' . $opt($v['map_url']) . ', ' . $opt($v['phone']) . ', '
        . $opt($v['whatsapp']) . ', ' . $opt($v['description']) . ', ' . $num($v['lat']) . ', ' . $num($v['lng']) . ', '
        . sqlText($fac) . ', ' . (int)$v['open_hour'] . ', ' . (int)$v['close_hour'] . ", 'approved', "
        . $num($v['google_rating']) . ', ' . $int($v['google_count']) . ', ' . $opt($v['link_url']) . ');';
    foreach ($groups as [$slug, $count, $price]) {
        for ($c = 1; $c <= $count; $c++) {
            $sql[] = 'INSERT INTO courts (arena_id, sport_id, name, base_price, peak_price, peak_start, peak_end) VALUES ('
                . '(SELECT MAX(id) FROM arenas), (SELECT id FROM sports WHERE slug = ' . sqlText($slug) . '), '
                . sqlText(ucfirst(SPORT_UNITS[$slug]) . " $c") . ', ' . $price . ', '
                . $int($v['peak_price']) . ', ' . $int($v['peak_start']) . ', ' . $int($v['peak_end']) . ');';
        }
    }
}
fclose($fh);
if ($errors) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}
echo "-- Generated by scripts/import-arenas.php\n" . implode("\n", $sql) . "\n";
