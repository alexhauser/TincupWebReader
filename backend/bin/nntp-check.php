<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

// Connectivity check (needs neither config file nor database).
// Usage: php bin/nntp-check.php --host=news.example.com [--port=563] [--security=tls|starttls|none]
//                               [--user=name] [--group=alt.test] [--insecure]
// The password is read from the NNTP_PASSWORD environment variable when --user is given.
$a = tincup_args($argv);
if (empty($a['host'])) {
    fwrite(STDERR, "Usage: php bin/nntp-check.php --host=news.example.com [--port=563] [--security=tls|starttls|none] [--user=name] [--group=name] [--insecure]\n");
    exit(2);
}
$security = (string)($a['security'] ?? 'tls');
$cfg = new \Tincup\Nntp\ServerConfig(
    (string)$a['host'],
    (int)($a['port'] ?? ($security === 'tls' ? 563 : 119)),
    $security,
    isset($a['insecure']),
    isset($a['user']) ? (string)$a['user'] : null,
    getenv('NNTP_PASSWORD') ?: null,
    15
);
$c = new \Tincup\Nntp\NntpClient($cfg);
$t = microtime(true);
try {
    $c->connect();
    printf("Connected to %s:%d (%s) in %.0f ms, posting %s\n", $cfg->host, $cfg->port, $security,
        (microtime(true) - $t) * 1000, $c->isPostingAllowed() ? 'allowed' : 'not allowed');
    echo 'Capabilities: ', implode(', ', array_keys($c->capabilities())), "\n";
    echo 'Overview format: ', implode(' ', $c->overviewFormat()), "\n";
    if (!empty($a['group'])) {
        $g = $c->group((string)$a['group']);
        printf("Group %s: %d articles (%d-%d)\n", $a['group'], $g['count'], $g['low'], $g['high']);
        foreach ($c->over(max($g['low'], $g['high'] - 4), $g['high']) as $r) {
            printf("  #%d %s | %s\n", $r['number'], \Tincup\Mime\Headers::decode($r['subject']),
                \Tincup\Mime\Headers::parseAddress($r['from'])['name']);
        }
    }
    $c->disconnect();
    echo "OK\n";
} catch (\Throwable $e) {
    fwrite(STDERR, 'FAILED: ' . $e->getMessage() . "\n");
    exit(1);
}
