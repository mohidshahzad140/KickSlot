<?php
require __DIR__ . '/../src/bootstrap.php';

Api::run(function () {
    $pdo = DB::connect();
    if (array_key_exists('areas', $_GET)) {
        return Arenas::areas($pdo, new DateTimeImmutable('now'));
    }
    if (array_key_exists('sports', $_GET)) {
        return ['sports' => Sports::live($pdo)];
    }
    if (array_key_exists('id', $_GET)) {
        return ['arena' => Arenas::detail($pdo, (int)Api::param('id', true, true), Api::param('sport'))];
    }
    $f = [];
    foreach (['city_id', 'area_id', 'max_price'] as $k) {
        $v = Api::param($k, false, true);
        if ($v !== null) {
            $f[$k] = $v;
        }
    }
    foreach (['date', 'facility', 'sport'] as $k) {
        $v = Api::param($k);
        if ($v !== null) {
            $f[$k] = $v;
        }
    }
    $sort = Api::param('sort');
    if ($sort !== null) {
        if (!in_array($sort, ['popular', 'cheapest', 'free'], true)) {
            throw new ApiError('bad_request', 'sort must be popular, cheapest or free', 400);
        }
        $f['sort'] = $sort;
    }
    $now = new DateTimeImmutable('now');
    return ['arenas' => Arenas::search($pdo, $f, $now), 'window' => Slots::window($now)];
});
