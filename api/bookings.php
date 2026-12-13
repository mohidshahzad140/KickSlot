<?php
require __DIR__ . '/../src/bootstrap.php';

Api::run(function () {
    $pdo = DB::connect();
    $user = Auth::requireRole($pdo, 'player');
    $now = new DateTimeImmutable('now');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return ['bookings' => Bookings::forPlayer($pdo, $user['id'], $now)];
    }
    Api::requirePost();
    $b = Api::body();
    $action = $_GET['action'] ?? ($b['action'] ?? '');
    switch ($action) {
        case 'quote':
        case 'create':
            $courtId = $b['court_id'] ?? null;
            $date = $b['date'] ?? null;
            $hours = $b['hours'] ?? null;
            if (!is_int($courtId) || !is_string($date) || !is_array($hours)) {
                throw new ApiError('bad_request', 'court_id, date and hours are required');
            }
            $hours = Bookings::cleanHours($hours);
            if ($action === 'create') {
                $mode = $b['mode'] ?? null;
                if (!is_string($mode)) {
                    throw new ApiError('bad_request', 'mode is required');
                }
                if (is_bool($b['whatsapp'] ?? null)) {
                    WhatsApp::setOk($pdo, $user['id'], $b['whatsapp']);
                }
                $booking = Bookings::create($pdo, $user['id'], $courtId, $date, $hours, $mode, $now);
                return ['booking' => $booking];
            }
            return Bookings::quoteBoth($pdo, $user['id'], $courtId, $date, $hours, $now) + ['whatsapp' => WhatsApp::prefs($pdo, $user['id'])];
        case 'cancel':
            $id = $b['booking_id'] ?? null;
            if (!is_int($id)) {
                throw new ApiError('bad_request', 'booking_id is required');
            }
            return Bookings::cancelByPlayer($pdo, $user['id'], $id, $now, Payments::defaultGateway());
        default:
            throw new ApiError('not_found', 'Unknown action', 404);
    }
});
