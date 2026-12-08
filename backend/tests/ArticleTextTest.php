<?php
declare(strict_types=1);

namespace Tincup\Tests;

use PHPUnit\Framework\TestCase;
use Tincup\Mcp\ArticleText;
use Tincup\Mime\ArticleRenderer;

final class ArticleTextTest extends TestCase
{
    public function testRemovesQuotesAttributionAndSignature(): void
    {
        $text = "Am 01.01.2024 um 10:00 schrieb Alice:\n> first\n>> older\n\nMy answer.\n\nBob wrote:\n> more\nSecond answer.\n\n-- \nBob's signature\n";
        $this->assertSame("My answer.\n\n[…]\nSecond answer.", ArticleText::condense($text));
    }

    public function testRemovesOtherAttributionStyles(): void
    {
        $text = "Il giorno Tue, 17 Nov 2026 09:53:23 -0600\nPeabody <p@x> ha scritto:\n\n> quoted\n\nAnswer one.\n\n"
            . "In article <x@y>, ObiWan says...\n> more\nAnswer two.\n\nOn Mon, 1 Jan 2024, Bob wrote:\n> again\nAnswer three.\n\n"
            . "On the other hand, this line stays.\n> quote\nAnswer four.";
        $this->assertSame(
            "Answer one.\n\n[…]\nAnswer two.\n\n[…]\nAnswer three.\n\nOn the other hand, this line stays.\n[…]\nAnswer four.",
            ArticleText::condense($text)
        );
    }

    public function testKeepsColonLinesNotFollowedByQuotesAndMarksAttachments(): void
    {
        $text = "Steps:\n1. one\n2. two\nSee picture " . ArticleRenderer::MARKER . "0\n\n\n\nBye";
        $this->assertSame("Steps:\n1. one\n2. two\nSee picture [attachment]\n\nBye", ArticleText::condense($text));
    }

    public function testOnlyQuotesGivesEmptyText(): void
    {
        $this->assertSame('', ArticleText::condense("X wrote:\n> a\n> b\n"));
    }

    public function testTruncatesAtWordBoundary(): void
    {
        $text = str_repeat('word ', 100);
        $out = ArticleText::condense($text, 52);
        $this->assertSame(str_repeat('word ', 9) . 'word [… truncated]', $out);
    }
}
