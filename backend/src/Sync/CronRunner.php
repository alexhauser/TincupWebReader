<?php
declare(strict_types=1);

namespace Tincup\Sync;

use Tincup\App;
use Tincup\Service\ChangeLog;
use Tincup\Service\ServerService;

/**
 * One cron run: syncs every server whose sync interval has elapsed (oldest first) until the time
 * budget is used up, spends the remaining time downloading missing article bodies of servers with
 * `download_bodies` enabled, then purges old cache data once a day. Used by bin/sync.php (CLI cron)
 * and by GET /api/cron (URL cron, for hosts without shell access).
 */
final class CronRunner
{
    public function __construct(private readonly App $app)
    {
    }

    /**
     * @param callable(string):void|null $log
     * @return array{locked:bool, servers:array<int,array>, bodies:array<int,array>, purged:?array, seconds:float}
     */
    public function run(int $budget, bool $all = false, ?callable $log = null): array
    {
        $started = microtime(true);
        $db = $this->app->db();
        $servers = new ServerService($this->app, new ChangeLog($db));
        $sync = new SyncService($db, $servers);
        $bodies = new BodyFetcher($db, $servers, (int)$this->app->config('body_prefetch_max_bytes'));
        $deadline = $started + $budget;
        $out = ['locked' => false, 'servers' => [], 'bodies' => [], 'purged' => null, 'seconds' => 0.0];

        if (!$sync->acquireLock('cron', $budget + 60)) {
            $log && $log('Another sync run is active.');
            $out['locked'] = true;
            return $out;
        }
        try {
            $now = time();
            $rows = $db->all('SELECT s.* FROM servers s JOIN users u ON u.id = s.user_id
                              WHERE u.disabled = 0 AND s.sync_enabled = 1 ORDER BY COALESCE(s.last_sync_at, 0)');
            foreach ($rows as $server) {
                $due = $all
                    || $server['last_sync_at'] === null
                    || $now - (int)$server['last_sync_at'] >= (int)$server['sync_interval'] * 60 - 30;
                if (!$due) {
                    continue;
                }
                if (microtime(true) >= $deadline) {
                    break;
                }
                $r = $sync->syncServer($server, $deadline);
                $out['servers'][] = ['id' => (int)$server['id'], 'newArticles' => $r['newArticles'], 'done' => $r['done'], 'error' => $r['error']];
                $log && $log(sprintf('[%s] server #%d %s: %d new%s%s', gmdate('c'), $server['id'], $server['host'], $r['newArticles'],
                    $r['done'] ? '' : ' (incomplete)', $r['error'] ? ' ERROR: ' . $r['error'] : ''));
            }
            // Bodies: only articles within the body retention period, otherwise purged bodies would
            // be downloaded again by the next run.
            $bodyDays = (int)$this->app->config('body_retention_days');
            $minDate = $bodyDays > 0 ? $now - $bodyDays * 86400 : 0;
            foreach ($rows as $server) {
                if (!(int)($server['download_bodies'] ?? 0)) {
                    continue;
                }
                if (microtime(true) >= $deadline) {
                    break;
                }
                $r = $bodies->fetchServer($server, $deadline, null, $minDate);
                $out['bodies'][] = ['id' => (int)$server['id']] + $r;
                if ($r['fetched'] || $r['gone'] || $r['error']) {
                    $log && $log(sprintf('[%s] server #%d %s: %d bodies, %d gone, %d remaining%s', gmdate('c'), $server['id'], $server['host'],
                        $r['fetched'], $r['gone'], $r['remaining'], $r['error'] ? ' ERROR: ' . $r['error'] : ''));
                }
            }
            if ($sync->acquireLock('purge', 86400)) {
                $out['purged'] = (new Purger($db))->purge((int)$this->app->config('retention_days'), (int)$this->app->config('body_retention_days'));
                $log && $log('Purged: ' . json_encode($out['purged']));
            }
        } finally {
            $sync->releaseLock('cron');
        }
        $out['seconds'] = round(microtime(true) - $started, 2);
        return $out;
    }

    /** Budget for a run triggered over HTTP: configured value, capped below max_execution_time. */
    public static function webBudget(App $app): int
    {
        $budget = (int)$app->config('cron_budget', 45);
        $max = (int)ini_get('max_execution_time');
        if ($max > 0) {
            @set_time_limit($budget + 30);
            $max = (int)ini_get('max_execution_time');
            if ($max > 0 && $max < $budget + 10) {
                $budget = max(5, $max - 10);
            }
        }
        return $budget;
    }
}
