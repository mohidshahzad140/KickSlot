<?php
class Api {
    public static function startSession(): void {
        if (session_status() === PHP_SESSION_NONE) {
            session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'path' => '/', 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
            session_start();
        }
    }

    public static function run(callable $handler): void {
        header('Content-Type: application/json; charset=utf-8');
        try {
            self::startSession();
            $data = $handler();
            echo json_encode(['ok' => true, 'data' => $data]);
        } catch (ApiError $e) {
            http_response_code($e->status);
            echo json_encode(['ok' => false, 'error' => $e->errorCode, 'message' => $e->getMessage()]);
        } catch (Throwable $e) {
            error_log((string)$e);
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => 'server_error', 'message' => 'Something went wrong']);
        }
    }

    public static function body(): array {
        $raw = file_get_contents('php://input');
        $d = json_decode($raw === false ? '' : $raw, true);
        return is_array($d) ? $d : [];
    }

    public static function csrf(): string {
        self::startSession();
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(16));
        }
        return $_SESSION['csrf'];
    }

    public static function requirePost(): void {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            throw new ApiError('method_not_allowed', 'POST required', 400);
        }
        self::startSession();
        $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        $have = $_SESSION['csrf'] ?? '';
        if ($have === '' || !hash_equals($have, (string)$sent)) {
            throw new ApiError('bad_csrf', 'Invalid CSRF token', 403);
        }
    }

    /** Required/optional scalar query param; non-scalar -> 400 bad_request. */
    public static function param(string $key, bool $required = false, bool $numeric = false): ?string {
        if (!array_key_exists($key, $_GET) || $_GET[$key] === '') {
            if ($required) {
                throw new ApiError('bad_request', "Missing $key");
            }
            return null;
        }
        $v = $_GET[$key];
        if (!is_string($v) || ($numeric && !ctype_digit($v))) {
            throw new ApiError('bad_request', "Invalid $key");
        }
        return $v;
    }
}
