<?php
declare(strict_types=1);

namespace Tincup\Sync;

use Tincup\Db\Db;

/** Cache retention: removes old read headers, orphaned articles and old bodies. */
final class Purger
{
    public function __construct(private readonly Db $db)
    {
    }

    /** @return array{groupEntries:int, articles:int, bodies:int} */
    public function purge(int $retentionDays, int $bodyRetentionDays): array
    {
        $now = time();
        $result = ['groupEntries' => 0, 'articles' => 0, 'bodies' => 0];
        if ($retentionDays > 0) {
            // Read articles older than the retention period. Unread articles are kept.
            $result['groupEntries'] = $this->db->exec('DELETE FROM article_groups WHERE is_read = 1 AND date_utc > 0 AND date_utc < ?', [$now - $retentionDays * 86400]);
            $result['articles'] = $this->db->exec('DELETE FROM articles WHERE NOT EXISTS (SELECT 1 FROM article_groups ag WHERE ag.article_id = articles.id)');
        }
        if ($bodyRetentionDays > 0) {
            $result['bodies'] = $this->db->exec('DELETE FROM article_bodies WHERE fetched_at < ?', [$now - $bodyRetentionDays * 86400]);
        }
        $this->db->exec('DELETE FROM sessions WHERE expires_at < ?', [$now]);
        $this->db->exec('DELETE FROM login_attempts WHERE created_at < ?', [$now - 86400]);
        $this->db->exec('DELETE FROM change_log WHERE created_at < ?', [$now - 90 * 86400]);
        return $result;
    }
}
