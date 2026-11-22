<?php
declare(strict_types=1);

namespace Tincup\Mime;

/** RFC 3676 format=flowed decoding and encoding. Works on "\n" separated UTF-8 text. */
final class Flowed
{
    public static function decode(string $text, bool $delSp = false): string
    {
        $lines = explode("\n", str_replace("\r\n", "\n", $text));
        $out = [];
        $buffer = null;
        $bufferDepth = 0;

        foreach ($lines as $line) {
            $depth = 0;
            while (isset($line[$depth]) && $line[$depth] === '>') {
                $depth++;
            }
            $content = substr($line, $depth);
            // Space-stuffing removal
            if (str_starts_with($content, ' ')) {
                $content = substr($content, 1);
            }
            $isSignatureSep = $content === '-- ';
            $isFlowed = !$isSignatureSep && str_ends_with($content, ' ');

            if ($buffer !== null && $depth !== $bufferDepth) {
                // Quote depth changed: flush (improperly flowed line)
                $out[] = self::prefix($bufferDepth) . $buffer;
                $buffer = null;
            }

            if ($isFlowed) {
                $piece = $delSp ? substr($content, 0, -1) : $content;
                $buffer = ($buffer ?? '') . $piece;
                $bufferDepth = $depth;
                continue;
            }

            $full = ($buffer ?? '') . $content;
            $out[] = self::prefix($depth) . $full;
            $buffer = null;
        }
        if ($buffer !== null) {
            $out[] = self::prefix($bufferDepth) . rtrim($buffer, ' ');
        }
        return implode("\n", $out);
    }

    private static function prefix(int $depth): string
    {
        return $depth > 0 ? str_repeat('>', $depth) . ' ' : '';
    }

    /**
     * Encodes plain text as format=flowed (DelSp=no) wrapping lines at $width characters.
     * Quoted lines ("> ") keep their quote prefix on every wrapped line.
     */
    public static function encode(string $text, int $width = 76): string
    {
        $lines = explode("\n", str_replace("\r\n", "\n", $text));
        $out = [];
        foreach ($lines as $line) {
            $line = rtrim($line, " \t"); // trailing spaces would turn hard breaks into soft ones
            if ($line === '--') {
                $out[] = '-- ';
                continue;
            }
            $depth = 0;
            while (isset($line[$depth]) && $line[$depth] === '>') {
                $depth++;
            }
            $content = $depth > 0 ? ltrim(substr($line, $depth), ' ') : $line;
            $prefix = $depth > 0 ? str_repeat('>', $depth) : '';
            $max = max(20, $width - strlen($prefix) - 1);

            $chunks = self::wrap($content, $max);
            $last = count($chunks) - 1;
            foreach ($chunks as $i => $chunk) {
                // Space-stuff lines that start with a space, ">" or "From " (only needed when unquoted)
                if ($depth === 0 && ($chunk !== '' && ($chunk[0] === ' ' || $chunk[0] === '>' || str_starts_with($chunk, 'From ')))) {
                    $chunk = ' ' . $chunk;
                } elseif ($depth > 0) {
                    $chunk = ' ' . $chunk;
                }
                $out[] = $prefix . $chunk . ($i < $last ? ' ' : '');
            }
        }
        return implode("\n", $out);
    }

    /** Word-wraps a line; returned chunks do not include the separating space. @return string[] */
    private static function wrap(string $line, int $max): array
    {
        if (mb_strlen($line) <= $max) {
            return [$line];
        }
        $words = explode(' ', $line);
        $chunks = [];
        $current = '';
        foreach ($words as $word) {
            if ($current === '') {
                $current = $word;
            } elseif (mb_strlen($current) + 1 + mb_strlen($word) <= $max) {
                $current .= ' ' . $word;
            } else {
                $chunks[] = $current;
                $current = $word;
            }
        }
        $chunks[] = $current;
        return $chunks;
    }
}
