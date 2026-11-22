<?php
declare(strict_types=1);

namespace Tincup\Mime;

final class Charset
{
    private static ?array $mbEncodings = null;

    private const ALIASES = [
        'latin1' => 'Windows-1252',
        'latin-1' => 'Windows-1252',
        'iso-8859-1' => 'Windows-1252', // Windows-1252 is a superset that is what senders usually mean
        'iso8859-1' => 'Windows-1252',
        'us-ascii' => 'Windows-1252',
        'ascii' => 'Windows-1252',
        'ansi_x3.4-1968' => 'Windows-1252',
        'cp1252' => 'Windows-1252',
        'x-user-defined' => 'Windows-1252',
        'unknown-8bit' => 'Windows-1252',
        'x-unknown' => 'Windows-1252',
        'utf8' => 'UTF-8',
        'iso-8859-15' => 'ISO-8859-15',
        'ks_c_5601-1987' => 'UHC',
        'gb2312' => 'CP936',
        'x-mac-roman' => 'macintosh',
    ];

    /** Converts bytes in the given charset to valid UTF-8. Unknown charsets fall back to a heuristic. */
    public static function toUtf8(string $bytes, ?string $charset): string
    {
        if ($bytes === '') {
            return '';
        }
        $charset = $charset === null ? '' : strtolower(trim($charset, " \t\"'"));
        // RFC 2231 language suffix (e.g. "utf-8*en")
        if (($p = strpos($charset, '*')) !== false) {
            $charset = substr($charset, 0, $p);
        }

        if ($charset === '' || $charset === 'utf-8' || $charset === 'utf8') {
            if (mb_check_encoding($bytes, 'UTF-8')) {
                return $bytes;
            }
            if ($charset === '') {
                return self::convert($bytes, 'Windows-1252');
            }
            return mb_scrub($bytes, 'UTF-8');
        }

        // Pure ASCII needs no conversion in any ASCII-compatible charset.
        if (!preg_match('/[\x80-\xff]/', $bytes) && !str_starts_with($charset, 'utf-16') && !str_starts_with($charset, 'utf-7')) {
            return $bytes;
        }

        $target = self::ALIASES[$charset] ?? $charset;
        $result = self::convert($bytes, $target);
        return $result;
    }

    /** Ensures a string of unknown provenance (e.g. raw 8-bit header) is valid UTF-8. */
    public static function ensureUtf8(string $value): string
    {
        if (mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }
        return self::convert($value, 'Windows-1252');
    }

    private static function convert(string $bytes, string $from): string
    {
        if (self::isMbSupported($from)) {
            $r = @mb_convert_encoding($bytes, 'UTF-8', $from);
            if (is_string($r)) {
                return mb_scrub($r, 'UTF-8');
            }
        }
        $r = @iconv($from, 'UTF-8//IGNORE', $bytes);
        if (is_string($r) && $r !== '') {
            return mb_scrub($r, 'UTF-8');
        }
        // Last resort
        if (mb_check_encoding($bytes, 'UTF-8')) {
            return $bytes;
        }
        return mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
    }

    private static function isMbSupported(string $enc): bool
    {
        if (self::$mbEncodings === null) {
            self::$mbEncodings = [];
            foreach (mb_list_encodings() as $e) {
                // Skip pseudo-encodings (deprecated in mbstring, never valid MIME charsets)
                if (in_array(strtolower($e), ['base64', 'uuencode', 'html-entities', 'quoted-printable', 'qprint', '7bit', '8bit', 'pass', 'wchar', 'byte2be', 'byte2le', 'byte4be', 'byte4le'], true)) {
                    continue;
                }
                self::$mbEncodings[strtolower($e)] = true;
                foreach (mb_encoding_aliases($e) as $a) {
                    self::$mbEncodings[strtolower($a)] = true;
                }
            }
        }
        return isset(self::$mbEncodings[strtolower($enc)]);
    }
}
