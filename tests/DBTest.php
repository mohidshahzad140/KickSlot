<?php
function test_db_connects() {
    $pdo = DB::connect(true);
    assertEq('1', (string)$pdo->query('SELECT 1')->fetchColumn());
}

function test_run_sql_throws_on_bad_second_statement() {
    $pdo = DB::connect(true);
    assertThrows(PDOException::class, function () use ($pdo) {
        runSql($pdo, "SELECT 1; SELECT * FROM no_such_table;");
    });
}

function test_run_sql_handles_comments() {
    $pdo = DB::connect(true);
    runSql($pdo, "-- header; note\nSELECT 1; /* a;b */ SELECT 2;\n-- end\n");
    assertTrue(true);
}
