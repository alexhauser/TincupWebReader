<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

// Cron job: syncs all servers whose sync interval has elapsed and purges old cache data.
// Recommended: run every 5-10 minutes, e.g.   */5 * * * *  php /path/to/app/bin/sync.php
// Hosts without shell/CLI cron can call  https://<site>/api/cron?token=<cron_token>  instead.
// Options: --all (ignore intervals), --budget=<seconds> (default 240), --verbose
$args = tincup_args($argv);
$budget = (int)($args['budget'] ?? 240);
@set_time_limit($budget + 60);
$verbose = isset($args['verbose']);
(new \Tincup\Sync\CronRunner(tincup_app()))->run($budget, isset($args['all']), static function (string $line) use ($verbose) {
    if ($verbose || str_contains($line, 'ERROR')) {
        echo $line, "\n";
    }
});
