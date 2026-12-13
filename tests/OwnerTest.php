<?php
function owner_court(array $o = []): array {
    return array_merge(['name' => 'Court A', 'sport_id' => 1, 'base_price' => 3000, 'peak_price' => null, 'peak_start' => null, 'peak_end' => null], $o);
}
function owner_input(array $o = []): array {
    return array_merge([
        'name' => 'New Turf', 'area_id' => 1, 'address' => 'Block B', 'map_url' => 'https://maps.example.com/x',
        'phone' => '03001234567', 'whatsapp' => '03001234568', 'description' => 'Nice pitch',
        'lat' => 31.42, 'lng' => 73.08, 'facilities' => ['Floodlights', 'Cafe'],
        'open_hour' => 10, 'close_hour' => 26, 'courts' => [owner_court(), owner_court(['name' => 'Court B'])],
    ], $o);
}
function owner_arena_count(PDO $pdo): int { return (int)$pdo->query('SELECT COUNT(*) FROM arenas')->fetchColumn(); }

function test_create_arena_with_courts_is_pending() {
    $pdo = resetDb();
    $id = Owner::saveArena($pdo, 2, owner_input());
    $a = Owner::arenaFor($pdo, 2, $id);
    assertEq('pending', $a['status']);
    assertEq(2, count($a['courts']));
    assertEq('Floodlights,Cafe', $a['facilities']);
    assertEq('Canal Expressway', $a['area']);
    assertEq([], $a['photos']);
    foreach (Arenas::search($pdo, ['date' => '2026-12-01'], now('2026-12-01T10:00:00')) as $r) {
        assertTrue($r['id'] !== $id, 'pending arena must not be searchable');
    }
}

function test_create_without_courts_fails() {
    $pdo = resetDb();
    $before = owner_arena_count($pdo);
    assertApiCode('bad_request', fn() => Owner::saveArena($pdo, 2, owner_input(['courts' => []])));
    assertEq($before, owner_arena_count($pdo));
    // a bad court rolls the whole thing back
    assertApiCode('bad_request', fn() => Owner::saveArena($pdo, 2, owner_input(['courts' => [owner_court(['base_price' => 99])]])));
    assertEq($before, owner_arena_count($pdo));
}

function test_validation_rejects_bad_input() {
    $pdo = resetDb();
    $bad = [
        'name short' => ['name' => 'ab'], 'name long' => ['name' => str_repeat('x', 121)],
        'area missing' => ['area_id' => 999],
        'area inactive city' => ['area_id' => 900],
        'phone' => ['phone' => '3001234567'], 'whatsapp' => ['whatsapp' => '12345'],
        'map js' => ['map_url' => 'javascript:alert(1)'], 'map long' => ['map_url' => 'https://x.com/' . str_repeat('a', 500)],
        'lat only' => ['lat' => 31.4, 'lng' => null], 'lat range' => ['lat' => 10, 'lng' => 73.0],
        'lng range' => ['lat' => 31.0, 'lng' => 90.0],
        'open 24' => ['open_hour' => 24, 'close_hour' => 26], 'open str' => ['open_hour' => 'x'],
        'close 31' => ['open_hour' => 10, 'close_hour' => 31], 'close <= open' => ['open_hour' => 10, 'close_hour' => 10],
        'close > open+24' => ['open_hour' => 2, 'close_hour' => 27],
        'desc long' => ['description' => str_repeat('d', 1001)],
        'facility' => ['facilities' => ['Pool']], 'facilities not array' => ['facilities' => 'Cafe'],
        'address long' => ['address' => str_repeat('a', 256)],
    ];
    $pdo->exec("INSERT INTO areas (id, city_id, name) VALUES (900, 2, 'Gulberg')");
    $before = owner_arena_count($pdo);
    foreach ($bad as $label => $patch) {
        try {
            Owner::saveArena($pdo, 2, owner_input($patch));
            throw new AssertionFailure("accepted: $label");
        } catch (ApiError $e) {
            assertEq('bad_request', $e->errorCode, $label);
        }
    }
    assertEq($before, owner_arena_count($pdo));
    // boundaries that must pass
    Owner::saveArena($pdo, 2, owner_input(['open_hour' => 6, 'close_hour' => 30, 'whatsapp' => null, 'map_url' => null, 'lat' => null, 'lng' => null]));
    Owner::saveArena($pdo, 2, owner_input(['name' => '  Trim Me  ']));
}

function test_edit_rejected_goes_pending() {
    $pdo = resetDb();
    $pdo->exec("UPDATE arenas SET status='rejected', reject_reason='Photos missing' WHERE id=41");
    Owner::saveArena($pdo, 2, owner_input(['name' => 'Pending Pitch 2']), 41);
    $a = Owner::arenaFor($pdo, 2, 41);
    assertEq('pending', $a['status']);
    assertEq(null, $a['reject_reason']);
    assertEq('Pending Pitch 2', $a['name']);
    assertEq(1, count($a['courts'])); // update ignores courts
}

function test_edit_pending_stays_pending() {
    $pdo = resetDb();
    Owner::saveArena($pdo, 2, owner_input(), 41);
    assertEq('pending', Owner::arenaFor($pdo, 2, 41)['status']);
}

function test_edit_approved_stays_approved() {
    $pdo = resetDb();
    Owner::saveArena($pdo, 2, owner_input(['name' => 'Renamed Den']), 1);
    assertEq('approved', Owner::arenaFor($pdo, 2, 1)['status']);
    assertEq('Renamed Den', Arenas::detail($pdo, 1)['name']);
    assertEq(2, count(Owner::arenaFor($pdo, 2, 1)['courts']));
}

function test_other_owner_forbidden() {
    $pdo = resetDb();
    assertApiCode('forbidden', fn() => Owner::arenaFor($pdo, 5, 1));
    assertApiCode('forbidden', fn() => Owner::saveArena($pdo, 5, owner_input(['name' => 'Hijack']), 1));
    assertApiCode('forbidden', fn() => Owner::requireArena($pdo, 5, 9999));
    assertEq('Backyard Football Club & Academy (Sitara Villas)', $pdo->query('SELECT name FROM arenas WHERE id=1')->fetchColumn());
    $mine = Owner::arenasFor($pdo, 5);
    assertEq(1, count($mine));
    assertEq(24, $mine[0]['id']); // SA Cricket Arena
    assertEq('Sargodha Road', $mine[0]['area']);
    assertEq(array_values(array_diff(range(1, 41), [24])), array_column(Owner::arenasFor($pdo, 2), 'id'));
}

function test_start_at_rolls_past_midnight() {
    assertEq('2026-12-02 01:00:00', Bookings::startAt('2026-12-01', 25, now('2026-12-01T10:00:00'))->format('Y-m-d H:i:s'));
}

function ow_confirm(PDO $pdo, int $id, DateTimeImmutable $now): void {
    Bookings::confirm($pdo, $id, $now);
    $pdo->exec("INSERT INTO payments (booking_id, type, amount_rs, gateway, gateway_ref, status)
        SELECT id, 'charge', pay_now_rs, 'mock', CONCAT('ow', id), 'success' FROM bookings WHERE id = $id");
}

function test_hours_edit_conflicting_with_peak_rejected() {
    $pdo = resetDb();
    // arena 1 courts peak 17-23
    assertApiCode('bad_request', fn() => Owner::saveArena($pdo, 2, owner_input(['open_hour' => 10, 'close_hour' => 20]), 1));
    assertEq(29, (int)$pdo->query('SELECT close_hour FROM arenas WHERE id=1')->fetchColumn());
    try { Owner::saveArena($pdo, 2, owner_input(['open_hour' => 10, 'close_hour' => 20]), 1); }
    catch (ApiError $e) { assertTrue(str_contains($e->getMessage(), 'Turf 1'), 'names the court'); }
    Owner::saveArena($pdo, 2, owner_input(['open_hour' => 10, 'close_hour' => 24]), 1); // peak 17-23 still fits
}

function test_save_and_edit_court() {
    $pdo = resetDb();
    $id = Owner::saveCourt($pdo, 2, 1, owner_court(['name' => 'Court 3']));
    Owner::saveCourt($pdo, 2, 1, owner_court(['name' => 'Court 3', 'base_price' => 4000]), $id);
    $a = Owner::arenaFor($pdo, 2, 1);
    assertEq(3, count($a['courts']));
    assertEq(4000, (int)$a['courts'][2]['base_price']);
    // a court id from another arena cannot be edited through this arena
    assertApiCode('forbidden', fn() => Owner::saveCourt($pdo, 2, 2, owner_court(), $id));
}

function test_peak_outside_hours_rejected() {
    $pdo = resetDb();
    $p = ['peak_price' => 5000, 'peak_start' => 8, 'peak_end' => 12];
    assertApiCode('bad_request', fn() => Owner::saveCourt($pdo, 2, 1, owner_court($p)));
    assertApiCode('bad_request', fn() => Owner::saveCourt($pdo, 2, 1, owner_court(['peak_start' => 20, 'peak_end' => 20] + $p)));
    assertApiCode('bad_request', fn() => Owner::saveCourt($pdo, 2, 1, owner_court(['peak_start' => 20, 'peak_end' => 30] + $p)));
    Owner::saveCourt($pdo, 2, 1, owner_court(['peak_start' => 18, 'peak_end' => 26] + $p));
}

function test_delete_court_with_future_booking_refused() {
    $pdo = resetDb(); $now = now('2026-12-01T09:00:00');
    $b = Bookings::create($pdo, 3, 2, '2026-12-02', [18], 'online', $now);
    ow_confirm($pdo, (int)$b['id'], $now);
    assertApiCode('court_has_bookings', fn() => Owner::deleteCourt($pdo, 2, 2, $now));
    assertEq(1, (int)$pdo->query('SELECT active FROM courts WHERE id=2')->fetchColumn());
}

function test_delete_hides_court_keeps_history() {
    $pdo = resetDb(); $now = now('2026-12-01T09:00:00');
    $b = Bookings::create($pdo, 3, 2, '2026-12-01', [10], 'online', $now);
    ow_confirm($pdo, (int)$b['id'], $now);
    $pdo->exec("UPDATE bookings SET status='completed' WHERE id=" . (int)$b['id']);
    Owner::deleteCourt($pdo, 2, 2, now('2026-12-01T20:00:00'));
    assertEq(0, (int)$pdo->query('SELECT active FROM courts WHERE id=2')->fetchColumn());
    assertEq(1, (int)$pdo->query('SELECT COUNT(*) FROM bookings WHERE court_id=2')->fetchColumn());
    assertEq(1, count(Owner::arenaFor($pdo, 2, 1)['courts']));
}

function test_cannot_delete_last_court() {
    $pdo = resetDb();
    assertApiCode('bad_state', fn() => Owner::deleteCourt($pdo, 2, 3, now('2026-12-01T09:00:00')));
}

function test_hidden_court_invisible_to_players() {
    $pdo = resetDb(); $now = now('2026-12-01T09:00:00');
    Owner::deleteCourt($pdo, 2, 2, $now);
    $pdo->exec('UPDATE courts SET base_price=9000 WHERE id=1');
    $pdo->exec('UPDATE courts SET base_price=100 WHERE id=2');
    assertEq([1], array_map('intval', array_column(Arenas::detail($pdo, 1)['courts'], 'id')));
    $min = array_column(Arenas::search($pdo, ['date' => '2026-12-01'], $now), 'min_price', 'id');
    assertEq(9000, $min[1]);
    assertEq(9000, array_column(Stats::prices($pdo), 'min_price', 'arena_id')[1]);
    $unknown = null;
    try { Slots::grid($pdo, 9999, '2026-12-02', $now); } catch (ApiError $e) { $unknown = $e->errorCode; }
    assertApiCode($unknown, fn() => Slots::grid($pdo, 2, '2026-12-02', $now));
    assertApiCode($unknown, fn() => Bookings::create($pdo, 3, 2, '2026-12-02', [18], 'online', $now));
    assertApiCode($unknown, fn() => Bookings::quoteBoth($pdo, 3, 2, '2026-12-02', [18], $now));
}

function test_settings_bounds() {
    $pdo = resetDb(); $now = now('2026-12-01T09:00:00');
    assertApiCode('bad_request', fn() => Owner::saveSettings($pdo, 2, 1, 51, 500));
    assertApiCode('bad_request', fn() => Owner::saveSettings($pdo, 2, 1, 10, 5001));
    assertApiCode('bad_request', fn() => Owner::saveSettings($pdo, 2, 1, -1, 500));
    Owner::saveSettings($pdo, 2, 1, 20, 800);
    $q = Bookings::quoteBoth($pdo, 3, 1, '2026-12-02', [10], $now);
    assertEq(2800, $q['online']['pay_now_rs']);
    assertEq(800, $q['ground']['pay_now_rs']);
}

function test_owner2_forbidden_on_courts_and_settings() {
    $pdo = resetDb(); $now = now('2026-12-01T09:00:00');
    assertApiCode('forbidden', fn() => Owner::saveCourt($pdo, 5, 1, owner_court()));
    assertApiCode('forbidden', fn() => Owner::saveCourt($pdo, 5, 1, owner_court(), 1));
    assertApiCode('forbidden', fn() => Owner::deleteCourt($pdo, 5, 1, $now));
    assertApiCode('forbidden', fn() => Owner::saveSettings($pdo, 5, 1, 10, 500));
    assertEq(1, (int)$pdo->query('SELECT active FROM courts WHERE id=1')->fetchColumn());
    assertEq(10, (int)$pdo->query('SELECT online_discount_pct FROM arenas WHERE id=1')->fetchColumn());
}

function test_court_price_bounds_and_landline_phone() {
    $pdo = resetDb();
    $c = Owner::validateCourt(['name' => 'T', 'sport_id' => 1, 'base_price' => 300], 14, 27);
    assertEq(300, $c['base_price']);
    assertApiCode('bad_request', fn() => Owner::validateCourt(['name' => 'T', 'sport_id' => 1, 'base_price' => 99], 14, 27));
    Owner::saveArena($pdo, 2, owner_input(['phone' => '0412696670']));
    assertApiCode('bad_request', fn() => Owner::saveArena($pdo, 2, owner_input(['phone' => '041269'])));
    foreach (['0212345678', '04123456789'] as $bad) {
        assertApiCode('bad_request', fn() => Owner::saveArena($pdo, 2, owner_input(['phone' => $bad])));
    }
}

function test_court_needs_sport() {
    $pdo = resetDb();
    $in = owner_court();
    unset($in['sport_id']);
    assertApiCode('bad_request', fn() => Owner::saveCourt($pdo, 2, 1, $in));
    assertApiCode('bad_request', fn() => Owner::saveCourt($pdo, 2, 1, ['sport_id' => 99] + $in));
    assertApiCode('bad_request', fn() => Owner::saveArena($pdo, 2, owner_input(['courts' => [$in]])));
}

function test_blank_name_gets_default() {
    $pdo = resetDb();
    $id = Owner::saveCourt($pdo, 2, 1, owner_court(['name' => '', 'sport_id' => 6]));
    assertEq('Table 1', $pdo->query("SELECT name FROM courts WHERE id = $id")->fetchColumn());
    assertEq(6, (int)$pdo->query("SELECT sport_id FROM courts WHERE id = $id")->fetchColumn());
    $id2 = Owner::saveCourt($pdo, 2, 1, owner_court(['name' => '', 'sport_id' => 6]));
    assertEq('Table 2', $pdo->query("SELECT name FROM courts WHERE id = $id2")->fetchColumn());
    Owner::saveCourt($pdo, 2, 1, owner_court(['name' => '', 'sport_id' => 6, 'base_price' => 900]), $id);
    assertEq('Table 1', $pdo->query("SELECT name FROM courts WHERE id = $id")->fetchColumn(), 'blank name on update keeps name');
}

function test_sport_change_refused_with_late_night_booking() {
    $pdo = resetDb();
    $pdo->exec("UPDATE bookings SET status = 'cancelled' WHERE court_id = 1");
    $pdo->exec("INSERT INTO bookings (court_id, player_id, slot_date, hours, status, total_rs, pay_now_rs, due_at_ground_rs, payment_mode, created_at)
        VALUES (1, 3, '2026-12-03', '25', 'confirmed', 3000, 0, 3000, 'ground', '2026-12-01 10:00:00')");
    $in = owner_court(['sport_id' => 2]);
    // hour 25 of 3 Dec = 4 Dec 01:00; at 3 Dec 23:00 it is still upcoming
    assertApiCode('bad_state', fn() => Owner::saveCourt($pdo, 2, 1, $in, 1, now('2026-12-03T23:00:00')));
    assertEq(1, (int)$pdo->query('SELECT sport_id FROM courts WHERE id = 1')->fetchColumn());
    Owner::saveCourt($pdo, 2, 1, $in, 1, now('2026-12-04T02:00:00'));
    assertEq(2, (int)$pdo->query('SELECT sport_id FROM courts WHERE id = 1')->fetchColumn());
}

function test_sport_change_refused_while_multi_hour_game_in_progress() {
    $pdo = resetDb();
    $pdo->exec("UPDATE bookings SET status = 'cancelled' WHERE court_id = 1");
    $pdo->exec("INSERT INTO bookings (court_id, player_id, slot_date, hours, status, total_rs, pay_now_rs, due_at_ground_rs, payment_mode, created_at)
        VALUES (1, 3, '2026-12-03', '23,24,25', 'confirmed', 9000, 0, 9000, 'ground', '2026-12-01 10:00:00')");
    // first hour started at 23:00, last hour (25) runs until 4 Dec 02:00
    assertApiCode('bad_state', fn() => Owner::saveCourt($pdo, 2, 1, owner_court(['sport_id' => 2]), 1, now('2026-12-03T23:30:00')));
    assertEq(1, (int)$pdo->query('SELECT sport_id FROM courts WHERE id = 1')->fetchColumn());
    Owner::saveCourt($pdo, 2, 1, owner_court(['sport_id' => 2]), 1, now('2026-12-04T02:00:00'));
    assertEq(2, (int)$pdo->query('SELECT sport_id FROM courts WHERE id = 1')->fetchColumn());
}

function test_arena_for_courts_carry_sport_name() {
    $pdo = resetDb();
    $names = array_column(Owner::arenaFor($pdo, 2, 4)['courts'], 'sport_name');
    sort($names);
    assertEq(['Futsal', 'Indoor cricket'], $names);
}

function test_sport_change_allowed_without_bookings() {
    $pdo = resetDb();
    $pdo->exec("UPDATE bookings SET status = 'cancelled' WHERE court_id = 1");
    Owner::saveCourt($pdo, 2, 1, owner_court(['sport_id' => 3]), 1, now('2026-12-03T12:00:00'));
    assertEq(3, (int)$pdo->query('SELECT sport_id FROM courts WHERE id = 1')->fetchColumn());
}

function test_link_url_rejects_javascript() {
    $pdo = resetDb();
    assertApiCode('bad_request', fn() => Owner::saveArena($pdo, 2, owner_input(['link_url' => 'javascript:alert(1)'])));
    assertApiCode('bad_request', fn() => Owner::saveArena($pdo, 2, owner_input(['link_url' => 'https://x.test/' . str_repeat('a', 500)])));
    $id = Owner::saveArena($pdo, 2, owner_input(['link_url' => ' https://club.example.com/a ']));
    assertEq('https://club.example.com/a', $pdo->query("SELECT link_url FROM arenas WHERE id = $id")->fetchColumn());
    Owner::saveArena($pdo, 2, owner_input(), $id);
    assertEq('https://club.example.com/a', $pdo->query("SELECT link_url FROM arenas WHERE id = $id")->fetchColumn());
    Owner::saveArena($pdo, 2, owner_input(['link_url' => '']), $id);
    assertEq(null, $pdo->query("SELECT link_url FROM arenas WHERE id = $id")->fetchColumn());
}
