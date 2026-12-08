<?php
declare(strict_types=1);

namespace Tincup\Mcp;

use Tincup\Api\Kernel;
use Tincup\Db\Db;
use Tincup\Mime\ArticleRenderer;
use Tincup\Service\ThreadSorter;

/**
 * The read-only MCP tools. They return compact plain text (cheaper for a model than JSON) and
 * never change the read state. Missing article bodies are downloaded (and cached) under the
 * mcp_fetch_budget time limit.
 */
final class NewsTools
{
    /** Max characters of one tool result (~15k tokens, below Claude Code's default MCP output limit). */
    public const OUTPUT_BUDGET = 60000;
    /** Max characters of one condensed body in article lists. */
    public const BODY_CHARS = 2500;
    private const NAMES = ['list_groups', 'get_new_articles', 'get_thread', 'get_article', 'search_articles'];

    private Db $db;
    /** @var array<int, array>|null subscribed groups by id, in display order */
    private ?array $groups = null;
    /** @var array<int, array> server rows by id */
    private array $servers = [];
    private float $fetchDeadline;
    /** @var string[] notes about body downloads, appended to the output */
    private array $notes = [];

    public function __construct(private readonly Kernel $k, private readonly int $userId)
    {
        $this->db = $k->app->db();
        $this->fetchDeadline = microtime(true) + (float)$k->app->config('mcp_fetch_budget', 15);
    }

    public static function definitions(): array
    {
        $readOnly = ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true];
        $groups = [
            'type' => 'array',
            'items' => ['type' => 'string'],
            'description' => 'Newsgroup names (exact, or a prefix with wildcard like "de.comp.*") or group ids. Default: all subscribed groups.',
        ];
        return [
            [
                'name' => 'list_groups',
                'title' => 'List newsgroups',
                'description' => 'Lists the subscribed newsgroups per news server with unread/total article counts and the time of the last sync (articles newer than that are not known yet).',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()],
                'annotations' => $readOnly,
            ],
            [
                'name' => 'get_new_articles',
                'title' => 'Get new articles',
                'description' => 'Returns new articles with their text, grouped by newsgroup and thread, for summarizing. '
                    . 'Without "since": all unread articles. With "since": all articles posted since then, read or not. '
                    . 'Bodies are condensed (quotes and signatures removed, long texts truncated). '
                    . 'When the result says more articles are available, call again with the given offset. '
                    . 'Article numbers like #123 can be passed to get_article / get_thread.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'groups' => $groups,
                        'since' => ['type' => 'string', 'description' => 'ISO date/time (2026-01-31, 2026-01-31T18:00) in UTC, or a period back from now: 12h, 3d, 2w'],
                        'includeBodies' => ['type' => 'boolean', 'description' => 'Include article texts (default true). false = headers only, for a quick overview of many articles.'],
                        'maxArticles' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 400, 'description' => 'Max articles per call (default 150; output is also limited by size)'],
                        'offset' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Skip this many articles (newest first) - for paging'],
                    ],
                ],
                'annotations' => $readOnly,
            ],
            [
                'name' => 'get_thread',
                'title' => 'Get thread',
                'description' => 'Returns a whole discussion thread (all cached articles, in reply order) with condensed texts. Identify it by any article number in it.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['articleId' => ['type' => 'integer', 'description' => 'Number of any article in the thread (#123 → 123)']],
                    'required' => ['articleId'],
                ],
                'annotations' => $readOnly,
            ],
            [
                'name' => 'get_article',
                'title' => 'Get article',
                'description' => 'Returns one article with its headers and complete text (including quoted text when full is true).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'articleId' => ['type' => 'integer', 'description' => 'Article number (#123 → 123)'],
                        'full' => ['type' => 'boolean', 'description' => 'true = unmodified text including quotes and signature (default false)'],
                    ],
                    'required' => ['articleId'],
                ],
                'annotations' => $readOnly,
            ],
            [
                'name' => 'search_articles',
                'title' => 'Search articles',
                'description' => 'Searches subjects and authors (and downloaded article texts) of the subscribed groups, newest first.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Text to search for (at least 2 characters, matched as a substring)'],
                        'groups' => $groups,
                        'bodies' => ['type' => 'boolean', 'description' => 'Also search article texts (default true)'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'description' => 'Max results (default 50)'],
                    ],
                    'required' => ['query'],
                ],
                'annotations' => $readOnly,
            ],
        ];
    }

    public function has(string $name): bool
    {
        return in_array($name, self::NAMES, true);
    }

    public function call(string $name, array $args): string
    {
        return match ($name) {
            'list_groups' => $this->listGroups(),
            'get_new_articles' => $this->newArticles($args),
            'get_thread' => $this->thread($args),
            'get_article' => $this->article($args),
            'search_articles' => $this->search($args),
        };
    }

    // ------------------------------------------------------------------ tools

    private function listGroups(): string
    {
        $groups = $this->groups();
        if ($groups === []) {
            return 'No subscribed newsgroups.';
        }
        $out = [];
        $serverId = null;
        foreach ($groups as $g) {
            if ($g['server_id'] !== $serverId) {
                $serverId = $g['server_id'];
                $s = $this->servers[$serverId];
                $out[] = ($out ? "\n" : '') . 'Server ' . ($s['name'] !== '' && $s['name'] !== $s['host'] ? "{$s['name']} ({$s['host']})" : $s['host'])
                    . ($s['from_email'] !== '' ? ' - you post as ' . trim("{$s['from_name']} <{$s['from_email']}>") : '')
                    . ', last sync ' . self::date($s['last_sync_at'] !== null ? (int)$s['last_sync_at'] : null)
                    . ($s['last_sync_error'] ? ' - last sync failed: ' . $s['last_sync_error'] : '');
            }
            $out[] = "- {$g['name']} (group {$g['id']}): {$g['unread']} unread of {$g['total']}, last sync " . self::date($g['last_sync_at'])
                . ($g['description'] ? " - {$g['description']}" : '');
        }
        return implode("\n", $out);
    }

    private function newArticles(array $args): string
    {
        $groups = $this->resolveGroups($args['groups'] ?? null);
        $since = isset($args['since']) && trim((string)$args['since']) !== '' ? self::parseSince((string)$args['since']) : null;
        $withBodies = self::boolArg($args, 'includeBodies', true);
        $max = max(1, min(400, (int)($args['maxArticles'] ?? 150)));
        $offset = max(0, (int)($args['offset'] ?? 0));
        $what = $since !== null ? 'articles since ' . self::date($since) : 'unread articles';
        if ($groups === []) {
            return 'No subscribed newsgroups.';
        }

        $params = array_keys($groups);
        $cond = 'ag.is_read = 0';
        if ($since !== null) {
            $cond = 'ag.date_utc >= ?';
            $params[] = $since;
        }
        $rows = $this->db->all(
            'SELECT a.id, a.server_id, a.message_id, a.subject, a.from_name, a.from_email, a.date_utc, a.refs,
                    a.parent_message_id, a.bytes, a.body_gone, ag.newsgroup_id, ag.root_message_id
             FROM article_groups ag JOIN articles a ON a.id = ag.article_id
             WHERE ag.newsgroup_id IN (' . Db::placeholders(count($groups)) . ") AND a.is_placeholder = 0 AND $cond
             ORDER BY ag.date_utc DESC, a.id DESC",
            $params
        );
        // Cross-posts: show each article once, in the first of its groups (subscription order)
        $order = array_flip(array_keys($groups));
        $byId = [];
        foreach ($rows as $r) {
            $id = (int)$r['id'];
            $gid = (int)$r['newsgroup_id'];
            if (!isset($byId[$id])) {
                $byId[$id] = $r + ['also' => []];
            } elseif ($order[$gid] < $order[(int)$byId[$id]['newsgroup_id']]) {
                $byId[$id]['also'][] = (int)$byId[$id]['newsgroup_id'];
                $byId[$id]['newsgroup_id'] = $gid;
            } else {
                $byId[$id]['also'][] = $gid;
            }
        }
        $total = count($byId);
        $groupNames = implode(', ', array_column($groups, 'name'));
        if ($total === 0) {
            return "No $what in $groupNames.\n" . $this->syncInfo($groups);
        }
        if ($offset >= $total) {
            return "Only $total $what - nothing left at offset $offset.";
        }
        $page = array_slice(array_values($byId), $offset, $max);
        if ($withBodies) {
            $this->loadBodies($page);
        }
        // Cut the page where the output budget runs out (newest first, so paging stays consistent)
        $size = 0;
        foreach ($page as $i => $a) {
            $size += 200 + ($withBodies ? mb_strlen($a['text'] ?? '') : 0);
            if ($size > self::OUTPUT_BUDGET && $i > 0) {
                $page = array_slice($page, 0, $i);
                break;
            }
        }
        $shown = count($page);
        $head = "$total $what in $groupNames" . ($shown < $total ? ' - showing ' . ($offset + 1) . '-' . ($offset + $shown) . ' (newest first)' : '') . '.';
        $out = [$head, $this->syncInfo($groups), ''];

        $parents = $this->parentAuthors($page);
        $byGroup = [];
        foreach ($page as $a) {
            $byGroup[(int)$a['newsgroup_id']][$a['root_message_id']][] = $a;
        }
        foreach ($groups as $gid => $g) {
            if (!isset($byGroup[$gid])) {
                continue;
            }
            $n = array_sum(array_map('count', $byGroup[$gid]));
            $out[] = "=== {$g['name']} ($n) ===";
            // Threads with the most recent activity first; articles in reply order inside a thread
            $threads = $byGroup[$gid];
            uasort($threads, static fn($x, $y) => max(array_column($y, 'date_utc')) <=> max(array_column($x, 'date_utc')));
            foreach ($threads as $articles) {
                $out[] = '';
                $out[] = $this->renderThread(array_reverse($articles), $parents, $withBodies);
            }
            $out[] = '';
        }
        if ($offset + $shown < $total) {
            $out[] = '>>> ' . ($total - $offset - $shown) . ' more articles available: call get_new_articles again with offset=' . ($offset + $shown) . ' (same other arguments).';
        }
        return $this->finish($out);
    }

    private function thread(array $args): string
    {
        $articleId = (int)($args['articleId'] ?? 0);
        $article = $this->k->articles->getArticle($this->userId, $articleId);
        $gid = (int)($this->db->value(
            'SELECT ag.newsgroup_id FROM article_groups ag JOIN newsgroups g ON g.id = ag.newsgroup_id
             WHERE ag.article_id = ? ORDER BY g.subscribed DESC, ag.newsgroup_id LIMIT 1',
            [$articleId]
        ) ?? 0);
        $rows = $this->db->all(
            'SELECT a.id, a.server_id, a.message_id, a.subject, a.from_name, a.from_email, a.date_utc, a.refs,
                    a.parent_message_id, a.bytes, a.body_gone, ag.newsgroup_id, ag.root_message_id, ag.is_read
             FROM article_groups ag JOIN articles a ON a.id = ag.article_id
             WHERE ag.newsgroup_id = ? AND ag.root_message_id = ? AND a.is_placeholder = 0
             ORDER BY ag.date_utc ASC, a.id ASC',
            [$gid, $article['root_message_id']]
        );
        if ($rows === []) {
            throw new ToolError("Article #$articleId is not part of a cached thread.");
        }
        $this->loadBodies($rows, 6000);
        $group = $this->db->value('SELECT name FROM newsgroups WHERE id = ?', [$gid]);
        $out = [count($rows) . " articles in this thread in $group (oldest first, in reply order):", ''];
        $out[] = $this->renderThread($rows, $this->parentAuthors($rows), true);
        return $this->finish($out);
    }

    private function article(array $args): string
    {
        $row = $this->k->articles->getArticle($this->userId, (int)($args['articleId'] ?? 0));
        $raw = $this->k->articles->raw($this->userId, $row); // cached, else fetched - never marks read
        $r = (new ArticleRenderer())->render($raw);
        $h = $r['headers'];
        $text = self::boolArg($args, 'full', false)
            ? preg_replace('/' . ArticleRenderer::MARKER . '\d+/u', '[attachment]', $r['text'])
            : ArticleText::condense($r['text'], 0);
        $groups = $this->db->column('SELECT g.name FROM article_groups ag JOIN newsgroups g ON g.id = ag.newsgroup_id WHERE ag.article_id = ?', [$row['id']]);
        $out = [
            "Article #{$row['id']}",
            'Subject: ' . ($h['subject'] !== '' ? $h['subject'] : $row['subject']),
            'From: ' . trim($row['from_name'] . ($row['from_email'] !== '' ? " <{$row['from_email']}>" : '')) . $this->youMarker($row),
            'Date: ' . self::date((int)$row['date_utc']),
            'Newsgroups: ' . implode(', ', $groups),
            'Message-ID: ' . $row['message_id'],
        ];
        if ($row['parent_message_id']) {
            $p = $this->db->one('SELECT id, from_name, from_email FROM articles WHERE server_id = ? AND message_id = ?', [$row['server_id'], $row['parent_message_id']]);
            $out[] = 'In reply to: ' . ($p ? "#{$p['id']} by " . self::author($p) : $row['parent_message_id']);
        }
        if ($r['attachments']) {
            $out[] = 'Attachments: ' . implode(', ', array_map(static fn($a) => ($a['filename'] ?: 'unnamed') . " ({$a['contentType']})", $r['attachments']));
        }
        $out[] = '';
        $out[] = $text !== '' ? $text : '(no own text - only quoted text)';
        return $this->finish($out);
    }

    private function search(array $args): string
    {
        $query = trim((string)($args['query'] ?? ''));
        $groupIds = isset($args['groups']) ? array_keys($this->resolveGroups($args['groups'])) : [];
        $limit = max(1, min(200, (int)($args['limit'] ?? 50)));
        $hits = $this->k->articles->search($this->userId, $query, $groupIds, self::boolArg($args, 'bodies', true), $limit);
        if ($hits === []) {
            return "No articles found for \"$query\".";
        }
        $out = [count($hits) . " articles found for \"$query\"" . (count($hits) >= $limit ? " (limit $limit reached)" : '') . ', newest first:', ''];
        foreach ($hits as $h) {
            $out[] = "#{$h['id']} " . self::date($h['date']) . " | {$h['groupName']} | {$h['fromName']} | {$h['subject']}";
            if ($h['snippet']) {
                $out[] = '    ' . $h['snippet'];
            }
        }
        return $this->finish($out);
    }

    // ------------------------------------------------------------------ helpers

    /** Subscribed groups of the user (with server info and counters), keyed by id. */
    private function groups(): array
    {
        if ($this->groups === null) {
            $this->groups = [];
            foreach ($this->db->all('SELECT * FROM servers WHERE user_id = ?', [$this->userId]) as $s) {
                $this->servers[(int)$s['id']] = $s;
            }
            foreach ($this->k->groups->subscribed($this->userId) as $g) {
                $this->groups[$g['id']] = [
                    'id' => $g['id'], 'server_id' => $g['serverId'], 'name' => $g['name'],
                    'description' => $g['description'], 'unread' => $g['unread'], 'total' => $g['total'],
                    'last_sync_at' => $g['lastSyncAt'],
                ];
            }
        }
        return $this->groups;
    }

    /**
     * Resolves the "groups" argument (names, "prefix.*" wildcards, ids; array or comma separated
     * string) to subscribed groups keyed by id, in subscription order. null = all.
     */
    private function resolveGroups(mixed $spec): array
    {
        $all = $this->groups();
        if ($spec === null || $spec === '' || $spec === []) {
            return $all;
        }
        $items = is_array($spec) ? $spec : explode(',', (string)$spec);
        $want = [];
        $unknown = [];
        foreach ($items as $item) {
            $item = trim((string)$item);
            if ($item === '') {
                continue;
            }
            $found = false;
            foreach ($all as $id => $g) {
                $name = strtolower($g['name']);
                $pattern = strtolower($item);
                $match = ctype_digit($item) ? $id === (int)$item
                    : (str_ends_with($pattern, '*') ? str_starts_with($name, rtrim($pattern, '*')) : $name === $pattern);
                if ($match) {
                    $want[$id] = true;
                    $found = true;
                }
            }
            if (!$found) {
                $unknown[] = $item;
            }
        }
        if ($unknown) {
            $names = array_column($all, 'name');
            throw new ToolError('Not a subscribed newsgroup: ' . implode(', ', $unknown) . '. Subscribed groups: '
                . (count($names) > 200 ? implode(', ', array_slice($names, 0, 200)) . ', …' : implode(', ', $names)));
        }
        return array_intersect_key($all, $want);
    }

    /** Parses an ISO date/time (UTC) or a period like 24h / 3d / 2w back from now. */
    public static function parseSince(string $since, ?int $now = null): int
    {
        $now ??= time();
        $since = trim($since);
        if (preg_match('/^(\d+)\s*(h|hours?|d|days?|w|weeks?)$/i', $since, $m)) {
            $unit = ['h' => 3600, 'd' => 86400, 'w' => 604800][strtolower($m[2][0])];
            return $now - (int)$m[1] * $unit;
        }
        if (preg_match('/^\d{9,11}$/', $since)) {
            return (int)$since;
        }
        try {
            return (new \DateTimeImmutable($since, new \DateTimeZone('UTC')))->getTimestamp();
        } catch (\Exception) {
            throw new ToolError("Cannot understand since=\"$since\". Use an ISO date such as 2026-01-31 or 2026-01-31T18:00, or a period like 24h, 3d, 2w.");
        }
    }

    /**
     * Adds a 'text' key (condensed body, or a note why there is none) to each article row,
     * downloading missing bodies while the time budget lasts.
     * @param array<int, array> $articles
     */
    private function loadBodies(array &$articles, int $maxChars = self::BODY_CHARS): void
    {
        $ids = array_map(static fn($a) => (int)$a['id'], $articles);
        $texts = $this->bodyTexts($ids);
        $missing = [];
        foreach ($articles as $a) {
            if (!isset($texts[(int)$a['id']]) && !(int)$a['body_gone']) {
                $missing[(int)$a['server_id']][] = $a;
            }
        }
        $this->groups(); // loads the server rows
        foreach ($missing as $serverId => $list) {
            if (!isset($this->servers[$serverId])) {
                continue;
            }
            $r = $this->k->bodies->fetchArticles($this->servers[$serverId], $list, $this->fetchDeadline);
            if ($r['error'] !== null) {
                $this->notes[] = "Could not download article texts from {$this->servers[$serverId]['host']}: {$r['error']}";
            }
        }
        $gone = [];
        if ($missing) {
            $missingIds = array_map(static fn($a) => (int)$a['id'], array_merge(...array_values($missing)));
            $texts += $this->bodyTexts($missingIds);
            foreach (array_chunk($missingIds, 500) as $chunk) {
                foreach ($this->db->column('SELECT id FROM articles WHERE body_gone = 1 AND id IN (' . Db::placeholders(count($chunk)) . ')', $chunk) as $id) {
                    $gone[(int)$id] = true;
                }
            }
        }
        $notFetched = 0;
        foreach ($articles as &$a) {
            $text = $texts[(int)$a['id']] ?? null;
            if ($text !== null) {
                $condensed = ArticleText::condense($text, $maxChars);
                $a['text'] = $condensed !== '' ? $condensed : '(no own text - only quoted text)';
            } elseif ((int)$a['body_gone'] || isset($gone[(int)$a['id']])) {
                $a['text'] = '(text no longer available on the server)';
            } else {
                $a['text'] = '(text not downloaded)';
                $notFetched++;
            }
        }
        unset($a);
        if ($notFetched) {
            $this->notes[] = "$notFetched article texts are not downloaded (download failed, ran out of time or article too large); calling again fetches more, get_article fetches a single one.";
        }
    }

    /** @param int[] $ids @return array<int, string> article id => rendered text */
    private function bodyTexts(array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($this->db->all('SELECT article_id, search_text FROM article_bodies WHERE article_id IN (' . Db::placeholders(count($chunk)) . ')', $chunk) as $r) {
                $out[(int)$r['article_id']] = (string)$r['search_text'];
            }
        }
        return $out;
    }

    /** @return array<string, array> "serverId message-id" => parent article row (id, from_name, from_email) */
    private function parentAuthors(array $articles): array
    {
        $byServer = [];
        foreach ($articles as $a) {
            if ($a['parent_message_id']) {
                $byServer[(int)$a['server_id']][$a['parent_message_id']] = true;
            }
        }
        $out = [];
        foreach ($byServer as $serverId => $msgIds) {
            foreach (array_chunk(array_keys($msgIds), 500) as $chunk) {
                $rows = $this->db->all(
                    'SELECT id, server_id, message_id, from_name, from_email FROM articles WHERE server_id = ? AND is_placeholder = 0 AND message_id IN (' . Db::placeholders(count($chunk)) . ')',
                    array_merge([$serverId], $chunk)
                );
                foreach ($rows as $r) {
                    $out[$r['server_id'] . ' ' . $r['message_id']] = $r;
                }
            }
        }
        return $out;
    }

    /** @param array<int, array> $articles of one thread, date ascending */
    private function renderThread(array $articles, array $parents, bool $withBodies): string
    {
        $sorted = ThreadSorter::sort($articles);
        $subject = self::baseSubject($sorted[0]['subject']);
        $out = ["--- Thread: $subject ---"];
        foreach ($sorted as $a) {
            $line = "#{$a['id']} " . self::author($a) . $this->youMarker($a) . ', ' . self::date((int)$a['date_utc']);
            $parent = $a['parent_message_id'] ? ($parents[$a['server_id'] . ' ' . $a['parent_message_id']] ?? null) : null;
            if ($parent) {
                $line .= ', reply to #' . $parent['id'] . ' ' . self::author($parent) . ($this->isOwn($parent) ? ' (reply to you)' : '');
            }
            if (self::baseSubject($a['subject']) !== $subject) {
                $line .= ' | Subject: ' . $a['subject'];
            }
            if (!empty($a['also'])) {
                $line .= ' | also in ' . implode(', ', array_map(fn($id) => $this->groups[$id]['name'] ?? '?', $a['also']));
            }
            if (isset($a['is_read']) && !(int)$a['is_read']) {
                $line .= ' | unread';
            }
            $out[] = $line;
            if ($withBodies) {
                $out[] = $a['text'];
                $out[] = '';
            }
        }
        return rtrim(implode("\n", $out));
    }

    private function syncInfo(array $groups): string
    {
        $times = array_filter(array_column($groups, 'last_sync_at'));
        if ($times === []) {
            return '(These groups have not been synced yet.)';
        }
        return '(Last sync: ' . self::date(min($times)) . (min($times) !== max($times) ? ' to ' . self::date(max($times)) : '') . '; newer articles are not known yet.)';
    }

    private function isOwn(array $article): bool
    {
        $this->groups();
        $mine = strtolower($this->servers[(int)($article['server_id'] ?? 0)]['from_email'] ?? '');
        return $mine !== '' && strtolower((string)$article['from_email']) === $mine;
    }

    private function youMarker(array $article): string
    {
        return $this->isOwn($article) ? ' (you)' : '';
    }

    /** @param string[] $lines */
    private function finish(array $lines): string
    {
        while ($lines !== [] && trim((string)end($lines)) === '') {
            array_pop($lines);
        }
        if ($this->notes) {
            $lines[] = '';
            array_push($lines, ...array_map(static fn($n) => "Note: $n", $this->notes));
        }
        $text = rtrim(implode("\n", $lines));
        if (mb_strlen($text) > self::OUTPUT_BUDGET + 5000) {
            $text = mb_substr($text, 0, self::OUTPUT_BUDGET) . "\n[… output truncated]";
        }
        return $text;
    }

    private static function author(array $a): string
    {
        $name = trim((string)$a['from_name']);
        return $name !== '' ? $name : ((string)$a['from_email'] ?: 'unknown');
    }

    private static function baseSubject(string $s): string
    {
        $s = trim(preg_replace('/^(\s*(re|aw|wg|fwd?|sv)(\[\d+\])?\s*:\s*)+/i', '', $s) ?? $s);
        return $s !== '' ? $s : '(no subject)';
    }

    private static function date(?int $ts): string
    {
        return $ts ? gmdate('Y-m-d H:i', $ts) . ' UTC' : 'never';
    }

    private static function boolArg(array $args, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $args)) {
            return $default;
        }
        return filter_var($args[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }
}
