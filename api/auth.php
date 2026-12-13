<?php
require __DIR__ . '/../src/bootstrap.php';

Api::run(function () {
    $action = $_GET['action'] ?? '';
    $auth = new Auth(DB::connect());
    switch ($action) {
        case 'me':
            $id = Auth::currentId();
            return ['user' => $id ? $auth->user($id) : null, 'csrf' => Api::csrf()];
        case 'signin':
            // What the login page needs: which buttons to show, and the sign-in waiting to be finished (if any).
            $p = SignIn::pending($_SESSION, time());
            return ['providers' => SignIn::enabled(require __DIR__ . '/../config/config.php'),
                'pending' => $p ? ['status' => $p['status'], 'provider' => SignIn::PROVIDERS[$p['provider']]['name'], 'email' => $p['email'], 'name' => $p['name']] : null];
        case 'finish':
            Api::requirePost();
            $b = Api::body();
            $p = SignIn::pending($_SESSION, time());
            if (!$p || $p['status'] !== 'new') {
                throw new ApiError('signin_expired', 'That took too long. Press the sign-in button again.', 400);
            }
            $u = SignIn::finish(DB::connect(), $p, (string)($b['phone'] ?? ''), (string)($b['role'] ?? 'player'));
            session_regenerate_id(true);
            unset($_SESSION['csrf'], $_SESSION['signin']);
            $_SESSION['uid'] = $u['id'];
            return ['user' => $u, 'csrf' => Api::csrf()];
        case 'register':
            Api::requirePost();
            $b = Api::body();
            $u = $auth->register((string)($b['name'] ?? ''), (string)($b['email'] ?? ''),
                (string)($b['phone'] ?? ''), (string)($b['password'] ?? ''), (string)($b['role'] ?? 'player'));
            session_regenerate_id(true);
            unset($_SESSION['csrf']);
            $_SESSION['uid'] = $u['id'];
            return ['user' => $u, 'csrf' => Api::csrf()];
        case 'login':
            Api::requirePost();
            $b = Api::body();
            $u = $auth->login((string)($b['email'] ?? ''), (string)($b['password'] ?? ''));
            // Came here from "Continue with ..." with the same email: the password proves it's theirs, so connect the two.
            $p = SignIn::pending($_SESSION, time());
            if ($p && $p['status'] === 'link' && $p['email'] === $u['email']) {
                SignIn::link(DB::connect(), $u['id'], $p);
            }
            unset($_SESSION['signin']);
            session_regenerate_id(true);
            unset($_SESSION['csrf']);
            $_SESSION['uid'] = $u['id'];
            return ['user' => $u, 'csrf' => Api::csrf()];
        case 'logout':
            Api::requirePost();
            $_SESSION = [];
            session_regenerate_id(true);
            return ['user' => null, 'csrf' => Api::csrf()];
        default:
            throw new ApiError('not_found', 'Unknown action', 404);
    }
});
