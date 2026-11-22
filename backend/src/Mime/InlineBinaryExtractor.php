<?php
declare(strict_types=1);

namespace Tincup\Mime;

/**
 * Finds yEnc and uuencoded binaries embedded in a (transfer-decoded, still raw bytes) text body,
 * decodes them, and replaces each block with a placeholder line.
 */
final class InlineBinaryExtractor
{
    /**
     * @return array{text:string, files: array<int, array{filename:string, data:string, crcOk:?bool}>}
     *         text keeps the original line endings; each block is replaced by "\x00ATTACHMENT:<n>\x00"
     *         where n is the index into files.
     */
    public static function extract(string $body): array
    {
        $files = [];
        if (!str_contains($body, '=ybegin') && !preg_match('/^begin [0-7]{3,4} /m', $body)) {
            return ['text' => $body, 'files' => []];
        }
        $lines = preg_split("/(?<=\n)/", $body); // keep line terminators
        $out = '';
        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            $line = $lines[$i];
            $bare = rtrim($line, "\r\n");

            if (str_starts_with($bare, '=ybegin ')) {
                $end = self::findLine($lines, $i + 1, static fn(string $l) => str_starts_with($l, '=yend'));
                if ($end !== null) {
                    $files[] = self::decodeYenc(array_slice($lines, $i, $end - $i + 1));
                    $out .= "\x00ATTACHMENT:" . (count($files) - 1) . "\x00" . self::eol($lines[$end]);
                    $i = $end;
                    continue;
                }
            } elseif (preg_match('/^begin [0-7]{3,4} (.+)$/', $bare, $m)) {
                $end = self::findLine($lines, $i + 1, static fn(string $l) => $l === 'end');
                if ($end !== null) {
                    $decoded = self::decodeUu(array_slice($lines, $i + 1, $end - $i - 1));
                    if ($decoded !== null) {
                        $files[] = ['filename' => self::safeName(trim($m[1])), 'data' => $decoded, 'crcOk' => null];
                        $out .= "\x00ATTACHMENT:" . (count($files) - 1) . "\x00" . self::eol($lines[$end]);
                        $i = $end;
                        continue;
                    }
                }
            }
            $out .= $line;
        }
        return ['text' => $out, 'files' => $files];
    }

    private static function eol(string $line): string
    {
        return str_ends_with($line, "\r\n") ? "\r\n" : (str_ends_with($line, "\n") ? "\n" : '');
    }

    private static function findLine(array $lines, int $from, callable $pred): ?int
    {
        $n = count($lines);
        for ($j = $from; $j < $n; $j++) {
            if ($pred(rtrim($lines[$j], "\r\n"))) {
                return $j;
            }
        }
        return null;
    }

    private static function safeName(string $name): string
    {
        $name = basename(str_replace('\\', '/', Charset::ensureUtf8(trim($name, " \"\t"))));
        return $name === '' ? 'attachment.bin' : $name;
    }

    /** @param string[] $lines from =ybegin to =yend inclusive */
    public static function decodeYenc(array $lines): array
    {
        $header = rtrim(array_shift($lines), "\r\n");
        $trailer = rtrim(array_pop($lines), "\r\n");
        $name = preg_match('/ name=(.*)$/', $header, $m) ? $m[1] : 'attachment.bin';
        if (isset($lines[0]) && str_starts_with($lines[0], '=ypart ')) {
            array_shift($lines);
        }
        $data = '';
        foreach ($lines as $line) {
            $line = rtrim($line, "\r\n");
            $len = strlen($line);
            for ($k = 0; $k < $len; $k++) {
                $c = ord($line[$k]);
                if ($c === 0x3D) { // '=' escape
                    $k++;
                    if ($k >= $len) {
                        break;
                    }
                    $c = ord($line[$k]) - 64;
                }
                $data .= chr(($c - 42 + 256) & 0xFF);
            }
        }
        $crcOk = null;
        if (preg_match('/\s(?:pcrc32|crc32)=([0-9a-fA-F]{1,8})/', $trailer, $cm)) {
            $crcOk = hexdec($cm[1]) === hexdec(hash('crc32b', $data));
        }
        return ['filename' => self::safeName($name), 'data' => $data, 'crcOk' => $crcOk];
    }

    /** @param string[] $lines encoded data lines (between "begin" and "end") */
    public static function decodeUu(array $lines): ?string
    {
        $data = '';
        foreach ($lines as $line) {
            $line = rtrim($line, "\r\n");
            if ($line === '' || $line === '`') {
                continue;
            }
            $n = (ord($line[0]) - 32) & 0x3F;
            if ($n === 0) {
                continue;
            }
            $bytes = '';
            $chars = substr($line, 1);
            for ($k = 0; strlen($bytes) < $n && $k < strlen($chars); $k += 4) {
                $q = [];
                for ($j = 0; $j < 4; $j++) {
                    $q[$j] = isset($chars[$k + $j]) ? ((ord($chars[$k + $j]) - 32) & 0x3F) : 0;
                }
                $bytes .= chr((($q[0] << 2) | ($q[1] >> 4)) & 0xFF);
                $bytes .= chr((($q[1] << 4) | ($q[2] >> 2)) & 0xFF);
                $bytes .= chr((($q[2] << 6) | $q[3]) & 0xFF);
            }
            $data .= substr($bytes, 0, $n);
        }
        return $data === '' ? null : $data;
    }
}
