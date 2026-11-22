<?php
declare(strict_types=1);

namespace Tincup\Tests;

use PHPUnit\Framework\TestCase;
use Tincup\Mime\ArticleRenderer;
use Tincup\Mime\Flowed;
use Tincup\Mime\Headers;
use Tincup\Mime\InlineBinaryExtractor;
use Tincup\Mime\MessageBuilder;
use Tincup\Mime\MimePart;

final class MimeTest extends TestCase
{
    private static function fixture(string $name): string
    {
        return file_get_contents(__DIR__ . '/fixtures/' . $name);
    }

    public function testMultipartMimeAttachment(): void
    {
        $part = MimePart::parse(self::fixture('multipart_mime_attachment_1.txt'));
        $this->assertSame('multipart/mixed', $part->contentType);
        $this->assertCount(2, $part->children);
        $alt = $part->children[0];
        $this->assertSame('multipart/alternative', $alt->contentType);
        $this->assertSame('text/plain', $alt->children[0]->contentType);
        $this->assertSame('us-ascii', $alt->children[0]->charset());
        $this->assertSame('quoted-printable', $alt->children[0]->transferEncoding);
        $this->assertSame('text/html', $alt->children[1]->contentType);
        $this->assertSame('utf-8', $alt->children[1]->charset());
        $this->assertSame('<pre>This is the body text of a sample message.</pre>', $alt->children[1]->text());
        $att = $part->children[1];
        $this->assertSame('attachment', $att->disposition);
        $this->assertSame('base64', $att->transferEncoding);
        $this->assertSame('log_attachment.txt', $att->filename());

        $r = (new ArticleRenderer())->render(self::fixture('multipart_mime_attachment_1.txt'));
        $this->assertSame("This is the body text of a sample message.\n", $r['text']);
        $this->assertCount(1, $r['attachments']);
        $this->assertSame('log_attachment.txt', $r['attachments'][0]['filename']);
        $this->assertSame('test subject', $r['headers']['subject']);

        $html = (new ArticleRenderer(true))->render(self::fixture('multipart_mime_attachment_1.txt'));
        $this->assertSame('<pre>This is the body text of a sample message.</pre>', $html['html']);
    }

    public function testMultipartSimple(): void
    {
        $part = MimePart::parse(self::fixture('multipart_mime_simple_1.txt'));
        $this->assertCount(2, $part->children);
        $this->assertSame('test body', $part->children[0]->text());
        $this->assertSame('<pre>test body</pre>', $part->children[1]->text());
    }

    public function testQuotedPrintableFixture(): void
    {
        $encoded = self::fixture('quoted_printable_encoded_text_1.txt');
        $decoded = self::fixture('quoted_printable_decoded_text_1.txt');
        $this->assertSame($decoded, quoted_printable_decode($encoded));
    }

    public function testYencOfficialTestFile(): void
    {
        $encoded = self::fixture('yenc_official_testfile_encoded.txt');
        $expected = self::fixture('yenc_official_testfile_decoded.txt');
        $res = InlineBinaryExtractor::extract($encoded);
        $this->assertCount(1, $res['files']);
        $this->assertSame($expected, $res['files'][0]['data']);
        $this->assertNotFalse($res['files'][0]['crcOk']);
    }

    public function testYencInMessage(): void
    {
        $res = InlineBinaryExtractor::extract(self::fixture('yenc_encoded_message.txt'));
        $this->assertCount(2, $res['files']);
        $this->assertStringContainsString("\x00ATTACHMENT:0\x00", $res['text']);
        $this->assertStringContainsString("\x00ATTACHMENT:1\x00", $res['text']);
    }

    public function testUuencInMessage(): void
    {
        $res = InlineBinaryExtractor::extract(self::fixture('uuenc_encoded_message.txt'));
        $this->assertCount(2, $res['files']);
        foreach ($res['files'] as $f) {
            $this->assertNotSame('', $f['data']);
        }
    }

    public function testUuencRoundTrip(): void
    {
        $data = random_bytes(200);
        $enc = convert_uuencode($data);
        $raw = "Hello\r\nbegin 644 test.bin\r\n" . str_replace("\n", "\r\n", $enc) . "end\r\nBye\r\n";
        $res = InlineBinaryExtractor::extract($raw);
        $this->assertCount(1, $res['files']);
        $this->assertSame('test.bin', $res['files'][0]['filename']);
        $this->assertSame($data, $res['files'][0]['data']);
        $this->assertStringStartsWith("Hello\r\n\x00ATTACHMENT:0\x00\r\nBye", $res['text']);
    }

    public function testRfc2047(): void
    {
        $this->assertSame('Grüße aus München', Headers::decode('=?UTF-8?Q?Gr=C3=BC=C3=9Fe_aus_M=C3=BCnchen?='));
        $this->assertSame('Grüße', Headers::decode('=?ISO-8859-1?Q?Gr=FC=DFe?='));
        $this->assertSame('ab', Headers::decode('=?UTF-8?B?YQ==?= =?UTF-8?B?Yg==?='));
        $this->assertSame('Re: Ärger', Headers::decode('Re: =?utf-8?b?w4RyZ2Vy?='));
        // raw 8-bit latin1 header
        $this->assertSame('Müller', Headers::decode("M\xFCller"));
    }

    public function testParseAddress(): void
    {
        $this->assertSame(['name' => 'John Doe', 'email' => 'john@example.com'], Headers::parseAddress('"John Doe" <john@example.com>'));
        $this->assertSame(['name' => 'John', 'email' => 'john@example.com'], Headers::parseAddress('john@example.com (John)'));
        $this->assertSame(['name' => 'john@example.com', 'email' => 'john@example.com'], Headers::parseAddress('john@example.com'));
        $this->assertSame('Jörg', Headers::parseAddress('=?UTF-8?Q?J=C3=B6rg?= <j@x.de>')['name']);
    }

    public function testParseDate(): void
    {
        $this->assertSame(gmmktime(10, 0, 0, 3, 1, 2024), Headers::parseDate('Fri, 1 Mar 2024 11:00:00 +0100 (CET)'));
        $this->assertSame(gmmktime(10, 0, 0, 3, 1, 2024), Headers::parseDate('1 Mar 2024 10:00:00 GMT'));
        $this->assertSame(0, Headers::parseDate('garbage'));
    }

    public function testParams(): void
    {
        [$v, $p] = Headers::parseParams('text/plain; charset="utf-8"; format=flowed; delsp=yes');
        $this->assertSame('text/plain', $v);
        $this->assertSame(['charset' => 'utf-8', 'format' => 'flowed', 'delsp' => 'yes'], $p);
        [, $p] = Headers::parseParams("attachment; filename*=UTF-8''T%C3%A4st.txt");
        $this->assertSame('Täst.txt', $p['filename']);
        [, $p] = Headers::parseParams("attachment; filename*0=\"long\"; filename*1=\"name.txt\"");
        $this->assertSame('longname.txt', $p['filename']);
    }

    public function testFlowedDecode(): void
    {
        $in = "This is a \nflowed paragraph.\n> quoted \n> text\n\nHard\nbreak\n-- \nsig";
        $this->assertSame("This is a flowed paragraph.\n> quoted text\n\nHard\nbreak\n-- \nsig", Flowed::decode($in));
        $this->assertSame("Thisword", Flowed::decode("This \nword", true));
    }

    public function testFlowedRoundTrip(): void
    {
        $text = "A very long line that should definitely be wrapped because it is far longer than seventy six characters in total.\n> quoted line\n\nShort.";
        $enc = Flowed::encode($text);
        foreach (explode("\n", $enc) as $line) {
            $this->assertLessThanOrEqual(78, strlen($line));
        }
        $this->assertSame($text, Flowed::decode($enc));
    }

    public function testFlowedRendering(): void
    {
        $raw = "From: a@b.c\r\nSubject: x\r\nContent-Type: text/plain; charset=utf-8; format=flowed\r\n\r\nHello \r\nworld\r\n";
        $r = (new ArticleRenderer())->render($raw);
        $this->assertSame("Hello world\n", $r['text']);
    }

    public function testLatin1BodyWithoutCharset(): void
    {
        $raw = "From: a@b.c\r\nSubject: x\r\n\r\nGr\xFC\xDFe\r\n";
        $r = (new ArticleRenderer())->render($raw);
        $this->assertSame("Grüße\n", $r['text']);
    }

    public function testRendererInlineYenc(): void
    {
        $raw = "From: a@b.c\r\nSubject: bin\r\n\r\n" . self::fixture('yenc_encoded_message.txt');
        $renderer = new ArticleRenderer();
        $r = $renderer->render($raw);
        $this->assertCount(2, $r['attachments']);
        $this->assertStringContainsString(ArticleRenderer::MARKER . '0', $r['text']);
        $a = $renderer->attachment($raw, 1);
        $this->assertNotNull($a);
        $this->assertNotSame('', $a['data']);
    }

    public function testMessageBuilder(): void
    {
        $b = new MessageBuilder('Jörg Müller', 'jm@example.com', ['de.test', 'alt.test'], 'Grüße',
            "Hallo Welt\n.leading dot\n-- \nsig", ['<a@x>', '<b@x>'], 'example.com');
        $b->addAttachment('file.txt', 'text/plain', 'hello');
        $built = $b->build(0);
        $raw = $built['raw'];
        $this->assertStringContainsString("Newsgroups: de.test,alt.test\r\n", $raw);
        $this->assertStringContainsString("References: <a@x> <b@x>\r\n", $raw);
        $this->assertStringContainsString("Date: Thu, 01 Jan 1970 00:00:00 +0000\r\n", $raw);
        $this->assertMatchesRegularExpression('/^Message-ID: <[0-9a-f]{24}@example\.com>\r$/m', $raw);
        $this->assertDoesNotMatchRegularExpression('/[\x80-\xff]/', explode("\r\n\r\n", $raw)[0], 'headers must be 7bit');

        // Parses back
        $r = (new ArticleRenderer())->render($raw);
        $this->assertSame('Grüße', $r['headers']['subject']);
        $this->assertSame('Jörg Müller', $r['headers']['fromName']);
        $this->assertSame("Hallo Welt\n.leading dot\n-- \nsig\n", $r['text']);
        $this->assertCount(1, $r['attachments']);
    }

    public function testTrimReferences(): void
    {
        $refs = [];
        for ($i = 0; $i < 50; $i++) {
            $refs[] = '<' . str_repeat('x', 30) . $i . '@example.com>';
        }
        $trimmed = MessageBuilder::trimReferences($refs);
        $this->assertSame($refs[0], $trimmed[0]);
        $this->assertSame($refs[49], end($trimmed));
        $this->assertLessThanOrEqual(900, strlen(implode(' ', $trimmed)));
    }
}
