<?php
function test_sports_seeded_in_order() {
    $pdo = resetDb(); $s = Sports::all($pdo);
    assertEq(['futsal','padel','cricket','badminton','table-tennis','snooker'], array_column($s, 'slug'));
    assertEq('table', $s[5]['unit']);
}
function test_court_sport_defaults_to_futsal() {
    $pdo = resetDb();
    $pdo->exec("INSERT INTO courts (arena_id, name, base_price) VALUES (1, 'Default sport', 3000)");
    assertEq(1, (int)$pdo->query('SELECT sport_id FROM courts WHERE id = ' . $pdo->lastInsertId())->fetchColumn());
}
function test_live_skips_sport_without_live_court() {
    $pdo = resetDb();
    assertEq(['futsal', 'padel', 'cricket', 'badminton', 'table-tennis', 'snooker'], array_column(Sports::live($pdo), 'slug'));
    $pdo->exec("UPDATE courts SET active = 0 WHERE sport_id = (SELECT id FROM sports WHERE slug = 'snooker')");
    assertEq(['futsal', 'padel', 'cricket', 'badminton', 'table-tennis'], array_column(Sports::live($pdo), 'slug'));
    $pdo->exec("UPDATE arenas SET status = 'pending' WHERE id IN (SELECT arena_id FROM courts WHERE sport_id = 5)");
    assertEq(['futsal', 'padel', 'cricket', 'badminton'], array_column(Sports::live($pdo), 'slug'));
}
function test_default_court_name_counts_per_sport() {
    $pdo = resetDb();
    assertEq('Table 1', Sports::defaultCourtName($pdo, 1, 6));
    assertEq('Turf 3', Sports::defaultCourtName($pdo, 1, 1)); // seed arena 1 has 2 futsal courts
    assertEq('Court 4', Sports::defaultCourtName($pdo, 27, 4)); // Al-Fatah has 3 badminton courts
    assertEq('Table 4', Sports::defaultCourtName($pdo, 27, 5)); // and 3 table tennis tables
    assertEq('Net 2', Sports::defaultCourtName($pdo, 4, 3)); // Let’s Play has 1 cricket net next to its futsal turf
}
function test_default_court_name_skips_soft_deleted_numbers() {
    $pdo = resetDb();
    // seed arena 1 has Turf 1 and Turf 2; hide Turf 1, the next default must not repeat Turf 2
    $pdo->exec("UPDATE courts SET active = 0 WHERE arena_id = 1 AND sport_id = 1 AND name = 'Turf 1'");
    assertEq('Turf 3', Sports::defaultCourtName($pdo, 1, 1));
    // hiding the highest keeps its number reserved too
    $pdo->exec("UPDATE courts SET active = 0 WHERE arena_id = 1 AND sport_id = 1");
    assertEq('Turf 3', Sports::defaultCourtName($pdo, 1, 1));
    // custom names fall back to the active count
    $pdo->exec("UPDATE courts SET name = 'Centre', active = 1 WHERE arena_id = 1 AND sport_id = 1");
    assertEq('Turf 3', Sports::defaultCourtName($pdo, 1, 1));
}
function test_by_slug() {
    $pdo = resetDb();
    assertEq(2, Sports::bySlug($pdo, 'padel')['id']);
    assertEq(null, Sports::bySlug($pdo, 'nope'));
}
