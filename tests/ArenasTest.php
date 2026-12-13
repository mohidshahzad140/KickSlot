<?php
function test_search_filters() {
    $pdo = resetDb(); $now = now('2026-12-01T09:00:00');
    assertEq(40, count(Arenas::search($pdo, ['date'=>'2026-12-01'], $now))); // 40 approved venues, the pending fixture is hidden
    $res = Arenas::search($pdo, ['date'=>'2026-12-01','facility'=>'Cafe','max_price'=>4000], $now);
    assertTrue(count($res) > 0, 'filtered result should not be empty');
    foreach ($res as $a) {
        assertTrue(in_array('Cafe', $a['facilities'])); assertTrue($a['min_price'] <= 4000);
    }
    assertApiCode('not_found', fn() => Arenas::detail($pdo, 41)); // pending fixture
}
function test_search_row_shape_and_free_slots() {
    $pdo = resetDb(); $now = now('2026-12-01T09:00:00');
    $rows = array_column(Arenas::search($pdo, ['date'=>'2026-12-01'], $now), null, 'id');
    $a = $rows[1];
    assertEq('Backyard Football Club & Academy (Sitara Villas)', $a['name']); assertEq(3500, $a['min_price']);
    assertTrue(is_array($a['facilities'])); assertEq('Faisalabad', $a['city']);
    assertEq(38, $a['free_slots']); // 2 courts x 19 hours (10 to 29)
    $pdo->exec("INSERT INTO blocked_slots (court_id, slot_date, hour) VALUES (1, '2026-12-01', 20)");
    $rows = array_column(Arenas::search($pdo, ['date'=>'2026-12-01'], $now), null, 'id');
    assertEq(37, $rows[1]['free_slots']);
}
function test_search_ignores_inactive_city_and_bad_date() {
    $pdo = resetDb(); $now = now('2026-12-01T09:00:00');
    assertApiCode('bad_date', fn() => Arenas::search($pdo, ['date'=>'2026-12-20'], $now));
    $pdo->exec("INSERT INTO areas (id, city_id, name) VALUES (900, 2, 'Gulberg')");
    $pdo->exec("INSERT INTO arenas (id, owner_id, area_id, name, open_hour, close_hour, status) VALUES (900, 2, 900, 'Lahore Arena', 10, 26, 'approved')");
    $pdo->exec("INSERT INTO courts (arena_id, name, base_price) VALUES (900, 'C1', 3000)");
    assertEq(0, count(Arenas::search($pdo, ['date'=>'2026-12-01','city_id'=>2], $now))); // Lahore active=0
    assertEq(40, count(Arenas::search($pdo, ['date'=>'2026-12-01'], $now)));
}
function test_detail_has_courts_and_photos() {
    $pdo = resetDb();
    $d = Arenas::detail($pdo, 1);
    assertEq(1, $d['id']); assertTrue(count($d['courts']) >= 2); assertTrue(is_array($d['photos']));
    assertTrue(is_array($d['facilities']));
}
function test_areas_lists_active_city_and_window() {
    $pdo = resetDb(); $now = now('2026-12-01T09:00:00');
    $pdo->exec("INSERT INTO areas (id, city_id, name) VALUES (900, 2, 'Gulberg')");
    $r = Arenas::areas($pdo, $now);
    assertEq(13, count($r['areas'])); // Faisalabad only, Lahore is inactive
    assertEq(['id'=>1,'name'=>'Canal Expressway','arena_count'=>6,'min_price'=>3500], $r['areas'][array_search('Canal Expressway', array_column($r['areas'], 'name'))]); // 1 futsal and 5 padel venues, cheapest is the Rs 3500 futsal pitch
    assertEq(Slots::window($now), $r['dates']); assertEq('2026-12-01', $r['dates'][0]);
}
function test_areas_have_counts_and_min_price() {
    $r = Arenas::areas(resetDb(), now('2026-12-01T10:00:00'));
    $total = array_sum(array_column($r['areas'], 'arena_count'));
    assertEq(40, $total); // pending fixture not counted
    foreach ($r['areas'] as $a) if ($a['arena_count'] === 0) assertEq(null, $a['min_price']);
    assertEq(7, count($r['dates']));
}
function test_search_sort_orders() {
    $pdo = resetDb(); $now = now('2026-12-01T10:00:00'); $d = '2026-12-01';
    $c = array_column(Arenas::search($pdo, ['date'=>$d,'sort'=>'cheapest'], $now), 'min_price');
    $s = $c; sort($s); assertEq($s, $c);
    $pdo->exec('UPDATE arenas SET rating_avg = 4.9, rating_count = 203 WHERE id = 3');
    $p = Arenas::search($pdo, ['date'=>$d,'sort'=>'popular'], $now);
    assertEq('Nightlife Sports Club', $p[0]['name']);           // 4.9 × 203 reviews
    $f = array_column(Arenas::search($pdo, ['date'=>$d,'sort'=>'free'], $now), 'free_slots');
    $s = $f; rsort($s); assertEq($s, $f);
}
function test_detail_includes_photos_similar_and_contact() {
    $pdo = resetDb();
    $a = Arenas::detail($pdo, 1);
    assertTrue(is_array($a['photos'])); assertTrue(strlen($a['description']) > 0);
    assertTrue($a['lat'] !== null);
    $pdo->exec('UPDATE arenas SET lat = NULL, lng = NULL WHERE id = 6');
    $six = Arenas::detail($pdo, 6);
    assertEq([], $six['photos']); assertEq(null, $six['lat']);
    assertEq(null, Arenas::detail($pdo, 2)['phone']); assertEq(null, Arenas::detail($pdo, 2)['whatsapp']); // no listed phone
    assertEq('0412696670', Arenas::detail($pdo, 5)['phone']); assertEq(null, Arenas::detail($pdo, 5)['whatsapp']); // landline
}
function test_similar_excludes_self_and_fills_by_price() {
    $pdo = resetDb();
    foreach ([1,2,3,4,5,6] as $id) {
        $s = Arenas::detail($pdo, $id)['similar'];
        assertTrue(count($s) === 3);
        assertTrue(!in_array($id, array_column($s, 'id')));
    }
}
function test_similar_min_price_follows_sport_and_ignores_unknown() {
    $pdo = resetDb();
    $first = Arenas::detail($pdo, 1)['similar'][0];       // some similar arena, priced across its (futsal) courts
    $fut = $first['min_price'];
    as_padel($pdo, $first['id'], $fut - 1);               // add a slightly cheaper padel court
    $price = function (?string $sport) use ($pdo, $first) {
        foreach (Arenas::detail($pdo, 1, $sport)['similar'] as $s) { if ($s['id'] === $first['id']) { return $s['min_price']; } }
        return null;
    };
    assertEq($fut - 1, $price(null));                     // across sports: the padel court is cheapest
    assertEq($fut - 1, $price('no-such-sport'));          // unknown slug ignored
    assertEq($fut, $price('futsal'));                     // futsal tab: futsal courts only
}
function as_padel(PDO $pdo, int $arena, int $price, int $active = 1): void {
    $pdo->prepare("INSERT INTO courts (arena_id, name, base_price, sport_id, active) VALUES (?, 'Padel 1', ?, (SELECT id FROM sports WHERE slug = 'padel'), ?)")
        ->execute([$arena, $price, $active]);
}
function test_search_by_sport_limits_price_and_hides_inactive() {
    $pdo = resetDb(); $now = now('2026-12-01T09:00:00');
    as_padel($pdo, 2, 5000);
    as_padel($pdo, 3, 4000, 0);
    $r = array_column(Arenas::search($pdo, ['date' => '2026-12-01', 'sport' => 'padel'], $now), null, 'id');
    assertEq(12, count($r)); // 11 seeded padel venues + arena 2
    assertTrue(isset($r[2]) && !isset($r[3]) && !isset($r[1]), 'only active padel courts count');
    assertEq(5000, $r[2]['min_price']);
    assertEq(['futsal', 'padel'], $r[2]['sports']);
    assertEq(16, $r[2]['free_slots']); // padel court only
}
function test_search_without_sport_lists_sports() {
    $pdo = resetDb(); $now = now('2026-12-01T09:00:00');
    as_padel($pdo, 2, 5000);
    $rows = array_column(Arenas::search($pdo, ['date' => '2026-12-01'], $now), null, 'id');
    assertEq(['futsal', 'padel'], $rows[2]['sports']);
    assertEq(['futsal'], $rows[1]['sports']);
}
function test_search_unknown_sport() {
    $pdo = resetDb(); $now = now('2026-12-01T09:00:00');
    assertApiCode('bad_request', fn() => Arenas::search($pdo, ['date' => '2026-12-01', 'sport' => 'curling'], $now));
}
function test_search_by_sport_still_hides_pending_and_banned() {
    $pdo = resetDb(); $now = now('2026-12-01T09:00:00');
    as_padel($pdo, 41, 5000); // pending arena
    assertTrue(!in_array(41, array_column(Arenas::search($pdo, ['date' => '2026-12-01', 'sport' => 'padel'], $now), 'id'), true), 'pending hidden');
    as_padel($pdo, 2, 5000);
    $pdo->exec('UPDATE users SET banned = 1 WHERE id = (SELECT owner_id FROM arenas WHERE id = 2)');
    assertEq([], Arenas::search($pdo, ['date' => '2026-12-01', 'sport' => 'padel'], $now));
}
function test_detail_has_sport_fields_and_google() {
    $pdo = resetDb();
    $pdo->exec("UPDATE arenas SET google_rating = 4.6, google_count = 47, link_url = 'https://example.com' WHERE id = 1");
    $a = Arenas::detail($pdo, 1);
    assertEq('futsal', $a['courts'][0]['sport_slug']);
    assertEq('Futsal', $a['courts'][0]['sport_name']);
    assertEq('turf', $a['courts'][0]['unit']);
    assertEq([['slug' => 'futsal', 'name' => 'Futsal', 'unit' => 'turf']], $a['sports']);
    assertEq(4.6, $a['google_rating']); assertEq(47, $a['google_count']);
    assertEq('https://example.com', $a['link_url']);
    $b = Arenas::detail($pdo, 2);
    assertEq(4.4, $b['google_rating']); assertEq(5, $b['google_count']); assertEq(null, $b['link_url']); // seed values
    $pdo->exec('UPDATE arenas SET google_rating = NULL, google_count = NULL WHERE id = 2');
    $c = Arenas::detail($pdo, 2);
    assertEq(null, $c['google_rating']); assertEq(null, $c['google_count']);
}
function test_detail_similar_prefers_shared_sport() {
    $pdo = resetDb();
    $pdo->exec("UPDATE courts SET sport_id = (SELECT id FROM sports WHERE slug = 'table-tennis') WHERE arena_id = 1");
    $ids = array_column(Arenas::detail($pdo, 1)['similar'], 'id');
    assertEq(3, count($ids));
    foreach ($ids as $id) { assertTrue(in_array($id, [27, 28, 31, 32], true), "arena $id shares table tennis"); } // sport overlap beats area/price
}
