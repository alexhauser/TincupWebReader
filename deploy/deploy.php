<?php
declare(strict_types=1);

/*
 * Tincup Web Reader deployment for FTP-only hosting (no SSH needed).
 *
 *   php deploy/deploy.php [deploy] [--skip-build] [--full] [--dry-run]
 *       Builds the frontend, installs production Composer dependencies, uploads changed files via
 *       FTP (FTPS by default), clears PHP's opcache and runs the database migrations over HTTPS,
 *       then checks that the server reports the new version.
 *   php deploy/deploy.php check
 *       Tests the FTP login and the site (setup status, diagnostics).
 *   php deploy/deploy.php migrate
 *       Only runs the database migrations.
 *   php deploy/deploy.php reset-password --email=you@example.com [--disable-totp]
 *       Account recovery: sets a new password (asked interactively or TINCUP_PASSWORD env var).
 *   php deploy/deploy.php release <patch|minor|major|x.y.z>
 *       Bumps the version (backend/src/App.php and frontend/package.json), commits it as
 *       "Release vX.Y.Z" and creates the tag vX.Y.Z. Needs a clean working tree; does not push.
 *
 * Every deployment writes build.json (git commit, "-dirty" with uncommitted changes) next to the
 * code; the app shows it with the version, e.g. "0.2.0 (84cb999)".
 *
 * Configuration: deploy/deploy.env (copy deploy.env.example). The server's config.php is generated
 * once as deploy/config.production.php and uploaded with every deployment.
 *
 * Only changed files are uploaded: a manifest with file hashes is stored next to the application
 * code (<REMOTE_APP_DIR>/.deploy-manifest.json). Files removed locally are deleted remotely.
 * --full ignores the manifest and uploads everything.
 *
 * Requires PHP 8.1+ with the curl extension, Composer and Node.js on this computer.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if (!extension_loaded('curl')) {
    fail('The PHP curl extension is required (enable extension=curl in php.ini).');
}

const ROOT = __DIR__ . '/..';
define('ENV_FILE', getenv('TINCUP_DEPLOY_ENV') ?: __DIR__ . '/deploy.env');
define('PROD_CONFIG', getenv('TINCUP_DEPLOY_CONFIG') ?: __DIR__ . '/config.production.php');
const MANIFEST = '.deploy-manifest.json';

$args = parseArgs($argv);
$command = $args[0] ?? 'deploy';
$env = $command === 'release' ? [] : loadEnv();

try {
    match ($command) {
        'deploy' => deploy($env, $args),
        'check' => check($env),
        'migrate' => migrate($env),
        'reset-password' => resetPassword($env, $args),
        'release' => release($args),
        default => fail("Unknown command: $command (deploy, check, migrate, reset-password, release)"),
    };
} catch (RuntimeException $e) {
    fail($e->getMessage());
}

// ------------------------------------------------------------------------------------------- commands

function deploy(array $env, array $args): void
{
    $config = productionConfig($env);
    $dry = isset($args['dry-run']);

    $version = appVersion();
    $git = gitState();
    $build = $git ? $git['commit'] . ($git['dirty'] ? '-dirty' : '') : 'unknown';
    step("Deploying $version ($build)");
    if ($git === null) {
        echo "  WARNING: not a git checkout (or git missing); the deployment cannot be traced to a commit\n";
    } elseif ($git['dirty']) {
        echo "  WARNING: uncommitted changes. The deployment is marked as $build and cannot be reproduced from git.\n";
    }
    $pkgVersion = json_decode((string)file_get_contents(ROOT . '/frontend/package.json'), true)['version'] ?? null;
    if ($pkgVersion !== $version) {
        echo "  WARNING: frontend/package.json has version $pkgVersion, App::VERSION is $version\n";
    }

    if (!isset($args['skip-build'])) {
        step('Building frontend');
        run('npm ci --no-audit --no-fund', ROOT . '/frontend');
        run('npm run build', ROOT . '/frontend');
    }
    if (!is_file(ROOT . '/backend/public/index.html')) {
        fail('Frontend build missing (backend/public/index.html). Run without --skip-build.');
    }

    step('Staging');
    $stage = sys_get_temp_dir() . '/tincup-deploy-' . bin2hex(random_bytes(4));
    register_shutdown_function(static fn() => removeTree($stage));
    copyTree(realpath(ROOT . '/backend'), $stage, [
        'vendor', 'var', 'tests', 'config/config.php', 'dev-router.php', 'phpunit.xml', '.phpunit.cache', '.phpunit.result.cache', 'build.json',
    ]);
    file_put_contents($stage . '/build.json', json_encode([
        'version' => $version, 'commit' => $git['commit'] ?? null, 'dirty' => $git['dirty'] ?? null, 'deployedAt' => time(),
    ], JSON_PRETTY_PRINT) . "\n");
    step('Installing production dependencies');
    run('composer install --no-dev --optimize-autoloader --no-interaction --quiet', $stage);

    // Files for the application directory (outside the document root)
    $app = listFiles($stage, ['public', 'composer.json', 'composer.lock']);
    $app['config/config.php'] = PROD_CONFIG;
    $deny = $stage . '/.htaccess-deny';
    file_put_contents($deny, "# Not web accessible\nRequire all denied\n");
    $app['.htaccess'] = $deny;   // in case the directory is reachable over the web after all
    $app['var/.htaccess'] = $deny; // creates var/ (writable runtime data)

    // Files for the document root
    $public = listFiles($stage . '/public', []);
    $appDir = rtrim($env['REMOTE_APP_DIR'], '/');
    $publicDir = rtrim($env['REMOTE_PUBLIC_DIR'], '/');
    if ($publicDir !== $appDir . '/public') {
        $rootFile = $stage . '/tincup-root.php';
        file_put_contents($rootFile, "<?php\n// Location of the application code relative to the document root (written by deploy.php)\nreturn __DIR__ . '/"
            . relativePath($publicDir, $appDir) . "';\n");
        $public['tincup-root.php'] = $rootFile;
    }

    $ftp = new Ftp($env);
    step('Connecting to ' . $env['FTP_HOST']);
    $old = isset($args['full']) ? null : json_decode((string)$ftp->get($appDir . '/' . MANIFEST), true);
    $new = ['app' => hashes($app), 'public' => hashes($public)];

    $uploads = [];
    $deletes = [];
    foreach (['app' => [$appDir, $app], 'public' => [$publicDir, $public]] as $part => [$dir, $files]) {
        $before = $old[$part] ?? [];
        foreach ($files as $rel => $src) {
            if (($before[$rel] ?? null) !== $new[$part][$rel]) {
                $uploads[] = [$dir . '/' . $rel, $src, $rel];
            }
        }
        foreach (array_diff_key($before, $files) as $rel => $_) {
            $deletes[] = $dir . '/' . $rel;
        }
    }
    // Entry points last, so a visitor never gets a new index.html referencing assets not uploaded yet
    usort($uploads, static fn($a, $b) => uploadRank($a[2]) <=> uploadRank($b[2]));

    step(sprintf('%d file(s) to upload, %d to delete%s', count($uploads), count($deletes), $old === null ? ' (full upload)' : ''));
    if ($dry) {
        foreach ($uploads as [$remote]) echo "  + $remote\n";
        foreach ($deletes as $remote) echo "  - $remote\n";
        return;
    }
    $tty = stream_isatty(STDOUT);
    $n = 0;
    foreach ($uploads as [$remote, $src]) {
        $n++;
        $line = sprintf('  [%d/%d] %s', $n, count($uploads), $remote);
        echo $tty ? "\r" . mb_strimwidth($line, 0, 100, '…') . "\033[K" : $line . "\n";
        $ftp->put($remote, $src);
    }
    if ($uploads && $tty) echo "\n";
    foreach ($deletes as $remote) {
        if (!$ftp->delete($remote)) {
            echo "  (could not delete $remote)\n";
        }
    }
    $manifest = $stage . '/manifest.json';
    file_put_contents($manifest, json_encode($new, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    $ftp->put($appDir . '/' . MANIFEST, $manifest);

    // PHP's opcache keeps running the old compiled scripts until it next checks their timestamps.
    // Reset it before the migrations, so they (and every visitor) already run the new code.
    $opcache = resetOpcache($env, $config);
    $data = migrate($env, $config);
    // Old code reports the old version (build.json is read fresh and is always new)
    for ($i = 0; $data['version'] !== $version && $i < 5; $i++) {
        echo "  Server still runs old code, waiting for PHP's opcache...\n";
        sleep(3);
        if ($opcache) resetOpcache($env, $config);
        $data = migrateRequest($env, $config);
    }
    if ($data['version'] !== $version) {
        echo "  WARNING: the server still reports version {$data['version']} instead of $version.\n"
            . "  Old PHP code is cached; check again later with: php deploy/deploy.php migrate\n";
    } elseif ($i > 0) {
        echo "  Server now runs {$data['version']}\n";
    }
    step('Done: ' . $env['SITE_URL']);
}

/** Clears the server's opcache. False if opcache is off there, the reset is not allowed, or the
 * server does not have the endpoint yet (its old Routes.php may itself still be cached). */
function resetOpcache(array $env, array $config): bool
{
    [$status, $body] = http($env, 'POST', '/api/setup/opcache-reset', [], ['X-Setup-Token: ' . $config['setup_token']]);
    return $status === 200 && (json_decode($body, true)['reset'] ?? false) === true;
}

function check(array $env): void
{
    $ftp = new Ftp($env);
    step('FTP login to ' . $env['FTP_HOST']);
    $listing = $ftp->list(dirname(rtrim($env['REMOTE_PUBLIC_DIR'], '/')));
    echo "  OK. Contents of " . dirname($env['REMOTE_PUBLIC_DIR']) . ":\n    " . str_replace("\n", "\n    ", trim($listing)) . "\n";
    step('Site ' . $env['SITE_URL']);
    [$status, $body] = http($env, 'GET', '/api/setup');
    echo "  HTTP $status: $body\n";
}

function migrate(array $env, ?array $config = null): array
{
    $config ??= productionConfig($env);
    step('Running database migrations');
    $data = migrateRequest($env, $config);
    echo '  ', $data['applied'] ? 'Applied: ' . implode(', ', $data['applied']) : 'Database is up to date', "\n";
    echo "  Server runs {$data['version']}" . (($data['build'] ?? null) ? " ({$data['build']})" : '') . ", ";
    echo "PHP {$data['php']}, max_execution_time {$data['maxExecutionTime']}s\n";
    foreach ($data['extensions'] as $ext => $ok) {
        if (!$ok) echo "  WARNING: PHP extension $ext is missing on the server\n";
    }
    if (!$data['varWritable']) echo "  WARNING: the var/ directory is not writable by PHP\n";
    if (!$data['appKeyOk']) echo "  WARNING: app_key is invalid\n";
    return $data;
}

function migrateRequest(array $env, array $config): array
{
    [$status, $body] = http($env, 'POST', '/api/setup/migrate', [], ['X-Setup-Token: ' . $config['setup_token']]);
    $data = json_decode($body, true);
    if ($status !== 200 || !is_array($data)) {
        throw new RuntimeException("Migration request failed (HTTP $status): " . mb_strimwidth($body, 0, 400, '…')
            . ($status === 500 ? "\nCheck the database settings in deploy/config.production.php." : ''));
    }
    return $data;
}

function resetPassword(array $env, array $args): void
{
    $config = productionConfig($env);
    $email = (string)($args['email'] ?? prompt('Email: '));
    $password = getenv('TINCUP_PASSWORD') ?: prompt('New password (visible!): ');
    [$status, $body] = http($env, 'POST', '/api/setup/reset-password', [
        'email' => $email, 'password' => $password, 'disableTotp' => isset($args['disable-totp']),
    ], ['X-Setup-Token: ' . $config['setup_token']]);
    echo $status === 200 ? "Password updated, all sessions of $email were logged out.\n" : "Failed (HTTP $status): $body\n";
}

function release(array $args): void
{
    $spec = (string)($args[1] ?? '');
    $current = appVersion();
    [$major, $minor, $patch] = array_map('intval', explode('.', $current));
    $next = match ($spec) {
        'major' => ($major + 1) . '.0.0',
        'minor' => "$major." . ($minor + 1) . '.0',
        'patch' => "$major.$minor." . ($patch + 1),
        default => preg_match('/^\d+\.\d+\.\d+$/', $spec) ? $spec
            : fail("Usage: php deploy/deploy.php release <patch|minor|major|x.y.z> (current version: $current)"),
    };
    if (version_compare($next, $current, '<=')) {
        fail("New version $next must be greater than the current version $current.");
    }
    $git = gitState() ?? fail('release needs git and a git checkout.');
    if ($git['dirty']) {
        fail('The working tree has uncommitted changes. Commit or stash them first.');
    }
    $tag = "v$next";
    if (trim((string)shell_exec('git -C ' . escapeshellarg(ROOT) . ' tag -l ' . escapeshellarg($tag))) !== '') {
        fail("Tag $tag already exists.");
    }

    step("Release $current -> $next");
    $appFile = ROOT . '/backend/src/App.php';
    $src = preg_replace("/(public const VERSION = ')[^']*(';)/", '${1}' . $next . '${2}', (string)file_get_contents($appFile), 1, $count);
    if ($count !== 1) {
        fail('VERSION constant not found in backend/src/App.php.');
    }
    file_put_contents($appFile, $src);
    run('npm version ' . escapeshellarg($next) . ' --no-git-tag-version --allow-same-version', ROOT . '/frontend');
    run('git add backend/src/App.php frontend/package.json frontend/package-lock.json', ROOT);
    run('git commit -q -m ' . escapeshellarg("Release $tag"), ROOT);
    run('git tag -a ' . escapeshellarg($tag) . ' -m ' . escapeshellarg("Release $tag"), ROOT);
    step("Committed and tagged $tag. Publish with: git push --follow-tags  -  deploy with: php deploy/deploy.php");
}

/** App::VERSION from the source (deploy.php does not load the application). */
function appVersion(): string
{
    if (!preg_match("/public const VERSION = '([^']+)'/", (string)file_get_contents(ROOT . '/backend/src/App.php'), $m)) {
        fail('VERSION constant not found in backend/src/App.php.');
    }
    return $m[1];
}

/** @return array{commit: string, dirty: bool}|null  null if git is unavailable or this is no checkout */
function gitState(): ?array
{
    $git = 'git -C ' . escapeshellarg(ROOT);
    $commit = trim((string)@shell_exec("$git rev-parse --short HEAD 2>" . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null')));
    if (!preg_match('/^[0-9a-f]{4,}$/', $commit)) {
        return null;
    }
    return ['commit' => $commit, 'dirty' => trim((string)shell_exec("$git status --porcelain")) !== ''];
}

// ------------------------------------------------------------------------------------------- config

function loadEnv(): array
{
    if (!is_file(ENV_FILE)) {
        fail('Missing deploy/deploy.env (copy deploy/deploy.env.example and adjust it).');
    }
    $env = [];
    foreach (file(ENV_FILE, FILE_IGNORE_NEW_LINES) as $line) {
        if (preg_match('/^\s*([A-Z_]+)\s*=\s*(.*?)\s*$/', $line, $m)) {
            $v = $m[2];
            if (preg_match('/^"(.*)"$|^\'(.*)\'$/s', $v, $q)) {
                $v = $q[1] !== '' ? $q[1] : ($q[2] ?? '');
            }
            $env[$m[1]] = $v;
        }
    }
    foreach (['FTP_HOST', 'FTP_USER', 'REMOTE_PUBLIC_DIR', 'REMOTE_APP_DIR', 'SITE_URL'] as $k) {
        if (($env[$k] ?? '') === '') {
            fail("$k is not set in deploy/deploy.env");
        }
    }
    $env['SITE_URL'] = rtrim($env['SITE_URL'], '/');
    $env['FTP_TLS'] = strtolower($env['FTP_TLS'] ?? 'explicit');
    $env['FTP_PASSWORD'] = getenv('TINCUP_FTP_PASSWORD') ?: ($env['FTP_PASSWORD'] ?? '');
    return $env;
}

/** Loads deploy/config.production.php, creating it with fresh keys on first use. */
function productionConfig(array $env): array
{
    if (!is_file(PROD_CONFIG)) {
        $tpl = file_get_contents(ROOT . '/backend/config/config.example.php');
        $tpl = str_replace(
            ["'app_key' => ''", "'setup_token' => ''", "'cron_token' => ''", "'base_url' => 'https://news.example.com'"],
            ["'app_key' => '" . base64_encode(random_bytes(32)) . "'", "'setup_token' => '" . bin2hex(random_bytes(32)) . "'",
             "'cron_token' => '" . bin2hex(random_bytes(32)) . "'", "'base_url' => '" . $env['SITE_URL'] . "'"],
            $tpl);
        $tpl = str_replace('// Copy to config.php and adjust.', '// Production configuration, uploaded by deploy/deploy.php as config/config.php.', $tpl);
        file_put_contents(PROD_CONFIG, $tpl);
        fail("Created deploy/config.production.php with new keys.\n"
            . "Enter the MySQL database settings (from your hosting control panel) and run the deployment again.\n"
            . "Keep a backup of this file: without app_key stored NNTP passwords and TOTP secrets are lost.");
    }
    $config = require PROD_CONFIG;
    if (!is_array($config) || ($config['db']['password'] ?? '') === 'change-me') {
        fail('Please enter the database settings in deploy/config.production.php.');
    }
    if (strlen((string)($config['setup_token'] ?? '')) < 32) {
        fail("setup_token in deploy/config.production.php must be set (64 hex characters).");
    }
    return $config;
}

// ------------------------------------------------------------------------------------------- FTP

final class Ftp
{
    private CurlHandle $ch;
    private string $base;
    private array $env;

    public function __construct(array $env)
    {
        $tls = $env['FTP_TLS'];
        if (!in_array($tls, ['explicit', 'implicit', 'none'], true)) {
            throw new RuntimeException('FTP_TLS must be explicit, implicit or none');
        }
        $port = (int)($env['FTP_PORT'] ?? 0) ?: ($tls === 'implicit' ? 990 : 21);
        $this->base = ($tls === 'implicit' ? 'ftps' : 'ftp') . '://' . $env['FTP_HOST'] . ':' . $port;
        if ($env['FTP_PASSWORD'] === '') {
            $env['FTP_PASSWORD'] = prompt('FTP password for ' . $env['FTP_USER'] . ' (visible!): ');
        }
        $this->env = $env;
        $this->ch = curl_init();
    }

    /** URL for an absolute remote path ("%2F" makes curl start at the FTP root, not the login directory). */
    private function url(string $path): string
    {
        $parts = array_map('rawurlencode', array_values(array_filter(explode('/', $path), 'strlen')));
        return $this->base . '/%2F' . implode('/', $parts);
    }

    /**
     * Runs one FTP request. Transient failures (connection refused or limited by the server,
     * timeouts) are retried with increasing delays. Errors listed in $soft return false.
     */
    private function request(string $what, string $url, array $opts, array $soft = []): string|bool
    {
        for ($attempt = 1; ; $attempt++) {
            curl_reset($this->ch);
            $base = [
                CURLOPT_URL => $url,
                CURLOPT_USERPWD => $this->env['FTP_USER'] . ':' . $this->env['FTP_PASSWORD'],
                CURLOPT_CONNECTTIMEOUT => 20,
                CURLOPT_TIMEOUT => 600,
                // libcurl does not reuse FTPS control connections and would keep each one open,
                // which runs into the server's per-user connection limit ("530" on login).
                // So every request uses its own connection and closes it afterwards.
                CURLOPT_FORBID_REUSE => true,
                CURLOPT_MAXCONNECTS => 1,
            ];
            if ($this->env['FTP_TLS'] !== 'none') {
                $base += [CURLOPT_USE_SSL => CURLUSESSL_ALL, CURLOPT_FTPSSLAUTH => CURLFTPAUTH_TLS] + tlsOptions($this->env);
            }
            if (isset($opts['file'])) { // upload: (re)open the source for every attempt
                $fh = fopen($opts['file'], 'rb');
                $base += [CURLOPT_UPLOAD => true, CURLOPT_INFILE => $fh, CURLOPT_INFILESIZE => filesize($opts['file']),
                          CURLOPT_FTP_CREATE_MISSING_DIRS => CURLFTP_CREATE_DIR_RETRY];
                unset($opts['file']);
            }
            curl_setopt_array($this->ch, $opts + $base);
            $res = curl_exec($this->ch);
            if (isset($fh)) {
                fclose($fh);
                unset($fh);
            }
            if ($res !== false) {
                return $res;
            }
            $code = curl_errno($this->ch);
            $err = curl_error($this->ch);
            if (in_array($code, $soft, true)) {
                return false;
            }
            // COULDNT_CONNECT, WEIRD_SERVER_REPLY (e.g. 530/421 instead of the greeting), FTP_ACCEPT_TIMEOUT,
            // OPERATION_TIMEDOUT, SEND_ERROR, RECV_ERROR, FTP_CANT_GET_HOST (data connection)
            if ($attempt < 6 && in_array($code, [7, 8, 12, 28, 55, 56, 15], true)) {
                $wait = min(30, 2 ** $attempt);
                echo "\n  (FTP: $err - retrying in {$wait}s)\n";
                sleep($wait);
                continue;
            }
            if ($code === 67) { // LOGIN_DENIED
                throw new RuntimeException("FTP login failed for {$this->env['FTP_USER']}@{$this->env['FTP_HOST']}");
            }
            if (in_array($code, [64, 35], true)) { // USE_SSL_FAILED, SSL_CONNECT_ERROR
                throw new RuntimeException("FTP TLS failed ($err). Try FTP_TLS=implicit, or FTP_TLS=none if the server has no TLS.");
            }
            if ($code === 60) { // PEER_FAILED_VERIFICATION
                throw new RuntimeException("FTP TLS certificate not accepted ($err). If the server uses a certificate for a different host name, use that name as FTP_HOST or set FTP_TLS_VERIFY=0.");
            }
            throw new RuntimeException("FTP error while trying to $what: $err");
        }
    }

    public function put(string $remote, string $local): void
    {
        $this->request("upload $remote", $this->url($remote), ['file' => $local]);
    }

    /** Downloads a file; null if it does not exist. */
    public function get(string $remote): ?string
    {
        // REMOTE_FILE_NOT_FOUND, FTP_COULDNT_RETR_FILE, REMOTE_ACCESS_DENIED (directory does not exist yet)
        $res = $this->request("download $remote", $this->url($remote), [CURLOPT_RETURNTRANSFER => true], [78, 19, 9]);
        return $res === false ? null : (string)$res;
    }

    public function list(string $dir): string
    {
        return (string)$this->request("list $dir", $this->url($dir) . '/', [CURLOPT_RETURNTRANSFER => true]);
    }

    public function delete(string $remote): bool
    {
        // QUOTE_ERROR (file already gone) is not fatal
        return $this->request("delete $remote", $this->base . '/',
            [CURLOPT_NOBODY => true, CURLOPT_QUOTE => ['DELE /' . ltrim($remote, '/')]], [21]) !== false;
    }
}

function tlsOptions(array $env): array
{
    $opts = [];
    if (defined('CURLSSLOPT_NATIVE_CA')) {
        $opts[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA; // use the operating system's CA store (Windows)
    }
    if (($env['TLS_CA_FILE'] ?? '') !== '') {
        $opts[CURLOPT_CAINFO] = $env['TLS_CA_FILE'];
    }
    if (($env['FTP_TLS_VERIFY'] ?? '1') === '0') {
        $opts[CURLOPT_SSL_VERIFYPEER] = false;
        $opts[CURLOPT_SSL_VERIFYHOST] = 0;
    }
    return $opts;
}

/** @return array{int, string} */
function http(array $env, string $method, string $path, array $json = [], array $headers = []): array
{
    $ch = curl_init($env['SITE_URL'] . $path);
    $opts = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_HTTPHEADER => array_merge(['Accept: application/json', 'Content-Type: application/json'], $headers),
        CURLOPT_USERAGENT => 'Tincup deploy',
    ];
    if ($method !== 'GET') {
        $opts[CURLOPT_POSTFIELDS] = json_encode((object)$json);
    }
    // The website certificate is always verified (FTP_TLS_VERIFY only applies to FTP)
    curl_setopt_array($ch, $opts + tlsOptions(['FTP_TLS_VERIFY' => '1'] + $env));
    $body = curl_exec($ch);
    if ($body === false) {
        throw new RuntimeException("Request to {$env['SITE_URL']}$path failed: " . curl_error($ch)
            . "\nIs the domain pointing to REMOTE_PUBLIC_DIR and is HTTPS enabled for it?");
    }
    return [(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (string)$body];
}

// ------------------------------------------------------------------------------------------- helpers

function uploadRank(string $rel): int
{
    return match ($rel) {
        'index.php' => 2, 'index.html', 'sw.js', '.htaccess' => 3,
        default => str_contains($rel, '/') ? 0 : 1,
    };
}

/** @return array<string,string> relative path => absolute local path */
function listFiles(string $dir, array $exclude): array
{
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if (!$file->isFile()) continue;
        $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
        $top = explode('/', $rel)[0];
        if (in_array($top, $exclude, true) || in_array($rel, $exclude, true) || str_starts_with($rel, '.htaccess-')) continue;
        $out[$rel] = $file->getPathname();
    }
    ksort($out);
    return $out;
}

function hashes(array $files): array
{
    return array_map(static fn($f) => sha1_file($f), $files);
}

function copyTree(string $from, string $to, array $exclude): void
{
    foreach (listFiles($from, []) as $rel => $src) {
        foreach ($exclude as $ex) {
            if ($rel === $ex || str_starts_with($rel, $ex . '/')) continue 2;
        }
        $dst = $to . '/' . $rel;
        is_dir(dirname($dst)) || mkdir(dirname($dst), 0777, true);
        copy($src, $dst);
    }
}

function removeTree(string $dir): void
{
    if (!is_dir($dir)) return;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}

/** Path of $to relative to $from (both absolute remote paths). */
function relativePath(string $from, string $to): string
{
    $a = array_values(array_filter(explode('/', $from), 'strlen'));
    $b = array_values(array_filter(explode('/', $to), 'strlen'));
    while ($a && $b && $a[0] === $b[0]) {
        array_shift($a);
        array_shift($b);
    }
    return implode('/', array_merge(array_fill(0, count($a), '..'), $b)) ?: '.';
}

function run(string $cmd, string $cwd): void
{
    $prev = getcwd();
    chdir($cwd);
    passthru($cmd, $code);
    chdir($prev);
    if ($code !== 0) {
        fail("Command failed ($code): $cmd");
    }
}

function parseArgs(array $argv): array
{
    $out = [];
    foreach (array_slice($argv, 1) as $a) {
        if (preg_match('/^--([\w-]+)(?:=(.*))?$/s', $a, $m)) {
            $out[$m[1]] = $m[2] ?? true;
        } else {
            $out[] = $a;
        }
    }
    return $out;
}

function prompt(string $label): string
{
    fwrite(STDOUT, $label);
    return trim((string)fgets(STDIN));
}

function step(string $msg): void
{
    echo "==> $msg\n";
}

function fail(string $msg): never
{
    fwrite(STDERR, "Error: $msg\n");
    exit(1);
}
