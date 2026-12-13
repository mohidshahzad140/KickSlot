<?php
/**
 * "Continue with Google / DoMailit" (OAuth 2.0 + OpenID Connect, authorization code flow with PKCE).
 * 1. start(): send the person to the provider with a random state we remember in the session.
 * 2. callback(): check the state, swap the one-time code for a token, read the profile.
 * 3. resolve(): known account -> log in; new person -> ask for phone and account type on the login page.
 */
class SignIn {
    public const PROVIDERS = [
        'google' => [
            'name' => 'Google',
            'authorize' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token' => 'https://oauth2.googleapis.com/token',
            'userinfo' => 'https://openidconnect.googleapis.com/v1/userinfo',
        ],
        'domailit' => [
            'name' => 'DoMailit',
            'authorize' => 'https://domailit.com/oauth/authorize',
            'token' => 'https://domailit.com/oauth/token',
            'userinfo' => 'https://domailit.com/oauth/userinfo',
        ],
    ];
    private const PENDING_SECS = 900;

    /** Providers that have both a client id and a secret in config. @return string[] */
    public static function enabled(array $cfg): array {
        return array_values(array_filter(array_keys(self::PROVIDERS),
            fn($p) => !empty($cfg['oauth'][$p]['id']) && !empty($cfg['oauth'][$p]['secret'])));
    }

    public static function redirectUri(array $cfg, string $provider): string {
        return rtrim((string)$cfg['app_url'], '/') . "/api/$provider.php";
    }

    /** Only same-folder page names, never another site. Same rule as safeNext() in login.js. */
    public static function safeNext(string $n): string {
        return preg_match('/^[a-z-]+\.html(\?[A-Za-z0-9=&%._-]*)?$/D', $n) && !str_starts_with($n, 'login.html') ? $n : '';
    }

    private static function b64(string $s): string {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    /** Remembers state and verifier in $session and returns the provider address to send the person to. */
    public static function start(array $cfg, string $provider, array &$session, string $next = ''): string {
        $state = bin2hex(random_bytes(16));
        $verifier = self::b64(random_bytes(32));
        $session['oauth'] = ['provider' => $provider, 'state' => $state, 'verifier' => $verifier, 'next' => self::safeNext($next)];
        return self::PROVIDERS[$provider]['authorize'] . '?' . http_build_query([
            'client_id' => $cfg['oauth'][$provider]['id'],
            'redirect_uri' => self::redirectUri($cfg, $provider),
            'response_type' => 'code',
            'scope' => 'openid profile email',
            'state' => $state,
            'code_challenge' => self::b64(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ]);
    }

    /** @return array{provider:string, sub:string, email:string, name:string} */
    public static function profile(array $cfg, string $provider, array $saved, string $state, string $code): array {
        if (($saved['provider'] ?? '') !== $provider || $state === '' || !hash_equals((string)($saved['state'] ?? ''), $state)) {
            throw new ApiError('bad_state', 'Sign-in expired. Try again.', 400);
        }
        $p = self::PROVIDERS[$provider];
        $t = Http::send($p['token'], [], [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => self::redirectUri($cfg, $provider),
            'client_id' => $cfg['oauth'][$provider]['id'],
            'client_secret' => $cfg['oauth'][$provider]['secret'],
            'code_verifier' => $saved['verifier'],
        ]);
        $token = $t['body']['access_token'] ?? null;
        if ($t['status'] !== 200 || !is_string($token)) {
            throw new RuntimeException("$provider token error: " . (string)($t['body']['error'] ?? $t['status']));
        }
        $u = Http::send($p['userinfo'], ['Authorization' => 'Bearer ' . $token]);
        return self::readProfile($provider, $u['body']);
    }

    /** @return array{provider:string, sub:string, email:string, name:string} */
    public static function readProfile(string $provider, array $u): array {
        $sub = (string)($u['sub'] ?? '');
        $email = strtolower(trim((string)($u['email'] ?? '')));
        if ($sub === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || filter_var($u['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN) !== true) {
            throw new ApiError('no_email', 'That account has no verified email.', 400);
        }
        $name = trim((string)($u['name'] ?? '')) ?: trim((string)($u['preferred_username'] ?? '')) ?: strstr($email, '@', true);
        return ['provider' => $provider, 'sub' => $sub, 'email' => $email, 'name' => mb_substr($name, 0, 100)];
    }

    /**
     * 'login': this Google/DoMailit account is already connected.
     * 'link':  a KickSlot account has this email but is not connected. We never checked that email at sign-up, so the
     *          person must log in with the password once; otherwise a stranger could pre-register someone's email.
     * 'new':   nobody has this email yet.
     * @return array{status:string, user_id?:int}
     */
    public static function resolve(PDO $pdo, array $profile): array {
        $st = $pdo->prepare('SELECT u.id, u.banned FROM user_identities i JOIN users u ON u.id = i.user_id WHERE i.provider = ? AND i.sub = ?');
        $st->execute([$profile['provider'], $profile['sub']]);
        if ($r = $st->fetch()) {
            if ((int)$r['banned'] === 1) {
                throw new ApiError('banned', 'This account is banned', 403);
            }
            return ['status' => 'login', 'user_id' => (int)$r['id']];
        }
        $st = $pdo->prepare('SELECT id FROM users WHERE email = ?');
        $st->execute([$profile['email']]);
        return ['status' => $st->fetch() ? 'link' : 'new'];
    }

    public static function link(PDO $pdo, int $userId, array $profile): void {
        $pdo->prepare('INSERT IGNORE INTO user_identities (provider, sub, user_id) VALUES (?, ?, ?)')
            ->execute([$profile['provider'], $profile['sub'], $userId]);
    }

    /** The sign-in waiting for a phone number or a password, or null when there is none or it is too old. */
    public static function pending(array $session, int $now): ?array {
        $p = $session['signin'] ?? null;
        return is_array($p) && $now - (int)$p['at'] <= self::PENDING_SECS ? $p : null;
    }

    /** Creates the account. It gets a random password nobody knows, so only the provider can open it. */
    public static function finish(PDO $pdo, array $pending, string $phone, string $role): array {
        $pdo->beginTransaction();
        try {
            $u = (new Auth($pdo))->register($pending['name'], $pending['email'], $phone, bin2hex(random_bytes(24)), $role);
            self::link($pdo, $u['id'], $pending);
            $pdo->commit();
            return $u;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Entry point of api/google.php and api/domailit.php: both the button link and the provider's way back. */
    public static function handle(string $provider): void {
        $cfg = require __DIR__ . '/../config/config.php';
        $go = function (string $to): void { header('Location: ' . $to, true, 302); };
        $login = '../public/login.html';
        Api::startSession();
        header('Cache-Control: no-store');
        if (!in_array($provider, self::enabled($cfg), true)) {
            $go("$login?signin=off");
            return;
        }
        $get = fn(string $k): string => is_string($_GET[$k] ?? null) ? $_GET[$k] : '';
        if ($get('code') === '' && $get('error') === '') {
            $go(self::start($cfg, $provider, $_SESSION, $get('next')));
            return;
        }
        $saved = $_SESSION['oauth'] ?? [];
        unset($_SESSION['oauth']);
        if ($get('error') !== '') {
            $go("$login?signin=cancelled");
            return;
        }
        try {
            $profile = self::profile($cfg, $provider, $saved, $get('state'), $get('code'));
            $pdo = DB::connect();
            $r = self::resolve($pdo, $profile);
            $next = (string)($saved['next'] ?? '');
            if ($r['status'] === 'login') {
                session_regenerate_id(true);
                unset($_SESSION['csrf'], $_SESSION['signin']);
                $_SESSION['uid'] = $r['user_id'];
                $role = (new Auth($pdo))->user($r['user_id'])['role'];
                $go('../public/' . ($role === 'owner' ? 'owner.html' : ($role === 'admin' ? 'admin.html' : ($next ?: 'index.html'))));
                return;
            }
            $_SESSION['signin'] = $profile + ['status' => $r['status'], 'at' => time()];
            $go("$login?signin=" . $r['status'] . ($next !== '' ? '&next=' . rawurlencode($next) : ''));
        } catch (ApiError $e) {
            $go("$login?signin=" . $e->errorCode);
        } catch (Throwable $e) {
            error_log((string)$e);
            $go("$login?signin=failed");
        }
    }
}
