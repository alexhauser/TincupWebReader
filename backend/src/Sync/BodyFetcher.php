<?php
declare(strict_types=1);

namespace Tincup\Sync;

use Tincup\Db\Db;
use Tincup\Mime\ArticleRenderer;
use Tincup\Nntp\NntpClient;
use Tincup\Nntp\NntpException;
use Tincup\Service\ServerService;

/**
 * Body cache: stores article bodies and downloads the missing bodies of cached headers in bulk
 * (newest first, under a time budget so it can run inside a web request or the URL cron).
 */
final class BodyFetcher
{
    private const BATCH = 50;

    /** @param int $maxBytes skip articles whose overview size exceeds this (0 = no limit) */
    public function __construct(private readonly Db $db, private readonly ServerService $servers, private readonly int $maxBytes = 0)
    {
    }

    public function storeBody(int $articleId, string $raw): void
    {
        $rendered = (new ArticleRenderer())->render($raw);
        $searchText = mb_substr($rendered['text'], 0, 200000);
        $this->db->transaction(function () use ($articleId, $raw, $searchText, $rendered) {
            $this->db->exec('DELETE FROM article_bodies WHERE article_id = ?', [$articleId]);
            $st = $this->db->pdo->prepare('INSERT INTO article_bodies (article_id, raw, search_text, fetched_at) VALUES (?, ?, ?, ?)');
            $st->bindValue(1, $articleId, \PDO::PARAM_INT);
            $st->bindValue(2, $raw, \PDO::PARAM_LOB);
            $st->bindValue(3, $searchText);
            $st->bindValue(4, time(), \PDO::PARAM_INT);
            $st->execute();
            $this->db->exec('UPDATE articles SET has_attachment = ?, body_gone = 0 WHERE id = ?', [$rendered['attachments'] ? 1 : 0, $articleId]);
        });
    }

    /** Marks an article whose body the server no longer has, so the bulk download skips it. */
    public function markGone(int $articleId): void
    {
        $this->db->exec('UPDATE articles SET body_gone = 1 WHERE id = ?', [$articleId]);
    }

    /**
     * Downloads missing bodies of a server's subscribed groups until the deadline.
     * @param int[]|null $groupIds limit to these groups
     * @param int $minDate only articles dated at or after this unix time (0 = all)
     * @return array{done:bool, fetched:int, gone:int, remaining:int, error:?string, locked?:bool}
     */
    public function fetchServer(array $server, float $deadline, ?array $groupIds = null, int $minDate = 0): array
    {
        $serverId = (int)$server['id'];
        $lockName = 'bodies:' . $serverId;
        $sync = new SyncService($this->db, $this->servers);
        if (!$sync->acquireLock($lockName, 600)) {
            return ['done' => false, 'fetched' => 0, 'gone' => 0, 'remaining' => $this->remaining($serverId, $groupIds, $minDate), 'error' => null, 'locked' => true];
        }
        $client = null;
        try {
            if ($this->pending($serverId, $groupIds, $minDate, 1) === []) {
                return ['done' => true, 'fetched' => 0, 'gone' => 0, 'remaining' => 0, 'error' => null];
            }
            $client = $this->servers->client($server, 30);
            $client->connect();
            return $this->fetchWith($client, $serverId, $deadline, $groupIds, $minDate);
        } catch (\Throwable $e) {
            return ['done' => true, 'fetched' => 0, 'gone' => 0, 'remaining' => $this->remaining($serverId, $groupIds, $minDate), 'error' => $e->getMessage()];
        } finally {
            $client?->disconnect();
            $sync->releaseLock($lockName);
        }
    }

    /**
     * Downloads missing bodies over an already connected client.
     * @param int[]|null $groupIds
     * @return array{done:bool, fetched:int, gone:int, remaining:int, error:?string}
     */
    public function fetchWith(NntpClient $client, int $serverId, float $deadline, ?array $groupIds = null, int $minDate = 0): array
    {
        $result = ['done' => true, 'fetched' => 0, 'gone' => 0, 'remaining' => 0, 'error' => null];
        try {
            while (true) {
                $rows = $this->pending($serverId, $groupIds, $minDate, self::BATCH);
                if ($rows === []) {
                    break;
                }
                foreach ($rows as $row) {
                    if (microtime(true) >= $deadline) {
                        $result['done'] = false;
                        break 2;
                    }
                    $raw = $client->article($row['message_id']);
                    if ($raw === null) {
                        $this->markGone((int)$row['id']);
                        $result['gone']++;
                        continue;
                    }
                    try {
                        $this->storeBody((int)$row['id'], $raw);
                        $result['fetched']++;
                    } catch (\PDOException $e) {
                        // E.g. an article larger than the database accepts: skip it instead of
                        // failing on it in every run.
                        $this->markGone((int)$row['id']);
                        $result['gone']++;
                        $result['error'] = $e->getMessage();
                    }
                }
            }
        } catch (NntpException $e) {
            // Stop instead of retrying the same article over and over.
            $result['error'] = $e->getMessage();
        }
        $result['remaining'] = $this->remaining($serverId, $groupIds, $minDate);
        return $result;
    }

    /**
     * Downloads the bodies of specific articles of one server (in the given order) until the deadline.
     * Articles above the size limit are skipped. Opens its own connection only if there is work.
     * @param array<int, array{id:int|string, message_id:string, bytes?:int|string}> $articles
     * @return array{fetched:int, gone:int, error:?string}
     */
    public function fetchArticles(array $server, array $articles, float $deadline): array
    {
        $result = ['fetched' => 0, 'gone' => 0, 'error' => null];
        if ($this->maxBytes > 0) {
            $articles = array_filter($articles, fn($a) => (int)($a['bytes'] ?? 0) <= $this->maxBytes);
        }
        $remaining = $deadline - microtime(true);
        if ($articles === [] || $remaining < 1) {
            return $result;
        }
        $client = $this->servers->client($server, (int)max(3, min(30, ceil($remaining))));
        try {
            $client->connect();
            foreach ($articles as $a) {
                if (microtime(true) >= $deadline) {
                    break;
                }
                $raw = $client->article($a['message_id']);
                if ($raw === null) {
                    $this->markGone((int)$a['id']);
                    $result['gone']++;
                    continue;
                }
                $this->storeBody((int)$a['id'], $raw);
                $result['fetched']++;
            }
        } catch (\Throwable $e) {
            $result['error'] = $e->getMessage();
        } finally {
            $client->disconnect();
        }
        return $result;
    }

    /** Number of articles whose body is still missing. @param int[]|null $groupIds */
    public function remaining(int $serverId, ?array $groupIds = null, int $minDate = 0): int
    {
        [$where, $params] = $this->pendingWhere($serverId, $groupIds, $minDate);
        if ($where === null) {
            return 0;
        }
        return (int)$this->db->value("SELECT COUNT(DISTINCT a.id) $where", $params);
    }

    /** @param int[]|null $groupIds @return array<int, array{id:int|string, message_id:string}> */
    private function pending(int $serverId, ?array $groupIds, int $minDate, int $limit): array
    {
        [$where, $params] = $this->pendingWhere($serverId, $groupIds, $minDate);
        if ($where === null) {
            return [];
        }
        return $this->db->all("SELECT DISTINCT a.id, a.message_id, a.date_utc $where ORDER BY a.date_utc DESC, a.id DESC LIMIT $limit", $params);
    }

    /** @param int[]|null $groupIds @return array{0:?string, 1:array} */
    private function pendingWhere(int $serverId, ?array $groupIds, int $minDate): array
    {
        $sql = 'FROM article_groups ag
                JOIN newsgroups g ON g.id = ag.newsgroup_id
                JOIN articles a ON a.id = ag.article_id
                LEFT JOIN article_bodies b ON b.article_id = a.id
                WHERE g.server_id = ? AND g.subscribed = 1 AND b.article_id IS NULL AND a.body_gone = 0';
        $params = [$serverId];
        if ($groupIds !== null) {
            if ($groupIds === []) {
                return [null, []];
            }
            $sql .= ' AND g.id IN (' . Db::placeholders(count($groupIds)) . ')';
            array_push($params, ...array_map('intval', $groupIds));
        }
        if ($this->maxBytes > 0) {
            $sql .= ' AND a.bytes <= ?';
            $params[] = $this->maxBytes;
        }
        if ($minDate > 0) {
            $sql .= ' AND a.date_utc >= ?';
            $params[] = $minDate;
        }
        return [$sql, $params];
    }
}
