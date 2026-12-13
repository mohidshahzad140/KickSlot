<?php
require __DIR__ . '/../src/bootstrap.php';

Api::run(function () {
    $pdo = DB::connect();
    $user = Auth::requireRole($pdo);
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        if ((string)($_GET['action'] ?? '') === 'notifications') {
            return Notify::list($pdo, $user['id']);
        }
        throw new ApiError('not_found', 'Unknown action', 404);
    }
    Api::requirePost();
    $b = Api::body();
    if ((string)($_GET['action'] ?? ($b['action'] ?? '')) === 'read_all') {
        Notify::readAll($pdo, $user['id']);
        return ['read' => true];
    }
    throw new ApiError('not_found', 'Unknown action', 404);
});
