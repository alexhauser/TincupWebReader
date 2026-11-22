<?php
declare(strict_types=1);

namespace Tincup\Service;

use Tincup\Db\Db;
use Tincup\Http\HttpException;

final class GroupService
{
    public function __construct(
        private readonly Db $db,
        private readonly ServerService $servers,
        private readonly ChangeLog $log,
    ) {
    }

    /** Group row, checked for ownership. Includes server row fields prefixed with server_. */
    public function get(int $userId, int $groupId): array
    {
        $row = $this->db->one('SELECT g.* FROM newsgroups g JOIN servers s ON s.id = g.server_id WHERE g.id = ? AND s.user_id = ?', [$groupId, $userId]);
        if (!$row) {
            throw new HttpException(404, 'group_not_found', 'Newsgroup not found');
        }
        return $row;
    }

    /** Subscribed groups of all servers of the user, with unread/total counts. */
    public function subscribed(int $userId): array
    {
        $rows = $this->db->all(
            'SELECT g.id, g.server_id, g.name, g.description, g.status, g.last_sync_at, g.sort_order,
                    (SELECT COUNT(*) FROM article_groups ag WHERE ag.newsgroup_id = g.id AND ag.is_read = 0) AS unread,
                    (SELECT COUNT(*) FROM article_groups ag WHERE ag.newsgroup_id = g.id) AS total
             FROM newsgroups g JOIN servers s ON s.id = g.server_id
             WHERE s.user_id = ? AND g.subscribed = 1
             ORDER BY s.sort_order, s.id, g.sort_order, g.name',
            [$userId]
        );
        return array_map(static fn($r) => [
            'id' => (int)$r['id'],
            'serverId' => (int)$r['server_id'],
            'name' => $r['name'],
            'description' => $r['description'],
            'moderated' => $r['status'] === 'm',
            'postingAllowed' => $r['status'] !== 'n',
            'unread' => (int)$r['unread'],
            'total' => (int)$r['total'],
            'lastSyncAt' => $r['last_sync_at'] !== null ? (int)$r['last_sync_at'] : null,
        ], $rows);
    }

    /** Lists all known groups of a server (for the subscribe dialog). */
    public function available(int $userId, int $serverId, string $filter, int $limit, int $offset): array
    {
        $this->servers->get($userId, $serverId);
        $where = 'server_id = ?';
        $params = [$serverId];
        $filter = trim($filter);
        if ($filter !== '') {
            foreach (preg_split('/\s+/', $filter) as $term) {
                $where .= ' AND (name LIKE ? OR description LIKE ?)';
                $like = '%' . addcslashes($term, '%_\\') . '%';
                $params[] = $like;
                $params[] = $like;
            }
        }
        $total = (int)$this->db->value("SELECT COUNT(*) FROM newsgroups WHERE $where", $params);
        $rows = $this->db->all("SELECT id, name, description, status, subscribed, low, high FROM newsgroups WHERE $where ORDER BY subscribed DESC, name LIMIT " . (int)$limit . ' OFFSET ' . (int)$offset, $params);
        return [
            'total' => $total,
            'groups' => array_map(static fn($r) => [
                'id' => (int)$r['id'],
                'name' => $r['name'],
                'description' => $r['description'],
                'moderated' => $r['status'] === 'm',
                'subscribed' => (bool)$r['subscribed'],
                'estimatedCount' => max(0, (int)$r['high'] - (int)$r['low'] + ((int)$r['high'] > 0 ? 1 : 0)),
            ], $rows),
        ];
    }

    /** Fetches the active list (LIST) from the server and stores it. */
    public function refreshList(int $userId, int $serverId): int
    {
        $server = $this->servers->get($userId, $serverId);
        $client = $this->servers->client($server, 60);
        @set_time_limit(300);
        try {
            $rows = [];
            foreach ($client->listActive() as $g) {
                $name = $g['name'];
                if (strlen($name) > 190 || preg_match('/[^\x21-\x7e]/', $name)) {
                    continue;
                }
                $rows[] = ['server_id' => $serverId, 'name' => $name, 'low' => $g['low'], 'high' => $g['high'], 'status' => substr($g['status'], 0, 8)];
            }
            $descriptions = [];
            // Descriptions are optional and can be huge on big servers - only for small lists.
            if (count($rows) <= 5000) {
                try {
                    $descriptions = $client->listDescriptions('*');
                } catch (\Throwable) {
                }
            }
            foreach ($rows as &$r) {
                $r['description'] = isset($descriptions[$r['name']])
                    ? mb_substr(\Tincup\Mime\Charset::ensureUtf8($descriptions[$r['name']]), 0, 255) : null;
            }
            unset($r);
        } finally {
            $client->disconnect();
        }
        $this->db->transaction(function () use ($rows, $serverId) {
            $this->db->upsertMany('newsgroups', $rows, ['server_id', 'name'], ['low', 'high', 'status', 'description']);
            $this->db->exec('UPDATE servers SET groups_listed_at = ? WHERE id = ?', [time(), $serverId]);
        });
        return count($rows);
    }

    /**
     * Adds a group by name without a full LIST (useful for huge servers).
     */
    public function addByName(int $userId, int $serverId, string $name): array
    {
        $server = $this->servers->get($userId, $serverId);
        $name = trim($name);
        if (!preg_match('/^[\x21-\x7e]{1,190}$/', $name)) {
            throw new HttpException(422, 'invalid_group', 'Invalid newsgroup name');
        }
        $client = $this->servers->client($server, 15);
        try {
            $info = $client->group($name);
        } catch (\Tincup\Nntp\NntpException $e) {
            throw new HttpException(404, 'group_not_found', 'The server does not carry this newsgroup');
        } finally {
            $client->disconnect();
        }
        $this->db->upsertMany('newsgroups', [['server_id' => $serverId, 'name' => $name, 'low' => $info['low'], 'high' => $info['high'], 'status' => 'y']],
            ['server_id', 'name'], ['low', 'high']);
        $this->setSubscriptions($userId, $serverId, [$name => true]);
        return $this->db->one('SELECT * FROM newsgroups WHERE server_id = ? AND name = ?', [$serverId, $name]);
    }

    /**
     * @param array<string,bool> $changes group name => subscribed
     */
    public function setSubscriptions(int $userId, int $serverId, array $changes): void
    {
        $this->servers->get($userId, $serverId);
        foreach ($changes as $name => $subscribed) {
            $name = (string)$name;
            $g = $this->db->one('SELECT id, subscribed FROM newsgroups WHERE server_id = ? AND name = ?', [$serverId, $name]);
            if (!$g || (bool)$g['subscribed'] === (bool)$subscribed) {
                continue;
            }
            $this->db->transaction(function () use ($g, $subscribed) {
                if ($subscribed) {
                    $this->db->exec('UPDATE newsgroups SET subscribed = 1, last_number = 0 WHERE id = ?', [$g['id']]);
                } else {
                    $this->db->exec('UPDATE newsgroups SET subscribed = 0, last_number = 0, last_sync_at = NULL WHERE id = ?', [$g['id']]);
                    $this->db->exec('DELETE FROM article_groups WHERE newsgroup_id = ?', [$g['id']]);
                }
            });
            $this->log->record($userId, 'subscription', ['serverId' => $serverId, 'group' => $name, 'subscribed' => (bool)$subscribed]);
        }
        // Clean up orphaned articles
        $this->db->exec('DELETE FROM articles WHERE server_id = ? AND NOT EXISTS (SELECT 1 FROM article_groups ag WHERE ag.article_id = articles.id)', [$serverId]);
    }
}
