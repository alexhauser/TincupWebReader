<?php
declare(strict_types=1);

namespace Tincup\Mcp;

use Tincup\Mime\ArticleRenderer;

/** Condenses rendered article text for a language model: only what the author wrote themselves. */
final class ArticleText
{
    /** First words of the first line of a two-line attribution ("On Mon, 1 Jan 2024," / "X wrote:") */
    private const ATTRIBUTION_START = '/^(?:on|am|le|il giorno|el|op)\b/iu';
    /** Attribution lines recognisable by their start alone ("In article <...>, X says...") */
    private const ATTRIBUTION_PREFIX = '/^(?:in article|in message|in <)/iu';

    /**
     * Removes quoted lines and the attribution line introducing them, the signature and attachment
     * markers, collapses blank lines and truncates to $maxChars (0 = no limit).
     */
    public static function condense(string $text, int $maxChars = 2500): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        // Signature: everything after the standard "-- " separator line (the last one)
        $sig = strrpos("\n" . $text, "\n-- \n");
        if ($sig !== false) {
            $text = substr($text, 0, max(0, $sig - 1));
        }
        $text = preg_replace('/' . ArticleRenderer::MARKER . '\d+/u', '[attachment]', $text) ?? $text;

        $lines = explode("\n", $text);
        $out = [];
        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            $line = rtrim($lines[$i]);
            if (self::isQuote($line)) {
                // Drop the attribution line ("X wrote:", "Am ... schrieb X:") directly above the quote
                $prev = self::lastNonEmpty($out);
                if ($prev !== null && self::isAttribution($out[$prev])) {
                    // Two-line attributions: "On <date>," / "X wrote:"
                    if ($prev > 0 && preg_match(self::ATTRIBUTION_START, trim($out[$prev - 1])) && mb_strlen($out[$prev - 1]) <= 200) {
                        $prev--;
                    }
                    array_splice($out, $prev);
                }
                if ($out === [] || end($out) !== '[…]') {
                    $out[] = '[…]';
                }
                continue;
            }
            $out[] = $line;
        }
        // Leading/trailing quote placeholders carry no information
        while ($out !== [] && in_array(trim($out[0]), ['', '[…]'], true)) {
            array_shift($out);
        }
        while ($out !== [] && in_array(trim((string)end($out)), ['', '[…]'], true)) {
            array_pop($out);
        }
        $text = preg_replace("/\n{3,}/", "\n\n", implode("\n", $out)) ?? '';
        if ($maxChars > 0 && mb_strlen($text) > $maxChars) {
            $cut = mb_substr($text, 0, $maxChars);
            $space = mb_strrpos($cut, ' ');
            $text = rtrim($space !== false && $space > $maxChars * 0.8 ? mb_substr($cut, 0, $space) : $cut) . ' [… truncated]';
        }
        return $text;
    }

    private static function isQuote(string $line): bool
    {
        return preg_match('/^\s{0,3}>/', $line) === 1;
    }

    private static function isAttribution(string $line): bool
    {
        $line = trim($line);
        return $line !== '' && mb_strlen($line) <= 300
            && (preg_match('/(:|wrote|schrieb|writes|schreibt|says|said|ha scritto|a écrit)\s*(\.\.\.|…)?\s*$/iu', $line) === 1
                || preg_match(self::ATTRIBUTION_PREFIX, $line) === 1);
    }

    /** @param string[] $lines */
    private static function lastNonEmpty(array $lines): ?int
    {
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            if (trim($lines[$i]) !== '') {
                return $i;
            }
        }
        return null;
    }
}
