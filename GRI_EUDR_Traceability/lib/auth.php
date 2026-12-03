<?php
/**
 * Login against the user master (CommonData.dbo.AccessUserMaster: user id / e-mail + PIN),
 * platform roles from <prefix>UserAccess, PHP session, CSRF token, lock-out, audit of every step.
 *
 * Roles:  viewer = run traces and view          user = + generate reports / exports
 *         admin  = + admin panel (users, audit log, report register, system)
 */
final class AuthError extends RuntimeException
{
    public $status;
    public function __construct(string $msg, int $status = 401) { parent::__construct($msg); $this->status = $status; }
}

final class Auth
{
    const RANK = ['viewer' => 1, 'user' => 2, 'admin' => 3];

    private $cfg;
    private $a;
    private $store = null;

    public function __construct(array $cfg) { $this->cfg = $cfg; $this->a = $cfg['auth']; }

    public function enabled(): bool { return !empty($this->a['enabled']); }

    public function store(): Store
    {
        if ($this->store === null) $this->store = Store::get($this->cfg);
        return $this->store;
    }

    public function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) return;
        $path = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/';
        session_name($this->a['session_name']);
        session_set_cookie_params([
            'lifetime' => 0, 'path' => $path, 'httponly' => true, 'samesite' => 'Lax',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        ]);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_start();
    }

    private function admins(): array
    {
        $list = array_map('strtolower', $this->a['admins']);
        if ($this->enabled() && $this->store()->isDemo()) $list[] = 'demo.admin';
        return $list;
    }

    /** Role for a master user: bootstrap admin, else the access table, else open access, else null. */
    private function roleFor(array $m): ?string
    {
        if (array_intersect($this->admins(), array_merge([$m['key'], $m['email']], $m['logins'] ?? []))) return 'admin';
        $acc = $this->store()->access($m['key']);
        if ($acc) return (int)$acc['active'] === 1 && isset(self::RANK[$acc['role']]) ? $acc['role'] : null;
        return !empty($this->a['open_access']) ? $this->a['default_role'] : null;
    }

    /** Current user or null. Applies the idle time-out and re-checks the role every minute. */
    public function user(): ?array
    {
        if (!$this->enabled()) return ['key' => 'local', 'name' => 'Local (login disabled)', 'email' => '', 'role' => 'admin'];
        $this->start();
        $u = $_SESSION['user'] ?? null;
        if (!$u) return null;
        $now = time();
        if ($now - (int)($_SESSION['seen'] ?? 0) > $this->a['idle_minutes'] * 60) {
            $this->store()->audit($u, 'SESSION_EXPIRED', $u['key']);
            $this->destroy();
            return null;
        }
        if ($now - (int)($_SESSION['checked'] ?? 0) > 60) {
            $role = $this->roleFor($u);
            if ($role === null) {
                $this->store()->audit($u, 'ACCESS_REVOKED_SESSION', $u['key'], [], 'DENIED');
                $this->destroy();
                return null;
            }
            $u['role'] = $_SESSION['user']['role'] = $role;
            $_SESSION['checked'] = $now;
        }
        $_SESSION['seen'] = $now;
        return $u;
    }

    public function csrf(): string
    {
        if (!$this->enabled()) return '';
        $this->start();
        if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
        return $_SESSION['csrf'];
    }

    public function checkCsrf(): void
    {
        if (!$this->enabled()) return;
        $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (empty($_SESSION['csrf']) || !is_string($sent) || !hash_equals($_SESSION['csrf'], $sent)) {
            throw new AuthError('Session token missing or expired - reload the page.', 403);
        }
    }

    public function can(array $user, string $role): bool
    {
        return (self::RANK[$user['role']] ?? 0) >= self::RANK[$role];
    }

    /** Audit: best effort when login is disabled, mandatory (throws) when it is enabled. */
    public function audit(?array $user, string $action, string $target = '', array $detail = [], string $result = 'OK'): void
    {
        if ($this->enabled()) { $this->store()->audit($user, $action, $target, $detail, $result); return; }
        try { $this->store()->audit($user, $action, $target, $detail, $result); } catch (Throwable $e) { /* no store in local mode */ }
    }

    private static function pinMatches(string $stored, string $pin, string $mode): bool
    {
        $stored = trim($stored);
        if ($stored === '' || $pin === '') return false;
        if ($mode === 'auto') {
            if (strlen($stored) >= 55 && $stored[0] === '$') $mode = 'password_hash';
            elseif (preg_match('/^[0-9a-f]{64}$/i', $stored)) $mode = 'sha256';
            elseif (preg_match('/^[0-9a-f]{32}$/i', $stored)) $mode = 'md5';
            else $mode = 'plain';
        }
        switch ($mode) {
            case 'password_hash': return password_verify($pin, $stored);
            case 'sha256':        return hash_equals(strtolower($stored), hash('sha256', $pin));
            case 'md5':           return hash_equals(strtolower($stored), md5($pin));
            default:              return hash_equals($stored, $pin);
        }
    }

    public function login(string $login, string $pin): array
    {
        $this->start();
        $login = strtolower(trim($login));
        $anon = ['key' => $login, 'name' => '', 'role' => ''];
        if ($login === '' || $pin === '' || strlen($login) > 200 || strlen($pin) > 100) throw new AuthError('Enter your user ID and PIN.', 400);
        $st = $this->store();
        $since = gmdate('Y-m-d H:i:s', time() - $this->a['lock_minutes'] * 60);
        if ($st->failedLogins($login, $since) >= $this->a['max_fails']
            || $st->failedLogins($_SERVER['REMOTE_ADDR'] ?? '', $since, true) >= $this->a['max_fails'] * 4) {
            $st->audit($anon, 'LOGIN_BLOCKED', $login, ['reason' => 'too many failed attempts'], 'DENIED');
            throw new AuthError("Too many failed attempts. Try again in {$this->a['lock_minutes']} minutes.", 429);
        }
        $hit = null;
        foreach ($st->findMasterUsers($login) as $m) {
            if (self::pinMatches($m['pin'], $pin, $this->a['pin_hash'])) { $hit = $m; break; }
        }
        if ($hit === null) {
            $st->audit($anon, 'LOGIN_FAIL', $login, ['reason' => 'unknown user or wrong PIN'], 'FAIL');
            throw new AuthError('Invalid user ID or PIN.');
        }
        unset($hit['pin']);
        if (!$hit['active']) {
            $st->audit($hit + ['role' => ''], 'LOGIN_DENIED', $login, ['reason' => 'user inactive in user master'], 'DENIED');
            throw new AuthError('Your user account is inactive.', 403);
        }
        $role = $this->roleFor($hit);
        if ($role === null) {
            $st->audit($hit + ['role' => ''], 'LOGIN_DENIED', $login, ['reason' => 'no access to the EUDR platform'], 'DENIED');
            throw new AuthError('You do not have access to the EUDR platform. Ask a platform admin to grant it.', 403);
        }
        session_regenerate_id(true);
        $u = ['key' => $hit['key'], 'name' => $hit['name'], 'email' => $hit['email'], 'role' => $role, 'logins' => $hit['logins']];
        $_SESSION = ['user' => $u, 'seen' => time(), 'checked' => time(), 'csrf' => bin2hex(random_bytes(16))];
        $st->audit($u, 'LOGIN_OK', $login);
        return $u;
    }

    public function logout(): void
    {
        $this->start();
        if (!empty($_SESSION['user'])) $this->store()->audit($_SESSION['user'], 'LOGOUT', $_SESSION['user']['key']);
        $this->destroy();
    }

    private function destroy(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'httponly' => true, 'samesite' => 'Lax', 'secure' => $p['secure']]);
            session_destroy();
        }
    }
}
