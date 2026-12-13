<?php
class Auth {
    private const DUMMY_HASH = '$2y$10$tetYzXpM8N2fC7rxH8pvuuCZITJVXf8XypHzkNFX73pWs.v1HslIa';

    public function __construct(private PDO $pdo) {}

    private static function pub(array $r): array {
        return ['id' => (int)$r['id'], 'name' => $r['name'], 'email' => $r['email'],
                'phone' => $r['phone'], 'role' => $r['role']];
    }

    public function register(string $name, string $email, string $phone, string $password, string $role): array {
        $name = trim($name);
        $email = strtolower(trim($email));
        $phone = trim($phone);
        if (!in_array($role, ['player', 'owner'], true)) {
            throw new ApiError('bad_role', 'Role must be player or owner', 400);
        }
        if ($name === '') {
            throw new ApiError('bad_name', 'Name is required', 400);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ApiError('bad_email', 'Invalid email address', 400);
        }
        if (strlen($password) < 8) {
            throw new ApiError('bad_password', 'Password must be at least 8 characters', 400);
        }
        if (!preg_match('/^03\d{9}$/', $phone)) {
            throw new ApiError('bad_phone', 'Phone must be a Pakistani mobile like 03001234567', 400);
        }
        $st = $this->pdo->prepare('SELECT id FROM users WHERE email = ?');
        $st->execute([$email]);
        if ($st->fetch()) {
            throw new ApiError('email_taken', 'Email already registered', 409);
        }
        try {
            $this->pdo->prepare('INSERT INTO users (name,email,phone,password_hash,role) VALUES (?,?,?,?,?)')
                ->execute([$name, $email, $phone, password_hash($password, PASSWORD_DEFAULT), $role]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                throw new ApiError('email_taken', 'Email already registered', 409);
            }
            throw $e;
        }
        return $this->user((int)$this->pdo->lastInsertId());
    }

    public function login(string $email, string $password): array {
        $st = $this->pdo->prepare('SELECT * FROM users WHERE email = ?');
        $st->execute([strtolower(trim($email))]);
        $r = $st->fetch();
        // Always run password_verify (dummy hash when no row) so timing does not reveal which emails exist.
        $hash = $r ? $r['password_hash'] : self::DUMMY_HASH;
        $ok = password_verify($password, $hash);
        if (!$r || !$ok) {
            throw new ApiError('bad_login', 'Wrong email or password', 401);
        }
        if ((int)$r['banned'] === 1) {
            throw new ApiError('banned', 'This account is banned', 403);
        }
        return self::pub($r);
    }

    public function user(int $id): ?array {
        $st = $this->pdo->prepare('SELECT id,name,email,phone,role FROM users WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch();
        return $r ? self::pub($r) : null;
    }

    public static function currentId(): ?int {
        Api::startSession();
        return isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : null;
    }

    public static function requireRole(PDO $pdo, string ...$roles): array {
        $id = self::currentId();
        if ($id === null) {
            throw new ApiError('login_required', 'Please log in', 401);
        }
        $st = $pdo->prepare('SELECT id,name,email,phone,role,banned FROM users WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch();
        if (!$r || (int)$r['banned'] === 1) {
            unset($_SESSION['uid']);
            throw new ApiError('login_required', 'Please log in', 401);
        }
        if ($roles && !in_array($r['role'], $roles, true)) {
            throw new ApiError('forbidden', 'Not allowed', 403);
        }
        unset($r['banned']);
        $r['id'] = (int)$r['id'];
        return $r;
    }
}
