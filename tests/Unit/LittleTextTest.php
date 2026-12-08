<?php

namespace Tests\Unit;

use App\Domain\LinkedIn\LittleText;
use PHPUnit\Framework\TestCase;

class LittleTextTest extends TestCase
{
    private function fixture(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__).'/Fixtures/linkedin/'.$name);
    }

    public function test_escapes_every_reserved_character(): void
    {
        $in = <<<'TXT'
a|b{c}d@e[f]g(h)i<j>k\l*m_n~o
TXT;
        $out = <<<'TXT'
a\|b\{c\}d\@e\[f\]g\(h\)i\<j\>k\\l\*m\_n\~o
TXT;
        $this->assertSame($out, LittleText::escape($in));
    }

    public function test_hashtag_becomes_template(): void
    {
        $this->assertSame(
            'Hi {hashtag|\#|Raisins} and {hashtag|\#|MoggiesInternational}',
            LittleText::escape('Hi #Raisins and #MoggiesInternational'),
        );
    }

    public function test_lone_hash_and_number_hash_are_escaped(): void
    {
        $this->assertSame('No. \# 5', LittleText::escape('No. # 5'));
        $this->assertSame('Grade \#5 only', LittleText::escape('Grade #5 only'));
        $this->assertSame('a\#b', LittleText::escape('a#b'));
    }

    public function test_hashtag_at_line_start_and_before_punctuation(): void
    {
        $this->assertSame("{hashtag|\\#|Raisins}.\n{hashtag|\\#|DryFruits}", LittleText::escape("#Raisins.\n#DryFruits"));
    }

    public function test_p08_text_escapes_exactly(): void
    {
        $text = $this->fixture('p08.txt');
        $escaped = LittleText::escape($text);

        $this->assertStringContainsString('Nhava Sheva \(JNPT\), Mumbai', $escaped);
        $this->assertStringNotContainsString('(JNPT)', $escaped);
        $this->assertStringContainsString('Message us "RAISINS" with the grade, quantity and port, and we will send you a quote.', $escaped);
        $this->assertStringContainsString('1. You send three details', $escaped);
        $this->assertStringEndsWith(
            '{hashtag|\#|MoggiesInternational} {hashtag|\#|Raisins} {hashtag|\#|DryFruits} {hashtag|\#|Importers} {hashtag|\#|ExportFromIndia}'."\n",
            $escaped,
        );
        $this->assertSame(LittleText::normalise($text), LittleText::normalise($escaped));
    }

    public function test_p01_text_round_trips(): void
    {
        $text = $this->fixture('p01.txt');
        $escaped = LittleText::escape($text);

        $this->assertStringContainsString('Get your Import Export Code \(IEC\)', $escaped);
        $this->assertStringContainsString('{hashtag|\#|MSME}', $escaped);
        $this->assertSame(LittleText::normalise($text), LittleText::normalise($escaped));
    }

    public function test_devanagari_and_emoji_unchanged(): void
    {
        $text = 'आपका प्रोडक्ट भारत में पहले से बिकता है? DM करें "EXPORT" — पहली कॉल मुफ़्त। 🍇❄️';
        $this->assertSame($text, LittleText::escape($text));
    }

    public function test_normalise_undoes_templates_escapes_and_line_endings(): void
    {
        $this->assertSame(
            "Port (JNPT)\n#Raisins",
            LittleText::normalise("  Port \\(JNPT\\)\r\n{hashtag|\\#|Raisins}  "),
        );
        $this->assertSame('#Wide', LittleText::normalise('{hashtag|＃|Wide}'));
    }

    public function test_devanagari_hashtag_is_kept_whole(): void
    {
        $this->assertSame('{hashtag|\#|निर्यात} करें', LittleText::escape('#निर्यात करें'));
        $this->assertSame('#निर्यात करें', LittleText::normalise(LittleText::escape('#निर्यात करें')));
    }
}
