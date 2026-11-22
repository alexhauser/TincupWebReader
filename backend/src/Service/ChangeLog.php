<?php
declare(strict_types=1);

namespace Tincup\Service;

use Tincup\Db\Db;

/**
 * Per-user ordered log of state changes (servers, subscriptions, read state, prefs).
 * Clients (e.g. the Android app) can replay it via GET /api/sync/changes?since=<seq>.
 */
final class ChangeLog
{
    public const KEEP_DAYS = 90;

    public function __construct(private readonly Db $db)
    {
    }

    public function record(int $userId, string $entity, array $payload): int
    {
        return $this->db->transaction(function () use ($userId, $entity, $payload) {
            $this->db->exec('UPDATE users SET change_seq = change_seq + 1 WHERE id = ?', [$userId]);
            $seq = (int)$this->db->value('SELECT change_seq FROM users WHERE id = ?', [$userId]);
            $this->db->insert('change_log', [
                'user_id' => $userId,
                'seq' => $seq,
                'entity' => $entity,
                'payload' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'created_at' => time(),
            ]);
            return $seq;
        });
    }

    public function currentSeq(int $userId): int
    {
        return (int)$this->db->value('SELECT change_seq FROM users WHERE id = ?', [$userId]);
    }

    /** @return array{seq:int, changes: array, complete: bool, reset: bool} */
    public function since(int $userId, int $since, int $limit = 500): array
    {
        $current = $this->currentSeq($userId);
        $oldest = $this->db->value('SELECT MIN(seq) FROM change_log WHERE user_id = ?', [$userId]);
        // If the client is older than what we keep, it must do a full resync.
        $reset = $since > 0 && $oldest !== null && $since < (int)$oldest - 1;
        $rows = $this->db->all('SELECT seq, entity, payload, created_at FROM change_log WHERE user_id = ? AND seq > ? ORDER BY seq LIMIT ' . (int)$limit, [$userId, $since]);
        $changes = array_map(static fn($r) => [
            'seq' => (int)$r['seq'],
            'entity' => $r['entity'],
            'data' => json_decode($r['payload'], true),
            'at' => (int)$r['created_at'],
        ], $rows);
        $last = $changes ? end($changes)['seq'] : $current;
        return ['seq' => $last, 'current' => $current, 'changes' => $changes, 'complete' => $last >= $current, 'reset' => $reset];
    }

    public function purge(): void
    {
        $this->db->exec('DELETE FROM change_log WHERE created_at < ?', [time() - self::KEEP_DAYS * 86400]);
    }
}
