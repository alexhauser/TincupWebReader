<?php
declare(strict_types=1);

namespace Tincup\Mime;

/**
 * Turns a raw article into a display model: decoded headers, one text body (and optionally an
 * HTML body) and a list of attachments. Rendering is deterministic, so attachment ids are stable
 * and can be used to fetch attachment data later.
 */
final class ArticleRenderer
{
    /** Marker char used in the text to mark the position of an inline (yEnc/uu) attachment. */
    public const MARKER = "\u{FFFC}";

    private string $text = '';
    private ?string $html = null;
    /** @var array<int, array{filename:string, contentType:string, data:string, inline:bool}> */
    private array $attachments = [];
    private bool $preferHtml;

    public function __construct(bool $preferHtml = false)
    {
        $this->preferHtml = $preferHtml;
    }

    /**
     * @return array{headers: array, text: string, html: ?string, attachments: array<int, array{id:int, filename:string, contentType:string, size:int, isImage:bool, inline:bool}>}
     */
    public function render(string $raw): array
    {
        $this->text = '';
        $this->html = null;
        $this->attachments = [];
        [$headerBlock] = Headers::splitMessage($raw);
        $root = MimePart::parse($raw);
        $this->walk($root);

        if (trim($this->text) === '' && $this->html !== null) {
            $this->text = self::htmlToText($this->html);
            $textIsFromHtml = true;
        }

        $attachments = [];
        foreach ($this->attachments as $id => $a) {
            $attachments[] = [
                'id' => $id,
                'filename' => $a['filename'],
                'contentType' => $a['contentType'],
                'size' => strlen($a['data']),
                'isImage' => self::isImage($a['contentType'], $a['filename']),
                'inline' => $a['inline'],
            ];
        }

        return [
            'headers' => self::displayHeaders(Headers::parseList($headerBlock)),
            'text' => rtrim($this->text, "\n") . "\n",
            'html' => $this->html,
            'htmlOnly' => isset($textIsFromHtml),
            'attachments' => $attachments,
        ];
    }

    /** @return array{filename:string, contentType:string, data:string}|null */
    public function attachment(string $raw, int $id): ?array
    {
        $this->render($raw);
        $a = $this->attachments[$id] ?? null;
        if ($a === null) {
            return null;
        }
        $type = $a['contentType'];
        if ($type === 'application/octet-stream' || $type === '') {
            $type = self::guessType($a['filename']);
        }
        return ['filename' => $a['filename'], 'contentType' => $type, 'data' => $a['data']];
    }

    private function walk(MimePart $part): void
    {
        $type = $part->contentType;
        if ($part->isMultipart()) {
            if ($part->children === []) {
                return;
            }
            if ($type === 'multipart/alternative') {
                $this->walk($this->chooseAlternative($part->children));
                return;
            }
            if ($type === 'multipart/related' || $type === 'multipart/signed') {
                $this->walk($part->children[0]);
                foreach (array_slice($part->children, 1) as $child) {
                    if ($type === 'multipart/signed' && str_contains($child->contentType, 'signature')) {
                        continue;
                    }
                    $this->addAttachment($child, true);
                }
                return;
            }
            foreach ($part->children as $child) {
                $this->walk($child);
            }
            return;
        }

        if ($type === 'message/rfc822') {
            $inner = Headers::parse(Headers::splitMessage($part->decodedBody())[0]);
            $name = $part->filename() ?? (Headers::decode($inner['subject'] ?? 'message') . '.eml');
            $this->attachments[] = ['filename' => $name, 'contentType' => 'message/rfc822', 'data' => $part->decodedBody(), 'inline' => false];
            return;
        }

        if ($part->isAttachment()) {
            $this->addAttachment($part, $part->disposition === 'inline');
            return;
        }

        if ($type === 'text/html') {
            if ($this->html === null) {
                $this->html = $part->text();
            } else {
                $this->addAttachment($part, false);
            }
            return;
        }

        // text/plain and other inline text types
        $extracted = InlineBinaryExtractor::extract($part->decodedBody());
        $text = Charset::toUtf8($extracted['text'], $part->charset());
        $text = str_replace("\r\n", "\n", $text);
        if (strtolower($part->typeParams['format'] ?? '') === 'flowed') {
            $text = Flowed::decode($text, strtolower($part->typeParams['delsp'] ?? '') === 'yes');
        }
        $offset = count($this->attachments);
        foreach ($extracted['files'] as $file) {
            $this->attachments[] = [
                'filename' => $file['filename'],
                'contentType' => self::guessType($file['filename']),
                'data' => $file['data'],
                'inline' => true,
            ];
        }
        $text = preg_replace_callback("/\x00ATTACHMENT:(\d+)\x00/", static fn($m) => self::MARKER . ((int)$m[1] + $offset), $text);
        if ($this->text !== '' && !str_ends_with($this->text, "\n\n")) {
            $this->text = rtrim($this->text, "\n") . "\n\n";
        }
        $this->text .= $text;
    }

    /** @param MimePart[] $children */
    private function chooseAlternative(array $children): MimePart
    {
        $plain = null;
        $html = null;
        foreach ($children as $c) {
            if ($c->contentType === 'text/plain' && $plain === null) {
                $plain = $c;
            } elseif ($c->contentType === 'text/html' || $c->isMultipart()) {
                $html = $c; // last rich alternative is the preferred one
            }
        }
        if ($this->preferHtml && $html !== null) {
            return $html;
        }
        return $plain ?? $html ?? $children[count($children) - 1];
    }

    private function addAttachment(MimePart $part, bool $inline): void
    {
        if ($part->isMultipart()) {
            foreach ($part->children as $child) {
                $this->addAttachment($child, $inline);
            }
            return;
        }
        $filename = $part->filename();
        if ($filename === null) {
            $ext = match (true) {
                str_starts_with($part->contentType, 'image/') => '.' . substr($part->contentType, 6),
                $part->contentType === 'text/html' => '.html',
                str_starts_with($part->contentType, 'text/') => '.txt',
                default => '.bin',
            };
            $filename = 'attachment-' . (count($this->attachments) + 1) . $ext;
        }
        $this->attachments[] = [
            'filename' => $filename,
            'contentType' => $part->contentType,
            'data' => $part->decodedBody(),
            'inline' => $inline,
        ];
    }

    /** @param array<int, array{0:string,1:string}> $list */
    private static function displayHeaders(array $list): array
    {
        $h = [];
        foreach ($list as [$name, $value]) {
            $k = strtolower($name);
            if (!isset($h[$k])) {
                $h[$k] = $value;
            }
        }
        $from = Headers::parseAddress($h['from'] ?? '');
        $splitGroups = static fn(?string $v) => $v === null ? [] :
            array_values(array_filter(array_map('trim', explode(',', $v)), static fn($g) => $g !== ''));
        return [
            'subject' => Headers::decode($h['subject'] ?? ''),
            'fromName' => $from['name'],
            'fromEmail' => $from['email'],
            'date' => Headers::parseDate($h['date'] ?? ''),
            'messageId' => trim($h['message-id'] ?? ''),
            'newsgroups' => $splitGroups($h['newsgroups'] ?? null),
            'followupTo' => $splitGroups($h['followup-to'] ?? null),
            'references' => Headers::splitReferences($h['references'] ?? ''),
            'replyTo' => isset($h['reply-to']) ? Headers::decode($h['reply-to']) : null,
            'organization' => isset($h['organization']) ? Headers::decode($h['organization']) : null,
            'userAgent' => isset($h['user-agent']) ? Headers::decode($h['user-agent'])
                : (isset($h['x-newsreader']) ? Headers::decode($h['x-newsreader']) : null),
        ];
    }

    public static function htmlToText(string $html): string
    {
        $html = preg_replace('#<(script|style|head)\b[^>]*>.*?</\1>#is', '', $html);
        $html = preg_replace('#<br\s*/?>#i', "\n", $html);
        $html = preg_replace('#</(p|div|li|tr|h[1-6]|blockquote)>#i', "\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+\n/", "\n", $text);
        return trim(preg_replace("/\n{3,}/", "\n\n", $text)) . "\n";
    }

    public static function isImage(string $contentType, string $filename): bool
    {
        if (in_array($contentType, ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp'], true)) {
            return true;
        }
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        return in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true);
    }

    public static function guessType(string $filename): string
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        return match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'bmp' => 'image/bmp',
            'tif', 'tiff' => 'image/tiff',
            'txt', 'log', 'nfo' => 'text/plain',
            'pdf' => 'application/pdf',
            'zip' => 'application/zip',
            'mp3' => 'audio/mpeg',
            'mp4' => 'video/mp4',
            default => 'application/octet-stream',
        };
    }
}
