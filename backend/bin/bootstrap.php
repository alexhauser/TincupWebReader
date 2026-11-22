<?php
declare(strict_types=1);

// Shared bootstrap for CLI scripts.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}
require dirname(__DIR__) . '/vendor/autoload.php';

function tincup_app(): \Tincup\App
{
    return \Tincup\App::fromConfigFile(getenv('TINCUP_CONFIG') ?: null);
}

/** Parses --key=value / --flag arguments. */
function tincup_args(array $argv): array
{
    $out = [];
    foreach (array_slice($argv, 1) as $a) {
        if (preg_match('/^--([\w-]+)(?:=(.*))?$/s', $a, $m)) {
            $out[$m[1]] = $m[2] ?? true;
        } else {
            $out[] = $a;
        }
    }
    return $out;
}

function tincup_prompt(string $label, bool $hidden = false): string
{
    fwrite(STDOUT, $label);
    $unix = DIRECTORY_SEPARATOR === '/' && function_exists('shell_exec') && stream_isatty(STDIN);
    if ($hidden && $unix) {
        shell_exec('stty -echo');
        $v = fgets(STDIN);
        shell_exec('stty echo');
        fwrite(STDOUT, "\n");
    } else {
        $v = fgets(STDIN);
    }
    return trim((string)$v);
}
