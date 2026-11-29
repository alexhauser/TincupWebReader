<?php
declare(strict_types=1);

namespace Tincup\Service;

use Tincup\App;
use Tincup\Auth\AuthService;
use Tincup\Http\HttpException;
use Tincup\Http\Request;

/**
 * Installation and maintenance over HTTP, for hosts without shell access (FTP only).
 * Every write operation requires the "setup_token" from config.php.
 */
final class SetupService
{
    public function __construct(private readonly App $app, private readonly AuthService $auth)
    {
    }

    /** Validates a token given as X-Setup-Token / X-Cron-Token header, "token" query or body field. */
    public function requireToken(Request $req, string $kind): void
    {
        $expected = (string)$this->app->config($kind . '_token', '');
        if (strlen($expected) < 32) {
            throw new HttpException(404, 'not_found', 'Not found');
        }
        $given = $req->header('x-' . $kind . '-token') ?? $req->query('token');
        if ($given === null && $req->method !== 'GET') {
            $given = (string)$req->input('token', '');
        }
        if (!is_string($given) || !hash_equals($expected, $given)) {
            usleep(random_int(200_000, 400_000));
            throw new HttpException(403, 'bad_token', 'Invalid token');
        }
    }

    /** Public status used by the login page. Works before the database schema exists. */
    public function publicStatus(): array
    {
        $enabled = strlen((string)$this->app->config('setup_token', '')) >= 32;
        try {
            $pending = $this->app->migrator()->pending();
            $hasUsers = !in_array('001_init.sql', $pending, true)
                && $this->app->db()->value('SELECT id FROM users LIMIT 1') !== null;
            $dbOk = true;
        } catch (\Throwable $e) {
            error_log('[tincup] setup status: ' . $e->getMessage());
            $hasUsers = false;
            $dbOk = false;
        }
        return ['needsSetup' => !$hasUsers, 'setupEnabled' => $enabled, 'databaseOk' => $dbOk];
    }

    /** Runs pending migrations and reports the environment. */
    public function migrate(): array
    {
        $applied = $this->app->migrator()->migrate();
        return ['applied' => $applied, 'version' => App::VERSION, 'build' => App::build()] + $this->diagnostics();
    }

    /**
     * Drops PHP's compiled script cache (opcache), so code uploaded by a deployment is used right away
     * instead of after opcache's next timestamp check (or never, with validate_timestamps=0). Until
     * then, requests can run a mix of old and new files. Takes effect from the next request on.
     */
    public function resetOpcache(): array
    {
        return ['reset' => function_exists('opcache_reset') && @opcache_reset()];
    }

    public function diagnostics(): array
    {
        $var = dirname(__DIR__, 2) . '/var';
        $ext = [];
        foreach (['openssl', 'mbstring', 'iconv', 'pdo_mysql', 'json'] as $e) {
            $ext[$e] = extension_loaded($e);
        }
        return [
            'php' => PHP_VERSION,
            'extensions' => $ext,
            'varWritable' => is_dir($var) && is_writable($var),
            'maxExecutionTime' => (int)ini_get('max_execution_time'),
            'appKeyOk' => strlen((string)base64_decode((string)$this->app->config('app_key'), true)) === 32,
            'cronEnabled' => strlen((string)$this->app->config('cron_token', '')) >= 32,
        ];
    }

    /** Creates the first administrator. Only possible while no user exists. */
    public function createFirstAdmin(string $email, string $displayName, string $password): int
    {
        $this->app->migrator()->migrate();
        $db = $this->app->db();
        return $db->transaction(function () use ($db, $email, $displayName, $password) {
            if ($db->value('SELECT id FROM users LIMIT 1') !== null) {
                throw new HttpException(409, 'already_set_up', 'Setup has already been completed');
            }
            return $this->auth->createUser($email, $displayName, $password, true);
        });
    }

    /** Account recovery: sets a new password, optionally disables TOTP, logs out all sessions. */
    public function resetPassword(string $email, string $password, bool $disableTotp): void
    {
        AuthService::assertPasswordStrength($password);
        $db = $this->app->db();
        $email = AuthService::normalizeEmail($email);
        $id = $db->value('SELECT id FROM users WHERE email = ?', [$email]);
        if ($id === null) {
            throw new HttpException(404, 'no_such_user', 'No such user');
        }
        $data = ['password_hash' => password_hash($password, PASSWORD_DEFAULT)];
        if ($disableTotp) {
            $data += ['totp_secret_enc' => null, 'totp_last_step' => 0, 'recovery_codes' => null];
        }
        $db->update('users', $data, 'id = :id', ['id' => $id]);
        $db->exec('DELETE FROM sessions WHERE user_id = ?', [$id]);
        $db->exec('DELETE FROM login_attempts WHERE email = ?', [$email]);
    }
}
