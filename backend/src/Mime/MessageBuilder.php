<?php
declare(strict_types=1);

namespace Tincup\Mime;

/** Builds an RFC 5536/5537 conformant Usenet article for posting. */
final class MessageBuilder
{
    /** @var array<int, array{filename:string, contentType:string, data:string}> */
    private array $attachments = [];
    private array $extraHeaders = [];

    /**
     * @param string[] $newsgroups
     * @param string[] $references message ids including angle brackets
     */
    public function __construct(
        private readonly string $fromName,
        private readonly string $fromEmail,
        private readonly array $newsgroups,
        private readonly string $subject,
        private readonly string $body,
        private readonly array $references = [],
        private readonly ?string $messageIdDomain = null,
        private readonly string $userAgent = 'Tincup Web Reader',
    ) {
    }

    public function addAttachment(string $filename, string $contentType, string $data): void
    {
        $this->attachments[] = ['filename' => $filename, 'contentType' => $contentType ?: 'application/octet-stream', 'data' => $data];
    }

    public function addHeader(string $name, string $value): void
    {
        $this->extraHeaders[] = [$name, $value];
    }

    /** @return array{raw:string, messageId:?string} */
    public function build(?int $time = null): array
    {
        $time ??= time();
        $headers = [];
        $headers[] = ['From', self::formatAddress($this->fromName, $this->fromEmail)];
        $headers[] = ['Newsgroups', implode(',', array_map('trim', $this->newsgroups))];
        $headers[] = ['Subject', self::encodeHeader($this->subject)];
        $headers[] = ['Date', gmdate('D, d M Y H:i:s', $time) . ' +0000'];
        $messageId = null;
        if ($this->messageIdDomain) {
            $messageId = '<' . bin2hex(random_bytes(12)) . '@' . $this->messageIdDomain . '>';
            $headers[] = ['Message-ID', $messageId];
        }
        if ($this->references) {
            $headers[] = ['References', self::foldReferences(self::trimReferences($this->references))];
        }
        foreach ($this->extraHeaders as $h) {
            $headers[] = [$h[0], self::encodeHeader($h[1])];
        }
        $headers[] = ['User-Agent', $this->userAgent];
        $headers[] = ['MIME-Version', '1.0'];

        $textBody = Flowed::encode(rtrim(str_replace("\r\n", "\n", $this->body)) . "\n");
        $isAscii = !preg_match('/[\x80-\xff]/', $textBody);
        $textCte = $isAscii ? '7bit' : '8bit';
        if (preg_match('/^.{990,}$/m', $textBody)) {
            $textCte = 'quoted-printable';
            $textBody = quoted_printable_encode($textBody);
        }
        $textType = 'text/plain; charset=' . ($isAscii ? 'US-ASCII' : 'UTF-8') . '; format=flowed';

        if ($this->attachments === []) {
            $headers[] = ['Content-Type', $textType];
            $headers[] = ['Content-Transfer-Encoding', $textCte];
            $body = $textBody;
        } else {
            $boundary = '=_tincup_' . bin2hex(random_bytes(12));
            $headers[] = ['Content-Type', 'multipart/mixed; boundary="' . $boundary . '"'];
            $body = "This is a multi-part message in MIME format.\n\n";
            $body .= '--' . $boundary . "\nContent-Type: " . $textType . "\nContent-Transfer-Encoding: " . $textCte . "\n\n" . $textBody . "\n";
            foreach ($this->attachments as $a) {
                $name = self::encodeParam($a['filename']);
                $body .= '--' . $boundary . "\n";
                $body .= 'Content-Type: ' . $a['contentType'] . '; name=' . $name . "\n";
                $body .= "Content-Transfer-Encoding: base64\n";
                $disp = str_starts_with($a['contentType'], 'image/') ? 'inline' : 'attachment';
                $body .= 'Content-Disposition: ' . $disp . '; filename=' . $name . "\n\n";
                $body .= chunk_split(base64_encode($a['data']), 76, "\n");
            }
            $body .= '--' . $boundary . "--\n";
        }

        $raw = '';
        foreach ($headers as [$n, $v]) {
            $raw .= $n . ': ' . $v . "\r\n";
        }
        $raw .= "\r\n" . str_replace("\n", "\r\n", str_replace("\r\n", "\n", $body));
        return ['raw' => $raw, 'messageId' => $messageId];
    }

    public static function formatAddress(string $name, string $email): string
    {
        $name = trim($name);
        if ($name === '') {
            return $email;
        }
        if (preg_match('/[\x80-\xff]/', $name)) {
            return self::encodeHeader($name) . ' <' . $email . '>';
        }
        if (preg_match('/[()<>\[\]:;@\\\\,."]/', $name)) {
            return '"' . addcslashes($name, '"\\') . '" <' . $email . '>';
        }
        return $name . ' <' . $email . '>';
    }

    /** RFC 2047 encodes a header value if it contains non-ASCII characters. */
    public static function encodeHeader(string $value): string
    {
        $value = str_replace(["\r", "\n"], ' ', $value);
        if (!preg_match('/[\x80-\xff]/', $value)) {
            return $value;
        }
        return mb_encode_mimeheader($value, 'UTF-8', 'Q', "\r\n ", 0);
    }

    private static function encodeParam(string $value): string
    {
        $value = str_replace(['"', "\r", "\n"], '', $value);
        if (preg_match('/[\x80-\xff]/', $value)) {
            return '"' . mb_encode_mimeheader($value, 'UTF-8', 'B', '', 0) . '"';
        }
        return '"' . $value . '"';
    }

    /**
     * Keeps References below ~900 chars as recommended by RFC 5537 3.4.4: keep the first id and
     * as many of the most recent ones as fit.
     * @param string[] $refs
     * @return string[]
     */
    public static function trimReferences(array $refs, int $maxLen = 900): array
    {
        $refs = array_values(array_unique($refs));
        if (strlen(implode(' ', $refs)) <= $maxLen || count($refs) <= 2) {
            return $refs;
        }
        $first = array_shift($refs);
        $kept = [];
        $len = strlen($first);
        foreach (array_reverse($refs) as $r) {
            if ($len + 1 + strlen($r) > $maxLen) {
                break;
            }
            array_unshift($kept, $r);
            $len += 1 + strlen($r);
        }
        return array_merge([$first], $kept);
    }

    /** @param string[] $refs */
    private static function foldReferences(array $refs): string
    {
        $out = '';
        $lineLen = 12;
        foreach ($refs as $i => $r) {
            if ($i > 0) {
                if ($lineLen + 1 + strlen($r) > 78) {
                    $out .= "\r\n ";
                    $lineLen = 1;
                } else {
                    $out .= ' ';
                    $lineLen++;
                }
            }
            $out .= $r;
            $lineLen += strlen($r);
        }
        return $out;
    }
}
