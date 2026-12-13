<?php
require __DIR__ . '/../src/bootstrap.php';

Api::run(function () {
    $pdo = DB::connect();
    $admin = Auth::requireRole($pdo, 'admin');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        switch ((string)($_GET['action'] ?? '')) {
            case 'pending':
                return ['arenas' => Admin::pending($pdo)];
            case 'recent':
                return ['arenas' => Admin::recent($pdo)];
            case 'users':
                return Admin::users($pdo, (string)(Api::param('q') ?? ''), (int)(Api::param('page', false, true) ?? 1));
            case 'venues':
                return Admin::venues($pdo, (string)(Api::param('q') ?? ''), (int)(Api::param('page', false, true) ?? 1));
            case 'bookings':
                return Admin::bookings($pdo, [
                    'status' => Api::param('status'), 'from' => Api::param('from'),
                    'to' => Api::param('to'), 'arena_id' => Api::param('arena_id'),
                ], (int)(Api::param('page', false, true) ?? 1));
            case 'outbox':
                return Admin::outbox($pdo, (string)(Api::param('state') ?? 'all'), (int)(Api::param('page', false, true) ?? 1));
            case 'sports':
                return ['sports' => Admin::sports($pdo)];
            case 'reviews':
                return Admin::reviews($pdo, (int)(Api::param('page', false, true) ?? 1));
            default:
                throw new ApiError('not_found', 'Unknown action', 404);
        }
    }
    Api::requirePost();
    $b = Api::body();
    $action = (string)($_GET['action'] ?? ($b['action'] ?? ''));
    switch ($action) {
        case 'approve':
            if (!is_int($b['arena_id'] ?? null)) {
                throw new ApiError('bad_request', 'arena_id is required');
            }
            Admin::approve($pdo, $b['arena_id']);
            return ['approved' => true];
        case 'reject':
            if (!is_int($b['arena_id'] ?? null) || !is_string($b['reason'] ?? null)) {
                throw new ApiError('bad_request', 'arena_id and reason are required');
            }
            Admin::reject($pdo, $b['arena_id'], $b['reason']);
            return ['rejected' => true];
        case 'ban':
        case 'unban':
            if (!is_int($b['user_id'] ?? null)) {
                throw new ApiError('bad_request', 'user_id is required');
            }
            Admin::setBanned($pdo, $admin['id'], $b['user_id'], $action === 'ban');
            return ['ok' => true];
        case 'reset_no_shows':
            if (!is_int($b['user_id'] ?? null)) {
                throw new ApiError('bad_request', 'user_id is required');
            }
            Admin::resetNoShows($pdo, $b['user_id']);
            return ['ok' => true];
        case 'retry':
            if (!is_int($b['id'] ?? null)) {
                throw new ApiError('bad_request', 'id is required');
            }
            Admin::retry($pdo, $b['id']);
            return ['ok' => true];
        case 'hide_review':
        case 'show_review':
            if (!is_int($b['id'] ?? null)) {
                throw new ApiError('bad_request', 'id is required');
            }
            Admin::hideReview($pdo, $b['id'], $action === 'hide_review');
            return ['ok' => true];
        case 'add_sport':
            return ['id' => Admin::addSport($pdo, $b)];
        case 'rename_sport':
            if (!is_int($b['id'] ?? null) || !is_string($b['name'] ?? null)) {
                throw new ApiError('bad_request', 'id and name are required');
            }
            Admin::renameSport($pdo, $b['id'], $b['name']);
            return ['ok' => true];
        case 'set_google':
            $r = $b['google_rating'] ?? null;
            $n = $b['google_count'] ?? null;
            $r = ($r === '' || $r === null) ? null : $r;
            $n = ($n === '' || $n === null) ? null : $n;
            if (!is_int($b['arena_id'] ?? null) || ($r !== null && !is_numeric($r)) || ($n !== null && !is_int($n)
                && !(is_string($n) && preg_match('/^\d+$/', $n)))) {
                throw new ApiError('bad_request', 'arena_id, google_rating and google_count must be numbers');
            }
            $link = $b['link_url'] ?? null;
            if ($link !== null && !is_string($link)) {
                throw new ApiError('bad_request', 'link_url must be text');
            }
            Admin::setGoogle($pdo, $b['arena_id'], $r === null ? null : (float)$r, $n === null ? null : (int)$n, $link);
            return ['ok' => true];
        default:
            throw new ApiError('not_found', 'Unknown action', 404);
    }
});
