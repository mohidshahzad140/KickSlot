<?php
require __DIR__ . '/../src/bootstrap.php';

Api::run(function () {
    $pdo = DB::connect();
    $user = Auth::requireRole($pdo, 'owner');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        switch ((string)($_GET['action'] ?? '')) {
            case 'arenas':
                return ['arenas' => Owner::arenasFor($pdo, $user['id']), 'sports' => Sports::all($pdo)];
            case 'dashboard':
                return OwnerStats::dashboard($pdo, $user['id'], (int)Api::param('arena', true, true), (string)(Api::param('period') ?? 'today'), new DateTimeImmutable('now'));
            case 'schedule':
                return OwnerSchedule::day($pdo, $user['id'], (int)Api::param('court', true, true), (string)Api::param('date', true), new DateTimeImmutable('now'));
            case 'bookings':
                $f = [];
                foreach (['status', 'from', 'to', 'court'] as $k) {
                    $f[$k === 'court' ? 'court_id' : $k] = Api::param($k);
                }
                return OwnerSchedule::bookings($pdo, $user['id'], (int)Api::param('arena', true, true), $f,
                    (int)(Api::param('page', false, true) ?? 1), new DateTimeImmutable('now'));
            case 'arena':
                return ['arena' => Owner::arenaFor($pdo, $user['id'], (int)Api::param('arena', true, true)), 'sports' => Sports::all($pdo)];
            default:
                throw new ApiError('not_found', 'Unknown action', 404);
        }
    }
    Api::requirePost();
    $b = Api::body();
    switch ((string)($_GET['action'] ?? ($b['action'] ?? ''))) {
        case 'save_arena':
            $arenaId = $b['arena_id'] ?? null;
            if ($arenaId !== null && !is_int($arenaId)) {
                throw new ApiError('bad_request', 'Invalid arena_id');
            }
            return ['arena_id' => Owner::saveArena($pdo, $user['id'], $b, $arenaId)];
        case 'block':
            if (!is_int($b['court_id'] ?? null) || !is_string($b['date'] ?? null) || !is_int($b['hour'] ?? null)
                || (isset($b['reason']) && !is_string($b['reason']))) {
                throw new ApiError('bad_request', 'court_id, date and hour are required');
            }
            OwnerSchedule::block($pdo, $user['id'], $b['court_id'], $b['date'], $b['hour'], $b['reason'] ?? null, new DateTimeImmutable('now'));
            return ['blocked' => true];
        case 'unblock':
            if (!is_int($b['court_id'] ?? null) || !is_string($b['date'] ?? null) || !is_int($b['hour'] ?? null)) {
                throw new ApiError('bad_request', 'court_id, date and hour are required');
            }
            OwnerSchedule::unblock($pdo, $user['id'], $b['court_id'], $b['date'], $b['hour']);
            return ['unblocked' => true];
        case 'cancel':
            if (!is_int($b['booking_id'] ?? null)) {
                throw new ApiError('bad_request', 'booking_id is required');
            }
            return OwnerSchedule::cancel($pdo, $user['id'], $b['booking_id'], new DateTimeImmutable('now'), Payments::defaultGateway());
        case 'mark':
            if (!is_int($b['booking_id'] ?? null) || !is_string($b['to'] ?? null)) {
                throw new ApiError('bad_request', 'booking_id and to are required');
            }
            OwnerSchedule::mark($pdo, $user['id'], $b['booking_id'], $b['to'], new DateTimeImmutable('now'));
            return ['marked' => $b['to']];
        case 'cash':
            if (!is_int($b['booking_id'] ?? null) || !is_bool($b['received'] ?? null)) {
                throw new ApiError('bad_request', 'booking_id and received are required');
            }
            OwnerSchedule::cash($pdo, $user['id'], $b['booking_id'], $b['received'], new DateTimeImmutable('now'));
            return ['cash_received' => $b['received']];
        case 'save_court':
            $courtId = $b['court_id'] ?? null;
            if (!is_int($b['arena_id'] ?? null) || ($courtId !== null && !is_int($courtId))) {
                throw new ApiError('bad_request', 'arena_id and court_id must be integers');
            }
            return ['court_id' => Owner::saveCourt($pdo, $user['id'], $b['arena_id'], $b, $courtId)];
        case 'delete_court':
            if (!is_int($b['court_id'] ?? null)) {
                throw new ApiError('bad_request', 'court_id is required');
            }
            Owner::deleteCourt($pdo, $user['id'], $b['court_id'], new DateTimeImmutable('now'));
            return ['deleted' => true];
        case 'settings':
            if (!is_int($b['arena_id'] ?? null) || !is_int($b['online_discount_pct'] ?? null) || !is_int($b['deposit_rs'] ?? null)) {
                throw new ApiError('bad_request', 'arena_id, online_discount_pct and deposit_rs must be integers');
            }
            Owner::saveSettings($pdo, $user['id'], $b['arena_id'], $b['online_discount_pct'], $b['deposit_rs']);
            return ['saved' => true];
        case 'upload_photo':
            // multipart: CSRF still comes from the X-CSRF-Token header (requirePost)
            if (!$_POST && !$_FILES && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
                throw new ApiError('bad_upload', 'Photo must be at most 2 MB'); // request exceeded post_max_size
            }
            $aid = $_POST['arena_id'] ?? null;
            if (!is_string($aid) || !ctype_digit($aid)) {
                throw new ApiError('bad_request', 'arena_id is required');
            }
            $f = $_FILES['photo'] ?? null;
            if (!is_array($f) || !is_string($f['tmp_name'] ?? null) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
                || !is_uploaded_file($f['tmp_name'])) {
                throw new ApiError('bad_upload', 'No valid photo was uploaded');
            }
            Owner::requireArena($pdo, $user['id'], (int)$aid);
            $ext = Photos::validate($f['tmp_name'], (int)$f['size']);
            return Photos::store($pdo, $user['id'], (int)$aid, $f['tmp_name'], $ext, __DIR__ . '/../public', 'move_uploaded_file');
        case 'delete_photo':
            if (!is_int($b['photo_id'] ?? null)) {
                throw new ApiError('bad_request', 'photo_id is required');
            }
            Photos::delete($pdo, $user['id'], $b['photo_id'], __DIR__ . '/../public');
            return ['deleted' => true];
        default:
            throw new ApiError('not_found', 'Unknown action', 404);
    }
});
