<?php
declare(strict_types=1);

namespace Tincup\Sync;

use Tincup\Db\Db;
use Tincup\Mime\Headers;
use Tincup\Nntp\NntpClient;
use Tincup\Service\ServerService;

/**
 * Downloads article overview data (headers) for subscribed groups.
 *
 * Port of the Android UpdateGroupsWorker with these differences:
 *  - a persistent per-group high-water mark (newsgroups.last_number) instead of MAX(number),
 *  - threads are grouped by the first References entry (root_message_id); missing parents are
 *    not fetched with HEAD, the thread tree attaches orphans to their nearest known ancestor,
 *  - a time budget so the sync can run inside a web request and resume later.
 */
final class SyncService
{
    private const BATCH = 200;

    public function __construct(private readonly Db $db, private readonly ServerService $servers)
    {
    }

    /**
     * Syncs subscribed groups of a server.
     * @param int[]|null $groupIds limit to these groups
     * @return array{done:bool, newArticles:int, groups: array<int, array{id:int, name:string, new:int, done:bool, error:?string}>, error:?string, locked?:bool}
     */
    public function syncServer(array $server, float $deadline, ?array $groupIds = null): array
    {
        $serverId = (int)$server['id'];
        $lockName = 'server:' . $serverId;
        if (!$this->acquireLock($lockName, 600)) {
            return ['done' => false, 'newArticles' => 0, 'groups' => [], 'error' => null, 'locked' => true];
        }
        $result = ['done' => true, 'newArticles' => 0, 'groups' => [], 'error' => null];
        $client = null;
        try {
            $sql = 'SELECT * FROM newsgroups WHERE server_id = ? AND subscribed = 1';
            $params = [$serverId];
            if ($groupIds !== null) {
                if ($groupIds === []) {
                    return $result;
                }
                $sql .= ' AND id IN (' . Db::placeholders(count($groupIds)) . ')';
                array_push($params, ...array_map('intval', $groupIds));
            }
            // Least recently synced first so that a limited time budget is shared fairly.
            $sql .= ' ORDER BY COALESCE(last_sync_at, 0), id';
            $groups = $this->db->all($sql, $params);
            if ($groups === []) {
                return $result;
            }
            $client = $this->servers->client($server, 30);
            $client->connect();
            foreach ($groups as $group) {
                if (microtime(true) >= $deadline) {
                    $result['done'] = false;
                    break;
                }
                try {
                    $r = $this->syncGroup($client, $server, $group, $deadline);
                    $result['groups'][] = ['id' => (int)$group['id'], 'name' => $group['name'], 'new' => $r['new'], 'done' => $r['done'], 'error' => null];
                    $result['newArticles'] += $r['new'];
                    if (!$r['done']) {
                        $result['done'] = false;
                    }
                } catch (\Throwable $e) {
                    $result['groups'][] = ['id' => (int)$group['id'], 'name' => $group['name'], 'new' => 0, 'done' => true, 'error' => $e->getMessage()];
                    if (!$client->isConnected()) {
                        throw $e;
                    }
                }
            }
            $this->db->exec('UPDATE servers SET last_sync_at = ?, last_sync_error = NULL WHERE id = ?', [time(), $serverId]);
        } catch (\Throwable $e) {
            $result['error'] = $e->getMessage();
            $result['done'] = true;
            $this->db->exec('UPDATE servers SET last_sync_at = ?, last_sync_error = ? WHERE id = ?', [time(), mb_substr($e->getMessage(), 0, 500), $serverId]);
        } finally {
            $client?->disconnect();
            $this->releaseLock($lockName);
        }
        return $result;
    }

    /** @return array{new:int, done:bool} */
    public function syncGroup(NntpClient $client, array $server, array $group, float $deadline): array
    {
        $groupId = (int)$group['id'];
        $info = $client->group($group['name']);
        $this->db->exec('UPDATE newsgroups SET low = ?, high = ? WHERE id = ?', [$info['low'], $info['high'], $groupId]);

        $high = $info['high'];
        $low = max((int)$group['last_number'] + 1, $info['low']);
        $max = (int)$server['max_articles'];
        if ($info['count'] === 0 || $high <= 0 || $low > $high) {
            $this->db->exec('UPDATE newsgroups SET last_sync_at = ? WHERE id = ?', [time(), $groupId]);
            return ['new' => 0, 'done' => true];
        }
        if ($max > 0 && $high - $low + 1 > $max) {
            $low = max(1, $high - $max + 1);
        }

        $new = 0;
        $from = $low;
        while ($from <= $high) {
            $to = min($high, $from + self::BATCH - 1);
            $rows = $client->over($from, $to);
            $new += $this->storeOverview((int)$server['id'], $groupId, $rows);
            $this->db->exec('UPDATE newsgroups SET last_number = ? WHERE id = ?', [$to, $groupId]);
            $from = $to + 1;
            if ($from <= $high && microtime(true) >= $deadline) {
                return ['new' => $new, 'done' => false];
            }
        }
        $this->db->exec('UPDATE newsgroups SET last_sync_at = ? WHERE id = ?', [time(), $groupId]);
        return ['new' => $new, 'done' => true];
    }

    /** Inserts overview rows. Returns the number of new group entries. */
    public function storeOverview(int $serverId, int $groupId, array $rows): int
    {
        if ($rows === []) {
            return 0;
        }
        return $this->db->transaction(function () use ($serverId, $groupId, $rows) {
            $now = time();
            $articleRows = [];
            foreach ($rows as $r) {
                $msgId = self::cleanMessageId($r['message_id']);
                if ($msgId === null) {
                    continue;
                }
                $refs = array_values(array_filter(
                    array_map([self::class, 'cleanMessageId'], Headers::splitReferences($r['references'])),
                    static fn($x) => $x !== null && $x !== $msgId
                ));
                $from = Headers::parseAddress($r['from']);
                $articleRows[$msgId] = [
                    'number' => $r['number'],
                    'row' => [
                        'server_id' => $serverId,
                        'message_id' => $msgId,
                        'subject' => mb_substr(Headers::decode($r['subject']), 0, 500),
                        'from_name' => mb_substr($from['name'], 0, 255),
                        'from_email' => mb_substr($from['email'], 0, 255),
                        'date_utc' => Headers::parseDate($r['date']),
                        'refs' => $refs ? implode(' ', $refs) : null,
                        'parent_message_id' => $refs ? end($refs) : null,
                        'root_message_id' => $refs ? $refs[0] : $msgId,
                        'bytes' => (int)$r['bytes'],
                        'line_count' => (int)$r['lines'],
                        'has_attachment' => preg_match('/yEnc|\(\d+\/\d+\)|\.(jpe?g|png|gif|zip|rar|pdf)\b/i', $r['subject']) ? 1 : 0,
                        'is_placeholder' => 0,
                        'created_at' => $now,
                    ],
                ];
            }
            if ($articleRows === []) {
                return 0;
            }
            $this->db->upsertMany('articles', array_column($articleRows, 'row'), ['server_id', 'message_id'], []);

            $ids = [];
            foreach (array_chunk(array_keys($articleRows), 300) as $chunk) {
                $found = $this->db->all('SELECT id, message_id, root_message_id, date_utc FROM articles WHERE server_id = ? AND message_id IN (' . Db::placeholders(count($chunk)) . ')',
                    array_merge([$serverId], $chunk));
                foreach ($found as $f) {
                    $ids[$f['message_id']] = $f;
                }
            }
            $before = (int)$this->db->value('SELECT COUNT(*) FROM article_groups WHERE newsgroup_id = ?', [$groupId]);
            $agRows = [];
            foreach ($articleRows as $msgId => $a) {
                if (!isset($ids[$msgId])) {
                    continue;
                }
                $agRows[] = [
                    'article_id' => (int)$ids[$msgId]['id'],
                    'newsgroup_id' => $groupId,
                    'number' => $a['number'],
                    'is_read' => 0,
                    'root_message_id' => $ids[$msgId]['root_message_id'],
                    'date_utc' => (int)$ids[$msgId]['date_utc'],
                ];
            }
            $this->db->upsertMany('article_groups', $agRows, ['article_id', 'newsgroup_id'], []);
            // A cross-posted article that is already read in another group stays read here.
            $batchIds = array_column($agRows, 'article_id');
            foreach (array_chunk($batchIds, 300) as $chunk) {
                $this->db->exec(
                    'UPDATE article_groups SET is_read = 1 WHERE newsgroup_id = ? AND is_read = 0 AND article_id IN
                       (SELECT article_id FROM (SELECT o.article_id FROM article_groups o
                         WHERE o.article_id IN (' . Db::placeholders(count($chunk)) . ') AND o.newsgroup_id <> ? AND o.is_read = 1) x)',
                    array_merge([$groupId], $chunk, [$groupId])
                );
            }
            $after = (int)$this->db->value('SELECT COUNT(*) FROM article_groups WHERE newsgroup_id = ?', [$groupId]);
            return $after - $before;
        });
    }

    public static function cleanMessageId(string $id): ?string
    {
        $id = trim($id);
        if (!preg_match('/^<[^<>\s]+>$/', $id) || strlen($id) > 250 || preg_match('/[^\x21-\x7e]/', $id)) {
            return null;
        }
        return $id;
    }

    // ------------------------------------------------------------ simple DB based locks

    public function acquireLock(string $name, int $ttl): bool
    {
        $now = time();
        $this->db->exec('DELETE FROM sync_locks WHERE name = ? AND locked_until < ?', [$name, $now]);
        $n = $this->db->exec($this->db->insertIgnore() . ' INTO sync_locks (name, locked_until) VALUES (?, ?)', [$name, $now + $ttl]);
        return $n === 1;
    }

    public function releaseLock(string $name): void
    {
        $this->db->exec('DELETE FROM sync_locks WHERE name = ?', [$name]);
    }
}
