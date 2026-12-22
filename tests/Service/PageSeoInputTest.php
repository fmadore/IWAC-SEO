<?php
declare(strict_types=1);

namespace IwacSeo\Test\Service;

use IwacSeo\Service\PageSeoInput;
use PHPUnit\Framework\TestCase;

final class PageSeoInputTest extends TestCase
{
    public function testFieldsAreTrimmedAndBlankOnesDropped(): void
    {
        $input = PageSeoInput::fromPost([
            7 => [
                'title' => '  À propos ', 'description' => ' ', 'image' => '12', 'robots' => 'noindex, follow',
                'citation_authors' => " Madore, Frédérick \r\n\r\n{ZMO}\n", 'citation_title' => '', 'citation_date' => '2026-05',
            ],
            8 => ['title' => '', 'image' => '0', 'robots' => ''],
        ], [7, 8], []);

        self::assertSame([7 => [
            'title' => 'À propos',
            'image' => 12,
            'robots' => 'noindex, follow',
            'citation_authors' => "Madore, Frédérick\n{ZMO}",
            'citation_date' => '2026-05',
        ]], $input->overrides);
        self::assertSame([], $input->invalidDates);
    }

    public function testOnlyTheSitesPagesAndKnownDirectivesAreRead(): void
    {
        $input = PageSeoInput::fromPost(
            [7 => ['title' => ['x'], 'robots' => 'none'], 99 => ['title' => 'Another site'], 'x' => 'y'],
            [7],
            []
        );
        self::assertSame([], $input->overrides);
        self::assertSame([], PageSeoInput::fromPost('nonsense', [7], [])->overrides);
    }

    public function testAnUnreadableDateIsReportedAndKeptAsTyped(): void
    {
        $input = PageSeoInput::fromPost([7 => ['citation_date' => '12 mai 2026']], [7], []);
        self::assertSame([7 => '12 mai 2026'], $input->invalidDates);
        self::assertSame('12 mai 2026', $input->overrides[7]['citation_date']);
    }

    public function testAPageTheRequestDoesNotMentionKeepsItsValues(): void
    {
        $stored = [7 => ['title' => 'Old'], 8 => ['title' => 'Added meanwhile'], 9 => ['title' => 'Deleted page']];
        $input = PageSeoInput::fromPost([7 => ['title' => '']], [7, 8], $stored);
        self::assertSame([8 => ['title' => 'Added meanwhile']], $input->overrides);
    }

    public function testChangedPagesAreNamedWhateverTheOrderOfTheirFields(): void
    {
        $stored = [7 => ['robots' => 'index, follow', 'title' => 'Same'], 8 => ['title' => 'Theirs']];
        $input = PageSeoInput::fromPost(
            [7 => ['title' => 'Same', 'robots' => 'index, follow'], 8 => ['title' => 'Mine'], 9 => ['title' => 'New']],
            [7, 8, 9],
            []
        );
        self::assertSame([8, 9], $input->changedFrom($stored));
    }
}
