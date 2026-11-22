<?php
declare(strict_types=1);

namespace Tincup\Mime;

/**
 * Header helpers: splitting header/body, unfolding, RFC 2047 encoded words, parameters, addresses, dates.
 */
final class Headers
{
    /** @return array{0:string,1:string} [header block, body] */
    public static function splitMessage(string $raw): array
    {
        // Normalise bare LF to CRLF so the rest of the code can rely on CRLF.
        if (str_contains($raw, "\n") && !str_contains($raw, "\r\n")) {
            $raw = str_replace("\n", "\r\n", $raw);
        }
        if (str_starts_with($raw, "\r\n")) {
            return ['', substr($raw, 2)];
        }
        $pos = strpos($raw, "\r\n\r\n");
        if ($pos === false) {
            return [$raw, ''];
        }
        return [substr($raw, 0, $pos), substr($raw, $pos + 4)];
    }

    /**
     * Parses a raw header block into an ordered list of [name, rawValue] pairs.
     * @return array<int, array{0:string,1:string}>
     */
    public static function parseList(string $block): array
    {
        $block = preg_replace("/\r?\n[ \t]+/", ' ', $block);
        $out = [];
        foreach (preg_split("/\r?\n/", $block) as $line) {
            $colon = strpos($line, ':');
            if ($colon === false || $colon === 0) {
                continue;
            }
            $name = trim(substr($line, 0, $colon));
            if ($name === '' || preg_match('/\s/', $name)) {
                continue;
            }
            $out[] = [$name, trim(substr($line, $colon + 1))];
        }
        return $out;
    }

    /**
     * Parses a raw header block into a map lowercase name => raw value (first occurrence wins).
     * @return array<string,string>
     */
    public static function parse(string $block): array
    {
        $map = [];
        foreach (self::parseList($block) as [$name, $value]) {
            $key = strtolower($name);
            if (!isset($map[$key])) {
                $map[$key] = $value;
            }
        }
        return $map;
    }

    /** Decodes RFC 2047 encoded words and makes sure the result is valid UTF-8. */
    public static function decode(string $value): string
    {
        if (!str_contains($value, '=?')) {
            return Charset::ensureUtf8($value);
        }
        // Whitespace between two adjacent encoded words must be ignored.
        $value = preg_replace('/(=\?[^?\s]+\?[bBqQ]\?[^?\s]*\?=)\s+(?==\?[^?\s]+\?[bBqQ]\?[^?\s]*\?=)/', '$1', $value);
        $result = '';
        $offset = 0;
        if (preg_match_all('/=\?([^?\s]+)\?([bBqQ])\?([^?\s]*)\?=/', $value, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($matches as $m) {
                $start = $m[0][1];
                $result .= Charset::ensureUtf8(substr($value, $offset, $start - $offset));
                $charset = $m[1][0];
                $enc = strtoupper($m[2][0]);
                $text = $m[3][0];
                if ($enc === 'B') {
                    $bytes = base64_decode($text, false) ?: '';
                } else {
                    $bytes = quoted_printable_decode(str_replace('_', ' ', $text));
                }
                $result .= Charset::toUtf8($bytes, $charset);
                $offset = $start + strlen($m[0][0]);
            }
        }
        $result .= Charset::ensureUtf8(substr($value, $offset));
        return $result;
    }

    /**
     * Parses a structured header with parameters, e.g. Content-Type / Content-Disposition.
     * Supports quoted strings and RFC 2231 (filename*=, filename*0*=).
     * @return array{0:string, 1:array<string,string>} [lowercase value, params]
     */
    public static function parseParams(string $header): array
    {
        $header = trim($header);
        $semi = self::findUnquoted($header, ';');
        $value = strtolower(trim($semi === false ? $header : substr($header, 0, $semi)));
        $params = [];
        $continuations = [];
        $rest = $semi === false ? '' : substr($header, $semi + 1);
        $re = '/\s*([^=\s;]+)\s*=\s*("(?:[^"\\\\]|\\\\.)*"|[^;]*)\s*;?/';
        if (preg_match_all($re, $rest, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $name = strtolower($m[1]);
                $val = trim($m[2]);
                if (str_starts_with($val, '"')) {
                    $val = self::unquote(substr($val, 1, -1));
                }
                if (preg_match('/^(.+?)\*(\d+)(\*?)$/', $name, $cm)) {
                    $continuations[$cm[1]][(int)$cm[2]] = [$val, $cm[3] === '*'];
                } elseif (str_ends_with($name, '*')) {
                    $params[substr($name, 0, -1)] = self::decodeRfc2231($val, true);
                } else {
                    $params[$name] = $val;
                }
            }
        }
        foreach ($continuations as $name => $parts) {
            ksort($parts);
            $raw = '';
            $encoded = false;
            $charset = null;
            foreach ($parts as $i => [$v, $isEnc]) {
                if ($i === 0 && $isEnc && preg_match("/^([^']*)'[^']*'(.*)$/s", $v, $em)) {
                    $charset = $em[1];
                    $v = $em[2];
                }
                if ($isEnc) {
                    $encoded = true;
                    $v = rawurldecode($v);
                }
                $raw .= $v;
            }
            $params[$name] = $encoded ? Charset::toUtf8($raw, $charset ?: 'utf-8') : self::decode($raw);
        }
        foreach ($params as $k => $v) {
            if (str_contains($v, '=?')) {
                $params[$k] = self::decode($v);
            }
        }
        return [$value, $params];
    }

    private static function decodeRfc2231(string $val, bool $withCharset): string
    {
        if ($withCharset && preg_match("/^([^']*)'[^']*'(.*)$/s", $val, $m)) {
            return Charset::toUtf8(rawurldecode($m[2]), $m[1] ?: 'utf-8');
        }
        return Charset::ensureUtf8(rawurldecode($val));
    }

    /** Removes backslash escapes from the content of a quoted string. */
    private static function unquote(string $s): string
    {
        return preg_replace('/\x5c(.)/s', '$1', $s);
    }

    private static function findUnquoted(string $s, string $char): int|false
    {
        $inQuote = false;
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];
            if ($c === '\\' && $inQuote) {
                $i++;
                continue;
            }
            if ($c === '"') {
                $inQuote = !$inQuote;
            } elseif ($c === $char && !$inQuote) {
                return $i;
            }
        }
        return false;
    }

    /**
     * Parses a From-style address: "Name <email>", "email (Name)", "<email>" or "email".
     * @return array{name:string, email:string}
     */
    public static function parseAddress(string $raw): array
    {
        $raw = trim($raw);
        $name = '';
        $email = '';
        if (preg_match('/^(.*?)\s*<([^>]*)>\s*$/s', $raw, $m)) {
            $name = trim($m[1]);
            $email = trim($m[2]);
        } elseif (preg_match('/^(\S+@\S+)\s*\((.*)\)\s*$/s', $raw, $m)) {
            $email = trim($m[1]);
            $name = trim($m[2]);
        } else {
            $email = $raw;
        }
        if (strlen($name) >= 2 && $name[0] === '"' && str_ends_with($name, '"')) {
            $name = self::unquote(substr($name, 1, -1));
        }
        $name = trim(self::decode($name));
        $email = Charset::ensureUtf8($email);
        if ($name === '') {
            $name = $email;
        }
        return ['name' => $name, 'email' => $email];
    }

    /** Parses an RFC 5322 date into a unix timestamp, or 0 if unparseable. */
    public static function parseDate(string $raw): int
    {
        $raw = trim($raw);
        if ($raw === '') {
            return 0;
        }
        // Strip comments like "(CET)" and day names that do not match the date.
        $clean = trim(preg_replace('/\([^)]*\)/', '', $raw));
        $clean = preg_replace('/^[A-Za-z]{3},?\s*/', '', $clean);
        $clean = preg_replace('/\s+/', ' ', $clean);
        // Two-digit years
        foreach (['j M Y H:i:s O', 'j M Y H:i O', 'j M Y H:i:s T', 'j M y H:i:s O', 'j M Y H:i:s', 'Y-m-d H:i:s O'] as $fmt) {
            $d = \DateTimeImmutable::createFromFormat($fmt, $clean, new \DateTimeZone('UTC'));
            if ($d !== false) {
                return $d->getTimestamp();
            }
        }
        $ts = strtotime($clean . (preg_match('/[+-]\d{4}$|[A-Z]{2,4}$/', $clean) ? '' : ' UTC'));
        return $ts === false ? 0 : $ts;
    }

    /** Splits a References header into individual message ids (with angle brackets). @return string[] */
    public static function splitReferences(string $refs): array
    {
        if (trim($refs) === '') {
            return [];
        }
        preg_match_all('/<[^<>\s]+>/', $refs, $m);
        return array_values(array_unique($m[0]));
    }
}
