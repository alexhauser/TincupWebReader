<?php
declare(strict_types=1);

namespace Tincup\Auth;

use Tincup\App;
use Tincup\Db\Db;
use Tincup\Http\HttpException;
use Tincup\Http\Request;
use Tincup\Http\Response;

/**
 * Users, password + TOTP login, cookie sessions, CSRF, API tokens, invites and login throttling.
 */
final class AuthService
{
    public const COOKIE = 'tincup_session';
    private const REMEMBER_LIFETIME = 60 * 86400;   // sliding, "remember me"
    private const SESSION_LIFETIME = 12 * 3600;     // sliding, browser session
    private const MFA_PENDING_LIFETIME = 300;
    private const MAX_FAILS_PER_EMAIL = 5;
    private const MAX_FAILS_PER_IP = 20;
    private const THROTTLE_WINDOW = 900;
    public const MIN_PASSWORD_LENGTH = 10;

    private Db $db;

    public function __construct(private readonly App $app)
    {
        $this->db = $app->db();
    }

    // ---------------------------------------------------------------- users

    public function createUser(string $email, string $displayName, string $password, bool $isAdmin = false): int
    {
        $email = self::normalizeEmail($email);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new HttpException(422, 'invalid_email', 'Please enter a valid email address');
        }
        self::assertPasswordStrength($password);
        if ($this->db->value('SELECT id FROM users WHERE email = ?', [$email]) !== null) {
            throw new HttpException(409, 'email_taken', 'A user with this email address already exists');
        }
        return $this->db->insert('users', [
            'email' => $email,
            'display_name' => trim($displayName),
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'is_admin' => $isAdmin ? 1 : 0,
            'prefs' => '{}',
            'created_at' => time(),
        ]);
    }

    public static function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    public static function assertPasswordStrength(string $password): void
    {
        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new HttpException(422, 'weak_password', sprintf('The password must be at least %d characters long', self::MIN_PASSWORD_LENGTH));
        }
    }

    public function changePassword(int $userId, string $current, string $new, ?int $keepSessionId): void
    {
        $user = $this->db->one('SELECT * FROM users WHERE id = ?', [$userId]);
        if (!$user || !password_verify($current, $user['password_hash'])) {
            throw new HttpException(403, 'wrong_password', 'The current password is incorrect');
        }
        self::assertPasswordStrength($new);
        $this->db->update('users', ['password_hash' => password_hash($new, PASSWORD_DEFAULT)], 'id = :id', ['id' => $userId]);
        // Log out all other sessions
        $this->db->exec('DELETE FROM sessions WHERE user_id = ? AND id <> ?', [$userId, $keepSessionId ?? 0]);
    }

    // ---------------------------------------------------------------- login

    /**
     * Step 1 of login. Returns ['mfaRequired' => bool] and sets the session cookie.
     */
    public function login(Request $req, Response $res, string $email, string $password, bool $remember): array
    {
        $email = self::normalizeEmail($email);
        $this->throttle($req->ip, $email);

        $user = $this->db->one('SELECT * FROM users WHERE email = ?', [$email]);
        // Always run password_verify to keep timing similar for unknown users
        $hash = $user['password_hash'] ?? '$2y$12$KcyuTH0RxqcOgZg.utU/SuUayE5lmdOzA90ptQHKK0gGrWtzraT0q';
        $ok = password_verify($password, $hash) && $user !== null && !(int)$user['disabled'];
        $this->recordAttempt($req->ip, $email, $ok);
        if (!$ok) {
            throw new HttpException(401, 'invalid_credentials', 'Invalid email address or password');
        }
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            $this->db->update('users', ['password_hash' => password_hash($password, PASSWORD_DEFAULT)], 'id = :id', ['id' => $user['id']]);
        }
        $mfa = !empty($user['totp_secret_enc']);
        $this->createSession($req, $res, (int)$user['id'], $remember, $mfa);
        return ['mfaRequired' => $mfa];
    }

    /** Step 2 of login (TOTP code or recovery code). */
    public function completeMfa(Request $req, string $code): void
    {
        $session = $req->session;
        if ($session === null || !(int)$session['mfa_pending']) {
            throw new HttpException(400, 'no_mfa_pending', 'No pending two-factor login');
        }
        $this->throttle($req->ip, 'mfa:' . $session['user_id']);
        $user = $this->db->one('SELECT * FROM users WHERE id = ?', [$session['user_id']]);
        $ok = $user && $this->verifySecondFactor($user, $code);
        $this->recordAttempt($req->ip, 'mfa:' . $session['user_id'], $ok);
        if (!$ok) {
            throw new HttpException(401, 'invalid_code', 'Invalid authentication code');
        }
        $remember = (int)$session['remember'];
        $this->db->update('sessions', [
            'mfa_pending' => 0,
            'expires_at' => time() + ($remember ? self::REMEMBER_LIFETIME : self::SESSION_LIFETIME),
        ], 'id = :id', ['id' => $session['id']]);
    }

    private function verifySecondFactor(array $user, string $code): bool
    {
        $code = trim($code);
        $secret = $this->app->box()->decrypt($user['totp_secret_enc']);
        $step = Totp::verify($secret, $code, (int)$user['totp_last_step']);
        if ($step !== null) {
            $this->db->update('users', ['totp_last_step' => $step], 'id = :id', ['id' => $user['id']]);
            return true;
        }
        // Recovery codes (single use)
        $codes = json_decode((string)$user['recovery_codes'], true) ?: [];
        $normalized = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $code));
        foreach ($codes as $i => $hash) {
            if (hash_equals($hash, hash('sha256', $normalized))) {
                unset($codes[$i]);
                $this->db->update('users', ['recovery_codes' => json_encode(array_values($codes))], 'id = :id', ['id' => $user['id']]);
                return true;
            }
        }
        return false;
    }

    public function logout(Request $req, Response $res): void
    {
        if ($req->session) {
            $this->db->exec('DELETE FROM sessions WHERE id = ?', [$req->session['id']]);
        }
        $res->setCookie(self::COOKIE, '', 1, $this->secure());
    }

    private function throttle(string $ip, string $email): void
    {
        $since = time() - self::THROTTLE_WINDOW;
        $byEmail = (int)$this->db->value('SELECT COUNT(*) FROM login_attempts WHERE email = ? AND success = 0 AND created_at > ?', [$email, $since]);
        $byIp = (int)$this->db->value('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND success = 0 AND created_at > ?', [$ip, $since]);
        if ($byEmail >= self::MAX_FAILS_PER_EMAIL || $byIp >= self::MAX_FAILS_PER_IP) {
            throw new HttpException(429, 'too_many_attempts', 'Too many failed attempts. Please wait 15 minutes and try again.');
        }
    }

    private function recordAttempt(string $ip, string $email, bool $success): void
    {
        $this->db->insert('login_attempts', ['ip' => $ip, 'email' => $email, 'success' => $success ? 1 : 0, 'created_at' => time()]);
        if (random_int(1, 50) === 1) {
            $this->db->exec('DELETE FROM login_attempts WHERE created_at < ?', [time() - 86400]);
        }
    }

    // ---------------------------------------------------------------- sessions

    private function createSession(Request $req, Response $res, int $userId, bool $remember, bool $mfaPending): void
    {
        $token = bin2hex(random_bytes(32));
        $now = time();
        $expires = $now + ($mfaPending ? self::MFA_PENDING_LIFETIME : ($remember ? self::REMEMBER_LIFETIME : self::SESSION_LIFETIME));
        $this->db->insert('sessions', [
            'user_id' => $userId,
            'token_hash' => hash('sha256', $token),
            'csrf_token' => bin2hex(random_bytes(32)),
            'mfa_pending' => $mfaPending ? 1 : 0,
            'remember' => $remember ? 1 : 0,
            'user_agent' => $req->userAgent(),
            'ip' => $req->ip,
            'created_at' => $now,
            'last_seen' => $now,
            'expires_at' => $expires,
        ]);
        $res->setCookie(self::COOKIE, $token, $remember ? $now + self::REMEMBER_LIFETIME : 0, $this->secure());
        if (random_int(1, 20) === 1) {
            $this->db->exec('DELETE FROM sessions WHERE expires_at < ?', [$now]);
        }
    }

    /**
     * Resolves the session cookie or bearer token of a request and populates $req->user/$req->session.
     * Returns false when unauthenticated. Pending MFA sessions resolve the session but not the user.
     */
    public function authenticate(Request $req): bool
    {
        $auth = $req->header('authorization');
        if ($auth !== null && preg_match('/^Bearer\s+(\S+)$/i', $auth, $m)) {
            $row = $this->db->one('SELECT t.id AS token_id, t.scope AS token_scope, u.* FROM api_tokens t JOIN users u ON u.id = t.user_id WHERE t.token_hash = ?', [hash('sha256', $m[1])]);
            if ($row && !(int)$row['disabled']) {
                $this->db->exec('UPDATE api_tokens SET last_used = ? WHERE id = ?', [time(), $row['token_id']]);
                $req->tokenScope = (string)$row['token_scope'];
                unset($row['token_id'], $row['token_scope']);
                $req->user = $row;
                return true;
            }
            return false;
        }

        $token = $req->cookies[self::COOKIE] ?? null;
        if (!is_string($token) || !preg_match('/^[0-9a-f]{64}$/', $token)) {
            return false;
        }
        $session = $this->db->one('SELECT * FROM sessions WHERE token_hash = ?', [hash('sha256', $token)]);
        if (!$session || (int)$session['expires_at'] < time()) {
            return false;
        }
        $req->session = $session;
        if ((int)$session['mfa_pending']) {
            return false;
        }
        $user = $this->db->one('SELECT * FROM users WHERE id = ?', [$session['user_id']]);
        if (!$user || (int)$user['disabled']) {
            return false;
        }
        $req->user = $user;

        // Sliding expiration (throttled to one write per 5 minutes)
        $now = time();
        if ($now - (int)$session['last_seen'] > 300) {
            $lifetime = (int)$session['remember'] ? self::REMEMBER_LIFETIME : self::SESSION_LIFETIME;
            $this->db->update('sessions', ['last_seen' => $now, 'expires_at' => $now + $lifetime, 'ip' => $req->ip],
                'id = :id', ['id' => $session['id']]);
        }
        return true;
    }

    /** CSRF protection for cookie-authenticated state-changing requests. */
    public function checkCsrf(Request $req): void
    {
        if (in_array($req->method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return;
        }
        if ($req->session === null) {
            return; // bearer token or anonymous endpoint
        }
        $sent = $req->header('x-csrf-token') ?? '';
        if (!hash_equals((string)$req->session['csrf_token'], $sent)) {
            throw new HttpException(403, 'csrf', 'Invalid or missing CSRF token. Please reload the page.');
        }
    }

    /** Rejects cross-origin state-changing requests (defence in depth for unauthenticated endpoints). */
    public function checkOrigin(Request $req): void
    {
        if (in_array($req->method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return;
        }
        $origin = $req->header('origin');
        if ($origin === null || $origin === 'null') {
            return;
        }
        $host = $req->header('host');
        if (parse_url($origin, PHP_URL_HOST) . (parse_url($origin, PHP_URL_PORT) ? ':' . parse_url($origin, PHP_URL_PORT) : '') !== $host) {
            throw new HttpException(403, 'bad_origin', 'Cross-origin request rejected');
        }
    }

    public function listSessions(int $userId): array
    {
        return $this->db->all('SELECT id, user_agent, ip, created_at, last_seen, remember FROM sessions WHERE user_id = ? AND mfa_pending = 0 AND expires_at > ? ORDER BY last_seen DESC', [$userId, time()]);
    }

    public function revokeSession(int $userId, int $sessionId): void
    {
        $this->db->exec('DELETE FROM sessions WHERE id = ? AND user_id = ?', [$sessionId, $userId]);
    }

    private function secure(): bool
    {
        return (bool)$this->app->config('secure_cookies', true);
    }

    // ---------------------------------------------------------------- TOTP management

    /** Starts TOTP enrolment: returns a fresh secret (not yet active). */
    public function beginTotp(array $user): array
    {
        $secret = Totp::generateSecret();
        return ['secret' => $secret, 'uri' => Totp::uri($secret, $user['email'])];
    }

    /** Activates TOTP after verifying a code for the given secret. Returns recovery codes. @return string[] */
    public function enableTotp(int $userId, string $secret, string $code): array
    {
        if (!preg_match('/^[A-Z2-7]{16,64}$/', $secret)) {
            throw new HttpException(422, 'invalid_secret', 'Invalid secret');
        }
        $step = Totp::verify($secret, $code);
        if ($step === null) {
            throw new HttpException(422, 'invalid_code', 'The code is not valid. Check the time on your device and try again.');
        }
        $codes = [];
        $hashes = [];
        for ($i = 0; $i < 8; $i++) {
            $c = strtolower(substr(Totp::base32Encode(random_bytes(10)), 0, 10));
            $codes[] = substr($c, 0, 5) . '-' . substr($c, 5);
            $hashes[] = hash('sha256', $c);
        }
        $this->db->update('users', [
            'totp_secret_enc' => $this->app->box()->encrypt($secret),
            'totp_last_step' => $step,
            'recovery_codes' => json_encode($hashes),
        ], 'id = :id', ['id' => $userId]);
        return $codes;
    }

    public function disableTotp(int $userId, string $password): void
    {
        $user = $this->db->one('SELECT * FROM users WHERE id = ?', [$userId]);
        if (!$user || !password_verify($password, $user['password_hash'])) {
            throw new HttpException(403, 'wrong_password', 'The password is incorrect');
        }
        $this->db->update('users', ['totp_secret_enc' => null, 'totp_last_step' => 0, 'recovery_codes' => null], 'id = :id', ['id' => $userId]);
    }

    // ---------------------------------------------------------------- API tokens

    public const TOKEN_SCOPES = ['full', 'mcp'];

    /**
     * @param string $scope 'full' (whole API) or 'mcp' (only the read-only MCP endpoint)
     * @return array{id:int, token:string, scope:string}
     */
    public function createApiToken(int $userId, string $name, string $scope = 'full'): array
    {
        if (!in_array($scope, self::TOKEN_SCOPES, true)) {
            throw new HttpException(422, 'invalid_scope', 'Unknown token scope');
        }
        $token = 'tcp_' . bin2hex(random_bytes(24));
        $id = $this->db->insert('api_tokens', [
            'user_id' => $userId,
            'name' => mb_substr($name !== '' ? $name : 'API token', 0, 100),
            'token_hash' => hash('sha256', $token),
            'scope' => $scope,
            'created_at' => time(),
        ]);
        return ['id' => $id, 'token' => $token, 'scope' => $scope];
    }

    // ---------------------------------------------------------------- invites

    /** @return array{id:int, token:string, url:string, expiresAt:int} */
    public function createInvite(int $createdBy, ?string $email, string $note, int $validDays = 7): array
    {
        $token = bin2hex(random_bytes(24));
        $expires = time() + $validDays * 86400;
        $id = $this->db->insert('invites', [
            'token_hash' => hash('sha256', $token),
            'email' => $email ? self::normalizeEmail($email) : null,
            'note' => mb_substr($note, 0, 190),
            'created_by' => $createdBy ?: null,
            'created_at' => time(),
            'expires_at' => $expires,
        ]);
        return ['id' => $id, 'token' => $token, 'url' => rtrim((string)$this->app->config('base_url'), '/') . '/#/invite/' . $token, 'expiresAt' => $expires];
    }

    public function findInvite(string $token): ?array
    {
        if (!preg_match('/^[0-9a-f]{48}$/', $token)) {
            return null;
        }
        $inv = $this->db->one('SELECT * FROM invites WHERE token_hash = ?', [hash('sha256', $token)]);
        if (!$inv || $inv['used_at'] !== null || (int)$inv['expires_at'] < time()) {
            return null;
        }
        return $inv;
    }

    public function acceptInvite(Request $req, Response $res, string $token, string $email, string $displayName, string $password): void
    {
        $this->throttle($req->ip, 'invite');
        $inv = $this->findInvite($token);
        if ($inv === null) {
            $this->recordAttempt($req->ip, 'invite', false);
            throw new HttpException(404, 'invalid_invite', 'This invitation link is invalid or has expired');
        }
        if ($inv['email'] !== null) {
            $email = $inv['email'];
        }
        $this->db->transaction(function () use ($inv, $email, $displayName, $password, $req, $res) {
            $userId = $this->createUser($email, $displayName, $password);
            $this->db->update('invites', ['used_at' => time(), 'used_by' => $userId], 'id = :id', ['id' => $inv['id']]);
            $this->createSession($req, $res, $userId, true, false);
        });
    }
}
