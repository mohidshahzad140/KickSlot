<?php
require __DIR__ . '/../src/bootstrap.php';

Api::run(function () {
    $now = new DateTimeImmutable('now');
    $courtId = (int)Api::param('court_id', true, true);
    $date = Api::param('date') ?? Slots::window($now)[0];
    return ['slots' => Slots::grid(DB::connect(), $courtId, $date, $now, Auth::currentId())];
});
