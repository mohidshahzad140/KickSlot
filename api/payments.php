<?php
require __DIR__ . '/../src/bootstrap.php';

Api::run(function () {
    $pdo = DB::connect();
    $user = Auth::requireRole($pdo, 'player');
    $now = new DateTimeImmutable('now');
    $gateway = Payments::defaultGateway();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    // MOCK ONLY (info, sign): these exist because pay-mock.html stands in for the gateway's own hosted page.
    // A real gateway (JazzCash) shows its own page and signs its own callback; these two actions would be removed.
    if ($method !== 'POST') {
        if (Api::param('action', true) !== 'info') {
            throw new ApiError('not_found', 'Unknown action', 404);
        }
        return Payments::ownInitiated($pdo, $user['id'], (string)Api::param('ref', true));
    }

    Api::requirePost();
    $b = Api::body();
    $action = $_GET['action'] ?? ($b['action'] ?? '');
    switch ($action) {
        case 'begin':
            $id = $b['booking_id'] ?? null;
            if (!is_int($id)) {
                throw new ApiError('bad_request', 'booking_id is required');
            }
            return ['redirect' => Payments::begin($pdo, $gateway, $user['id'], $id, $now)];
        case 'sign':
            // MOCK ONLY: signs a result for the player's own initiated payment so the mock page can post it back.
            if (!$gateway instanceof Payments\MockGateway) {
                throw new ApiError('not_found', 'Unknown action', 404);
            }
            $ref = $b['ref'] ?? null;
            $result = $b['result'] ?? null;
            if (!is_string($ref) || !in_array($result, ['success', 'fail'], true)) {
                throw new ApiError('bad_request', 'ref and result (success|fail) are required');
            }
            Payments::ownInitiated($pdo, $user['id'], $ref);
            return ['sig' => $gateway->sign($ref, $result)];
        case 'complete':
            return Payments::complete($pdo, $gateway, $b, $now);
        default:
            throw new ApiError('not_found', 'Unknown action', 404);
    }
});
