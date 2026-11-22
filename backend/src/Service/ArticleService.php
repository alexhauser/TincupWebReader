<?php
declare(strict_types=1);

namespace Tincup\Service;

use Tincup\Db\Db;
use Tincup\Http\HttpException;
use Tincup\Mime\ArticleRenderer;
use Tincup\Nntp\NntpException;

final class ArticleService
{
    public function __construct(
        private readonly Db $db,
        private readonly ServerService $servers,
        private readonly GroupService $groups,
        private readonly ChangeLog $log,
    ) {
    }

    // ------------------------------------------------------------------ threads

    /**
     * Thread list of a group (one entry per thread root).
     * @param string $sort 'date' (thread start, newest first) | 'activity' (latest post, newest first)
     */
    public function threads(int $userId, int $groupId, bool $unreadOnly, string $sort, int $limit, int $offset): array
    {
        $this->groups->get($userId, $groupId);
        $order = $sort === 'activity' ? 'last_date' : 'first_date';
        $having = $unreadOnly ? 'HAVING SUM(CASE WHEN is_read = 0 THEN 1 ELSE 0 END) > 0' : '';
        $limit = max(1, min(500, $limit));
        $roots = $this->db->all(
            "SELECT root_message_id AS root, COUNT(*) AS total,
                    SUM(CASE WHEN is_read = 0 THEN 1 ELSE 0 END) AS unread,
                    MIN(date_utc) AS first_date, MAX(date_utc) AS last_date
             FROM article_groups WHERE newsgroup_id = ?
             GROUP BY root_message_id $having
             ORDER BY $order DESC, root_message_id
             LIMIT $limit OFFSET " . max(0, $offset),
            [$groupId]
        );
        $totalThreads = (int)$this->db->value("SELECT COUNT(*) FROM (SELECT root_message_id FROM article_groups WHERE newsgroup_id = ? GROUP BY root_message_id $having) t", [$groupId]);
        if ($roots === []) {
            return ['total' => $totalThreads, 'threads' => []];
        }
        // Find the display article for each thread: the root itself if present, else the oldest one.
        $rootIds = array_column($roots, 'root');
        $display = [];
        foreach (array_chunk($rootIds, 200) as $chunk) {
            $rows = $this->db->all(
                'SELECT a.id, a.message_id, a.subject, a.from_name, a.from_email, a.date_utc, a.has_attachment, ag.is_read, ag.root_message_id
                 FROM article_groups ag JOIN articles a ON a.id = ag.article_id
                 WHERE ag.newsgroup_id = ? AND ag.root_message_id IN (' . Db::placeholders(count($chunk)) . ')
                 ORDER BY ag.date_utc ASC, a.id ASC',
                array_merge([$groupId], $chunk)
            );
            foreach ($rows as $r) {
                $root = $r['root_message_id'];
                if (!isset($display[$root]) || ($r['message_id'] === $root && $display[$root]['message_id'] !== $root)) {
                    $display[$root] = $r;
                }
            }
        }
        $threads = [];
        foreach ($roots as $t) {
            $d = $display[$t['root']] ?? null;
            if ($d === null) {
                continue;
            }
            $threads[] = [
                'root' => $t['root'],
                'rootPresent' => $d['message_id'] === $t['root'],
                'articleId' => (int)$d['id'],
                'subject' => $d['subject'],
                'fromName' => $d['from_name'],
                'fromEmail' => $d['from_email'],
                'date' => (int)$d['date_utc'],
                'lastDate' => (int)$t['last_date'],
                'isRead' => (bool)$d['is_read'],
                'total' => (int)$t['total'],
                'unread' => (int)$t['unread'],
            ];
        }
        return ['total' => $totalThreads, 'threads' => $threads];
    }

    /** All articles of a thread in tree order with depth. */
    public function thread(int $userId, int $groupId, string $root): array
    {
        $this->groups->get($userId, $groupId);
        $rows = $this->db->all(
            'SELECT a.id, a.message_id, a.subject, a.from_name, a.from_email, a.date_utc, a.refs, a.parent_message_id,
                    a.has_attachment, a.is_placeholder, ag.is_read
             FROM article_groups ag JOIN articles a ON a.id = ag.article_id
             WHERE ag.newsgroup_id = ? AND ag.root_message_id = ?
             ORDER BY ag.date_utc ASC, a.id ASC',
            [$groupId, $root]
        );
        return array_map(static fn($r) => [
            'id' => (int)$r['id'],
            'messageId' => $r['message_id'],
            'subject' => $r['subject'],
            'fromName' => $r['from_name'],
            'fromEmail' => $r['from_email'],
            'date' => (int)$r['date_utc'],
            'parent' => $r['parent_message_id'],
            'isRead' => (bool)$r['is_read'],
            'hasAttachment' => (bool)$r['has_attachment'],
            'depth' => $r['depth'],
        ], ThreadSorter::sort($rows));
    }

    // ------------------------------------------------------------------ articles

    /** Loads an article row with its group membership, checking ownership. */
    public function getArticle(int $userId, int $articleId, ?int $groupId = null): array
    {
        $row = $this->db->one('SELECT a.* FROM articles a JOIN servers s ON s.id = a.server_id WHERE a.id = ? AND s.user_id = ?', [$articleId, $userId]);
        if (!$row) {
            throw new HttpException(404, 'article_not_found', 'Article not found');
        }
        return $row;
    }

    /** Returns the raw article, fetching it from the server if not cached. */
    public function raw(int $userId, array $article): string
    {
        $cached = $this->db->value('SELECT raw FROM article_bodies WHERE article_id = ?', [$article['id']]);
        if ($cached !== null) {
            return is_resource($cached) ? stream_get_contents($cached) : (string)$cached;
        }
        $server = $this->servers->get($userId, (int)$article['server_id']);
        $client = $this->servers->client($server, 30);
        try {
            $raw = $client->article($article['message_id']);
        } catch (NntpException $e) {
            throw new HttpException(502, 'nntp_error', $e->getMessage());
        } finally {
            $client->disconnect();
        }
        if ($raw === null) {
            throw new HttpException(404, 'article_gone', 'The article is no longer available on the server (it may have expired or been cancelled).');
        }
        $this->storeBody((int)$article['id'], $raw);
        return $raw;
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
            $this->db->exec('UPDATE articles SET has_attachment = ? WHERE id = ?', [$rendered['attachments'] ? 1 : 0, $articleId]);
        });
    }

    /** Full display model of an article. */
    public function show(int $userId, int $articleId, ?int $groupId, bool $preferHtml, bool $markRead, bool $refetch = false): array
    {
        $article = $this->getArticle($userId, $articleId);
        if ($refetch) {
            $this->db->exec('DELETE FROM article_bodies WHERE article_id = ?', [$articleId]);
        }
        $raw = $this->raw($userId, $article);
        $rendered = (new ArticleRenderer($preferHtml))->render($raw);
        if ($markRead) {
            $this->markArticles($userId, [$articleId], true);
        }
        $parent = null;
        if ($article['parent_message_id']) {
            $p = $this->db->one('SELECT id, from_name, date_utc FROM articles WHERE server_id = ? AND message_id = ?', [$article['server_id'], $article['parent_message_id']]);
            if ($p) {
                $parent = ['id' => (int)$p['id'], 'fromName' => $p['from_name'], 'date' => (int)$p['date_utc']];
            }
        }
        $groups = $this->db->all('SELECT g.id, g.name, ag.is_read FROM article_groups ag JOIN newsgroups g ON g.id = ag.newsgroup_id WHERE ag.article_id = ?', [$articleId]);
        return [
            'id' => (int)$article['id'],
            'serverId' => (int)$article['server_id'],
            'messageId' => $article['message_id'],
            'root' => $article['root_message_id'],
            'isRead' => $markRead || ($groups && (bool)$groups[0]['is_read']),
            'parent' => $parent,
            'groups' => array_map(static fn($g) => ['id' => (int)$g['id'], 'name' => $g['name']], $groups),
        ] + $rendered;
    }

    public function attachment(int $userId, int $articleId, int $index): array
    {
        $article = $this->getArticle($userId, $articleId);
        $raw = $this->raw($userId, $article);
        $a = (new ArticleRenderer())->attachment($raw, $index);
        if ($a === null) {
            throw new HttpException(404, 'attachment_not_found', 'Attachment not found');
        }
        return $a;
    }

    /** Removes the header of an article that is gone from the server (Android "Delete header"). */
    public function deleteLocal(int $userId, int $articleId): void
    {
        $article = $this->getArticle($userId, $articleId);
        $this->db->exec('DELETE FROM articles WHERE id = ?', [$article['id']]);
    }

    // ------------------------------------------------------------------ read state

    /** @param int[] $articleIds */
    public function markArticles(int $userId, array $articleIds, bool $read): int
    {
        $articleIds = array_values(array_unique(array_map('intval', $articleIds)));
        if ($articleIds === []) {
            return 0;
        }
        $n = 0;
        $msgIds = [];
        foreach (array_chunk($articleIds, 300) as $chunk) {
            // Restrict to the user's own articles
            $own = $this->db->all('SELECT a.id, a.server_id, a.message_id FROM articles a JOIN servers s ON s.id = a.server_id WHERE s.user_id = ? AND a.id IN (' . Db::placeholders(count($chunk)) . ')',
                array_merge([$userId], $chunk));
            if ($own === []) {
                continue;
            }
            $ids = array_map('intval', array_column($own, 'id'));
            $n += $this->db->exec('UPDATE article_groups SET is_read = ? WHERE is_read <> ? AND article_id IN (' . Db::placeholders(count($ids)) . ')',
                array_merge([$read ? 1 : 0, $read ? 1 : 0], $ids));
            foreach ($own as $o) {
                $msgIds[(int)$o['server_id']][] = $o['message_id'];
            }
        }
        if ($n > 0) {
            foreach ($msgIds as $serverId => $ids) {
                $this->log->record($userId, 'read', ['scope' => 'articles', 'serverId' => $serverId, 'messageIds' => $ids, 'read' => $read]);
            }
        }
        return $n;
    }

    public function markThread(int $userId, int $groupId, string $root, bool $read): int
    {
        $group = $this->groups->get($userId, $groupId);
        $ids = $this->db->column('SELECT article_id FROM article_groups WHERE newsgroup_id = ? AND root_message_id = ?', [$groupId, $root]);
        return $this->markArticles($userId, $ids, $read);
    }

    public function markGroup(int $userId, int $groupId, bool $read): int
    {
        $group = $this->groups->get($userId, $groupId);
        $now = time();
        $ids = $this->db->column('SELECT article_id FROM article_groups WHERE newsgroup_id = ? AND is_read = ?', [$groupId, $read ? 0 : 1]);
        $n = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $n += $this->db->exec('UPDATE article_groups SET is_read = ? WHERE article_id IN (' . Db::placeholders(count($chunk)) . ')',
                array_merge([$read ? 1 : 0], array_map('intval', $chunk)));
        }
        if ($n > 0) {
            $this->log->record($userId, 'read', ['scope' => 'group', 'serverId' => (int)$group['server_id'], 'group' => $group['name'], 'read' => $read, 'upTo' => $now]);
        }
        return $n;
    }

    public function markServer(int $userId, int $serverId, bool $read): int
    {
        $this->servers->get($userId, $serverId);
        $n = 0;
        foreach ($this->db->column('SELECT id FROM newsgroups WHERE server_id = ? AND subscribed = 1', [$serverId]) as $gid) {
            $n += $this->markGroup($userId, (int)$gid, $read);
        }
        return $n;
    }

    // ------------------------------------------------------------------ search

    /**
     * Searches cached headers (subject + from) and optionally cached bodies.
     * @param int[] $groupIds empty = all subscribed groups
     */
    public function search(int $userId, string $query, array $groupIds, bool $bodies, int $limit = 200): array
    {
        $query = trim($query);
        if (mb_strlen($query) < 2) {
            throw new HttpException(422, 'query_too_short', 'Please enter at least 2 characters');
        }
        $like = '%' . addcslashes($query, '%_\\') . '%';
        $where = 's.user_id = ? AND g.subscribed = 1';
        $params = [$userId];
        if ($groupIds) {
            $where .= ' AND g.id IN (' . Db::placeholders(count($groupIds)) . ')';
            array_push($params, ...array_map('intval', $groupIds));
        }
        $match = '(a.subject LIKE ? OR a.from_name LIKE ? OR a.from_email LIKE ?';
        array_push($params, $like, $like, $like);
        if ($bodies) {
            $match .= ' OR b.search_text LIKE ?';
            $params[] = $like;
        }
        $match .= ')';
        $rows = $this->db->all(
            'SELECT a.id, a.subject, a.from_name, a.date_utc, a.root_message_id, ag.is_read, g.id AS group_id, g.name AS group_name'
            . ($bodies ? ', b.search_text' : '') .
            ' FROM article_groups ag
              JOIN articles a ON a.id = ag.article_id
              JOIN newsgroups g ON g.id = ag.newsgroup_id
              JOIN servers s ON s.id = g.server_id '
            . ($bodies ? 'LEFT JOIN article_bodies b ON b.article_id = a.id ' : '') .
            "WHERE $where AND $match ORDER BY a.date_utc DESC LIMIT " . (int)$limit,
            $params
        );
        $out = [];
        foreach ($rows as $r) {
            $snippet = null;
            if ($bodies && !empty($r['search_text'])) {
                $pos = mb_stripos($r['search_text'], $query);
                if ($pos !== false) {
                    $start = max(0, $pos - 100);
                    $snippet = ($start > 0 ? '…' : '') . mb_substr($r['search_text'], $start, 250) . '…';
                    $snippet = preg_replace('/\s+/', ' ', $snippet);
                }
            }
            $out[] = [
                'id' => (int)$r['id'],
                'subject' => $r['subject'],
                'fromName' => $r['from_name'],
                'date' => (int)$r['date_utc'],
                'root' => $r['root_message_id'],
                'isRead' => (bool)$r['is_read'],
                'groupId' => (int)$r['group_id'],
                'groupName' => $r['group_name'],
                'snippet' => $snippet,
            ];
        }
        return $out;
    }

    /** Navigation helper: next unread article in the group (thread order), after the given article. */
    public function nextUnread(int $userId, int $groupId, ?int $afterArticleId): ?array
    {
        $this->groups->get($userId, $groupId);
        // Threads with unread articles, oldest thread start first is unnatural - use the list order (newest first)
        $threads = $this->threads($userId, $groupId, true, 'date', 500, 0)['threads'];
        $currentRoot = null;
        if ($afterArticleId) {
            $currentRoot = $this->db->value('SELECT root_message_id FROM articles WHERE id = ?', [$afterArticleId]);
        }
        // Look first in the current thread (after the current article), then in the following threads.
        if ($currentRoot) {
            $items = $this->thread($userId, $groupId, $currentRoot);
            $seen = false;
            foreach ($items as $it) {
                if ($seen && !$it['isRead']) {
                    return ['id' => $it['id'], 'root' => $currentRoot];
                }
                if ($it['id'] === $afterArticleId) {
                    $seen = true;
                }
            }
        }
        $startIdx = 0;
        if ($currentRoot) {
            foreach ($threads as $i => $t) {
                if ($t['root'] === $currentRoot) {
                    $startIdx = $i + 1;
                    break;
                }
            }
        }
        $ordered = array_merge(array_slice($threads, $startIdx), array_slice($threads, 0, $startIdx));
        foreach ($ordered as $t) {
            foreach ($this->thread($userId, $groupId, $t['root']) as $it) {
                if (!$it['isRead'] && $it['id'] !== $afterArticleId) {
                    return ['id' => $it['id'], 'root' => $t['root']];
                }
            }
        }
        return null;
    }
}
