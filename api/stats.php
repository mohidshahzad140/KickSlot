<?php
require __DIR__ . '/../src/bootstrap.php';

Api::run(function () {
    $pdo = DB::connect();
    return [
        'busiest' => Stats::busiestHours($pdo, new DateTimeImmutable('now')),
        'prices' => Stats::prices($pdo),
        'sport_prices' => Stats::sportPrices($pdo),
    ];
});
