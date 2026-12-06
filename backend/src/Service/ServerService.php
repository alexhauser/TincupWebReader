<?php
declare(strict_types=1);

namespace Tincup\Service;

use Tincup\App;
use Tincup\Db\Db;
use Tincup\Http\HttpException;
use Tincup\Nntp\NntpClient;
use Tincup\Nntp\ServerConfig;

final class ServerService
{
    public const COLORS = ['#F44336', '#3F51B5', '#43A047', '#F4511E', '#546E7A', '#1E88E5', '#E91E63'];
    public const SYNC_INTERVALS = [15, 30, 60, 120, 240, 480, 1440];
    public const DEFAULT_SIGNATURE = "-- \nSent with Tincup Web Reader";

    private Db $db;

    public function __construct(private readonly App $app, private readonly ChangeLog $log)
    {
        $this->db = $app->db();
    }

    public function list(int $userId): array
    {
        $rows = $this->db->all('SELECT * FROM servers WHERE user_id = ? ORDER BY sort_order, id', [$userId]);
        return array_map([$this, 'toApi'], $rows);
    }

    public function get(int $userId, int $id): array
    {
        $row = $this->db->one('SELECT * FROM servers WHERE id = ? AND user_id = ?', [$id, $userId]);
        if (!$row) {
            throw new HttpException(404, 'server_not_found', 'Server not found');
        }
        return $row;
    }

    public function toApi(array $row): array
    {
        return [
            'id' => (int)$row['id'],
            'name' => $row['name'],
            'host' => $row['host'],
            'port' => (int)$row['port'],
            'security' => $row['security'],
            'trustAllCerts' => (bool)$row['trust_all_certs'],
            'username' => $row['username'],
            'hasPassword' => !empty($row['password_enc']),
            'fromName' => $row['from_name'],
            'fromEmail' => $row['from_email'],
            'signature' => $row['signature'],
            'color' => $row['color'],
            'maxArticles' => (int)$row['max_articles'],
            'syncEnabled' => (bool)$row['sync_enabled'],
            'syncInterval' => (int)$row['sync_interval'],
            'downloadBodies' => (bool)($row['download_bodies'] ?? false),
            'lastSyncAt' => $row['last_sync_at'] !== null ? (int)$row['last_sync_at'] : null,
            'lastSyncError' => $row['last_sync_error'],
            'groupsListedAt' => $row['groups_listed_at'] !== null ? (int)$row['groups_listed_at'] : null,
        ];
    }

    /** Validates and normalises input. Password: null = keep, '' = remove. */
    public function validate(array $in, ?array $existing = null): array
    {
        $name = trim((string)($in['name'] ?? ''));
        $host = trim((string)($in['host'] ?? ''));
        if ($host === '' || !preg_match('/^[A-Za-z0-9.\-]+$|^\[[0-9a-fA-F:]+\]$/', $host)) {
            throw new HttpException(422, 'invalid_host', 'Please enter a valid host name');
        }
        $security = (string)($in['security'] ?? 'none');
        if (!in_array($security, [ServerConfig::SECURITY_NONE, ServerConfig::SECURITY_TLS, ServerConfig::SECURITY_STARTTLS], true)) {
            throw new HttpException(422, 'invalid_security', 'Invalid security mode');
        }
        $port = (int)($in['port'] ?? ($security === ServerConfig::SECURITY_TLS ? 563 : 119));
        if ($port < 1 || $port > 65535) {
            throw new HttpException(422, 'invalid_port', 'Invalid port');
        }
        $color = (string)($in['color'] ?? self::COLORS[1]);
        if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $color)) {
            $color = self::COLORS[1];
        }
        $interval = (int)($in['syncInterval'] ?? 60);
        if (!in_array($interval, self::SYNC_INTERVALS, true)) {
            $interval = 60;
        }
        $fromEmail = trim((string)($in['fromEmail'] ?? ''));
        if ($fromEmail !== '' && !preg_match('/^[^\s<>@]+@[^\s<>@]+$/', $fromEmail)) {
            throw new HttpException(422, 'invalid_email', 'Please enter a valid email address');
        }
        $data = [
            'name' => $name !== '' ? mb_substr($name, 0, 190) : $host,
            'host' => $host,
            'port' => $port,
            'security' => $security,
            'trust_all_certs' => !empty($in['trustAllCerts']) ? 1 : 0,
            'username' => trim((string)($in['username'] ?? '')) ?: null,
            'from_name' => mb_substr(trim((string)($in['fromName'] ?? '')), 0, 190),
            'from_email' => mb_substr($fromEmail, 0, 190),
            'signature' => isset($in['signature']) ? str_replace("\r\n", "\n", (string)$in['signature']) : ($existing['signature'] ?? self::DEFAULT_SIGNATURE),
            'color' => $color,
            'max_articles' => max(0, min(100000, (int)($in['maxArticles'] ?? 500))),
            'sync_enabled' => array_key_exists('syncEnabled', $in) ? (!empty($in['syncEnabled']) ? 1 : 0) : 1,
            'sync_interval' => $interval,
            'download_bodies' => array_key_exists('downloadBodies', $in) ? (!empty($in['downloadBodies']) ? 1 : 0) : (int)($existing['download_bodies'] ?? 0),
        ];
        if (array_key_exists('password', $in) && $in['password'] !== null) {
            $pw = (string)$in['password'];
            $data['password_enc'] = $pw === '' ? null : $this->app->box()->encrypt($pw);
        }
        if ($data['username'] === null) {
            $data['password_enc'] = null;
        }
        return $data;
    }

    public function create(int $userId, array $in): array
    {
        $data = $this->validate($in);
        $now = time();
        $data += ['user_id' => $userId, 'created_at' => $now, 'updated_at' => $now,
            'sort_order' => (int)$this->db->value('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM servers WHERE user_id = ?', [$userId])];
        $id = $this->db->insert('servers', $data);
        $row = $this->get($userId, $id);
        $this->log->record($userId, 'server', ['op' => 'upsert', 'server' => $this->toApi($row)]);
        return $row;
    }

    public function update(int $userId, int $id, array $in): array
    {
        $existing = $this->get($userId, $id);
        $data = $this->validate($in, $existing);
        $data['updated_at'] = time();
        $this->db->update('servers', $data, 'id = :id', ['id' => $id]);
        $row = $this->get($userId, $id);
        $this->log->record($userId, 'server', ['op' => 'upsert', 'server' => $this->toApi($row)]);
        return $row;
    }

    public function delete(int $userId, int $id): void
    {
        $this->get($userId, $id);
        $this->db->transaction(function () use ($id) {
            // articles are not linked by FK to servers (shared table) - remove explicitly
            $this->db->exec('DELETE FROM article_bodies WHERE article_id IN (SELECT id FROM articles WHERE server_id = ?)', [$id]);
            $this->db->exec('DELETE FROM article_groups WHERE article_id IN (SELECT id FROM articles WHERE server_id = ?)', [$id]);
            $this->db->exec('DELETE FROM articles WHERE server_id = ?', [$id]);
            $this->db->exec('DELETE FROM newsgroups WHERE server_id = ?', [$id]);
            $this->db->exec('DELETE FROM servers WHERE id = ?', [$id]);
        });
        $this->log->record($userId, 'server', ['op' => 'delete', 'serverId' => $id]);
    }

    public function config(array $row, int $timeout = 20): ServerConfig
    {
        $password = null;
        if (!empty($row['password_enc'])) {
            $password = $this->app->box()->decrypt($row['password_enc']);
        }
        return new ServerConfig($row['host'], (int)$row['port'], $row['security'], (bool)$row['trust_all_certs'],
            $row['username'] ?: null, $password, $timeout);
    }

    public function client(array $row, int $timeout = 20): NntpClient
    {
        return new NntpClient($this->config($row, $timeout));
    }

    /** Tests a connection with the given (unsaved) settings. */
    public function test(array $in, ?array $existing): array
    {
        $data = $this->validate($in, $existing);
        if (!array_key_exists('password_enc', $data)) {
            $data['password_enc'] = $existing['password_enc'] ?? null;
        }
        $client = $this->client($data, 10);
        try {
            $client->connect();
            $caps = $client->capabilities();
            return ['ok' => true, 'postingAllowed' => $client->isPostingAllowed(), 'capabilities' => array_keys($caps)];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        } finally {
            $client->disconnect();
        }
    }
}
