<?php
function test_busiest_counts_bookings() {
    $pdo = resetDb(); $now = now('2026-12-01T09:00:00');
    $b = Bookings::create($pdo, 3, 1, '2026-12-01', [20, 21], 'online', $now);
    Bookings::confirm($pdo, (int)$b['id'], $now);
    $h = Stats::busiestHours($pdo, $now);
    $by = array_column($h, 'booked', 'hour');
    assertEq(1, $by[20]); assertEq(1, $by[21]); assertEq(0, $by[12]);
    assertEq(16, count($by));
    assertEq(10, $h[0]['hour']); assertEq('10 AM', $h[0]['label']);
    assertEq(25, $h[15]['hour']); assertEq('1 AM', $h[15]['label']);
}

function test_prices_sorted_and_approved_only() {
    $p = Stats::prices(resetDb());
    assertEq(40, count($p)); // approved venues only, pending fixture hidden
    $m = array_column($p, 'min_price'); $s = $m; sort($s); assertEq($s, $m);
    $by = array_column($p, null, 'arena_id');
    assertEq(3500, $by[1]['min_price']); assertEq(4500, $by[1]['peak_price']);
    assertEq(null, $by[2]['peak_price']);
}

function stats_import(string $csvPath): array {
    $p = proc_open([PHP_BINARY, __DIR__ . '/../scripts/import-arenas.php', $csvPath],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    return [proc_close($p), $out, $err];
}

function test_import_rejects_bad_row_and_accepts_template() {
    [$code, $out] = stats_import(__DIR__ . '/../data/arenas-template.csv');
    assertEq(0, $code);
    assertTrue(strpos($out, 'INSERT INTO arenas') !== false, 'has arena insert');
    assertTrue(strpos($out, 'INSERT INTO courts') !== false, 'has court insert');

    $lines = file(__DIR__ . '/../data/arenas-template.csv', FILE_IGNORE_NEW_LINES);
    $row = str_getcsv($lines[1]);
    $tmp = tempnam(sys_get_temp_dir(), 'ks');
    $bad = $row; $bad[4] = '12345';
    file_put_contents($tmp, $lines[0] . "\n" . implode(',', array_map(fn($v) => '"' . $v . '"', $bad)) . "\n");
    [$code, $out, $err] = stats_import($tmp);
    assertEq(1, $code); assertEq('', $out);
    assertTrue(strpos($err, 'Row 2') !== false, $err);

    $bad = $row; $bad[16] = 'nice; place';
    file_put_contents($tmp, $lines[0] . "\n" . implode(',', array_map(fn($v) => '"' . $v . '"', $bad)) . "\n");
    [$code, , $err] = stats_import($tmp);
    assertEq(1, $code);
    assertTrue(strpos($err, 'Row 2: description contains ; -- or #') !== false, $err);
    unlink($tmp);
}

function stats_import_row(array $over): array {
    $lines = file(__DIR__ . '/../data/arenas-template.csv', FILE_IGNORE_NEW_LINES);
    $head = str_getcsv($lines[0], ',', '"', '');
    $row = array_combine($head, str_getcsv($lines[1], ',', '"', ''));
    $row = array_merge($row, $over);
    $tmp = tempnam(sys_get_temp_dir(), 'ks');
    file_put_contents($tmp, $lines[0] . "\n" . implode(',', array_map(fn($v) => '"' . $v . '"', array_values($row))) . "\n");
    $res = stats_import($tmp);
    unlink($tmp);
    return $res;
}

function test_import_sport_pairs() {
    [$code, $out, $err] = stats_import_row(['courts' => 'padel:3:5000|futsal:1:3500']);
    assertEq(0, $code, $err);
    assertEq(4, substr_count($out, 'INSERT INTO courts'));
    assertEq(3, preg_match_all("/slug = 'padel'\), 'Court \d', 5000,/", $out));
    assertEq(1, preg_match_all("/slug = 'futsal'\), 'Turf \d', 3500,/", $out));
    assertTrue(strpos($out, "'Court 3'") !== false && strpos($out, "'Turf 1'") !== false, 'unit names per sport');
}

function test_import_unknown_sport() {
    [$code, $out, $err] = stats_import_row(['courts' => 'quidditch:2:5000']);
    assertEq(1, $code); assertEq('', $out);
    assertTrue(strpos($err, 'Row 2: unknown sport') !== false, $err);
}

function test_import_bare_number_still_futsal() {
    [$code, $out, $err] = stats_import_row(['courts' => '2', 'base_price' => '3500']);
    assertEq(0, $code, $err);
    assertEq(2, preg_match_all("/slug = 'futsal'\), 'Turf \d', 3500,/", $out));
}

function test_import_total_courts_limit_and_price_floor() {
    [$code, , $err] = stats_import_row(['courts' => 'padel:15:5000|futsal:6:3500']);
    assertEq(1, $code); assertTrue(strpos($err, 'Row 2: courts must be 1 to 20') !== false, $err);
    [$code, , $err] = stats_import_row(['courts' => 'padel:1:50']);
    assertEq(1, $code); assertTrue(strpos($err, 'Row 2') !== false, $err);
}

function test_import_landline_and_google_columns() {
    [$code, $out, $err] = stats_import_row(['phone' => '0412696670', 'whatsapp' => '', 'google_rating' => '4.2', 'google_count' => '835', 'link_url' => 'https://example.com/x']);
    assertEq(0, $code, $err);
    assertTrue(strpos($out, "'0412696670'") !== false, 'landline kept');
    assertTrue(strpos($out, '4.2, 835') !== false, 'google fields');
    [$code, $out, $err] = stats_import_row(['phone' => '']);
    assertEq(0, $code, $err);
    assertTrue(strpos($out, 'NULL, NULL, NULL') !== false || strpos($out, ', NULL, ') !== false, 'empty phone becomes NULL');
    [$code, , $err] = stats_import_row(['phone' => '04112345']);
    assertEq(1, $code);
    [$code, , $err] = stats_import_row(['whatsapp' => '0412696670']);
    assertEq(1, $code);
}

function test_sport_prices_one_row_per_live_sport() {
    $pdo = resetDb();
    $p = Stats::sportPrices($pdo);
    assertEq(6, count($p));
    assertEq('snooker', $p[0]['slug']);
    foreach ($p as $r) { assertTrue($r['min'] >= 100 && $r['min'] <= $r['max'], $r['slug'] . ' range'); }
    $pdo->exec("UPDATE courts SET active = 0 WHERE sport_id = 6");
    assertTrue(!in_array('snooker', array_column(Stats::sportPrices($pdo), 'slug'), true), 'inactive sport dropped');
}
