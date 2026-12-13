<?php
require __DIR__ . '/../src/bootstrap.php';

Api::run(function () {
    $pdo = DB::connect();
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        $arenaId = (int)Api::param('arena', true, true);
        $page = (int)(Api::param('page', false, true) ?? 1);
        $st = $pdo->prepare("SELECT COUNT(*) FROM arenas a WHERE a.id = ? AND " . Arenas::LIVE);
        $st->execute([$arenaId]);
        if ((int)$st->fetchColumn() !== 1) {
            throw new ApiError('not_found', 'Arena not found', 404);
        }
        return Reviews::forArena($pdo, $arenaId, $page);
    }
    $user = Auth::requireRole($pdo, 'player');
    Api::requirePost();
    $b = Api::body();
    $action = $_GET['action'] ?? ($b['action'] ?? '');
    if ($action !== 'create') {
        throw new ApiError('not_found', 'Unknown action', 404);
    }
    $id = $b['booking_id'] ?? null;
    $stars = $b['stars'] ?? null;
    $body = $b['body'] ?? null;
    if (!is_int($id) || !is_int($stars) || ($body !== null && !is_string($body))) {
        throw new ApiError('bad_request', 'booking_id and stars are required');
    }
    return ['review' => Reviews::create($pdo, $user['id'], $id, $stars, $body, new DateTimeImmutable('now'))];
});
