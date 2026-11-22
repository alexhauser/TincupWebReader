<?php
declare(strict_types=1);

// Minimal fake NNTP server for client tests. Usage: php fake_nntp_server.php <port-file>
// Writes the chosen port to <port-file>, serves a single connection, then exits.
$portFile = $argv[1];
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (!$server) {
    fwrite(STDERR, "listen failed: $errstr\n");
    exit(1);
}
$name = stream_socket_get_name($server, false);
file_put_contents($portFile, substr($name, strrpos($name, ':') + 1));

$conn = stream_socket_accept($server, 20);
if (!$conn) {
    exit(1);
}
$send = static function (string $s) use ($conn) {
    fwrite($conn, $s);
};
$send("200 fake server ready\r\n");
$authed = false;
$user = null;

while (($line = fgets($conn)) !== false) {
    $cmd = rtrim($line, "\r\n");
    $upper = strtoupper($cmd);
    if ($upper === 'QUIT') {
        $send("205 bye\r\n");
        break;
    }
    if ($upper === 'MODE READER') {
        $send("200 reader mode\r\n");
    } elseif (str_starts_with($upper, 'AUTHINFO USER ')) {
        $user = substr($cmd, 14);
        $send("381 password required\r\n");
    } elseif (str_starts_with($upper, 'AUTHINFO PASS ')) {
        if ($user === 'alice' && substr($cmd, 14) === 's3cret') {
            $authed = true;
            $send("281 ok\r\n");
        } else {
            $send("481 rejected\r\n");
        }
    } elseif (!$authed) {
        $send("480 authentication required\r\n");
    } elseif ($upper === 'CAPABILITIES') {
        $send("101 caps\r\nVERSION 2\r\nREADER\r\nOVER\r\nPOST\r\n.\r\n");
    } elseif ($upper === 'LIST OVERVIEW.FMT') {
        // Non-default order to verify that the client honours it
        $send("215 fmt\r\nSubject:\r\nFrom:\r\nDate:\r\nMessage-ID:\r\nReferences:\r\nBytes:\r\nLines:\r\nXref:full\r\n.\r\n");
    } elseif ($upper === 'LIST' || $upper === 'LIST ACTIVE') {
        $send("215 list\r\nalt.test 20 10 y\r\nde.test 5 1 m\r\n.\r\n");
    } elseif (str_starts_with($upper, 'GROUP ')) {
        $g = substr($cmd, 6);
        $send($g === 'alt.test' ? "211 11 10 20 alt.test\r\n" : "411 no such group\r\n");
    } elseif (str_starts_with($upper, 'OVER ')) {
        $send("224 overview\r\n"
            . "10\tHello\tA <a@x>\tMon, 1 Jan 2024 10:00:00 +0000\t<1@x>\t\t100\t5\tXref: s alt.test:10\r\n"
            . "11\tRe: Hello\tB <b@x>\tMon, 1 Jan 2024 11:00:00 +0000\t<2@x>\t<1@x>\t120\t6\tXref: s alt.test:11\r\n"
            . ".\r\n");
    } elseif (str_starts_with($upper, 'ARTICLE ')) {
        $id = substr($cmd, 8);
        if ($id === '<1@x>') {
            $send("220 0 <1@x>\r\nFrom: A <a@x>\r\nSubject: Hello\r\nMessage-ID: <1@x>\r\n\r\nLine one\r\n..dot line\r\n.\r\n");
        } else {
            $send("430 no such article\r\n");
        }
    } elseif ($upper === 'POST') {
        $send("340 send article\r\n");
        $article = '';
        while (($l = fgets($conn)) !== false && $l !== ".\r\n") {
            $article .= $l;
        }
        file_put_contents($portFile . '.posted', $article);
        $send("240 article received\r\n");
    } else {
        $send("500 unknown command\r\n");
    }
}
fclose($conn);
