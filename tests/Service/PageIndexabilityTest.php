<?php
declare(strict_types=1);

namespace IwacSeo\Test\Service;

use IwacSeo\Service\PageIndexability;
use PHPUnit\Framework\TestCase;

final class PageIndexabilityTest extends TestCase
{
    public function testMergeKeepsEachDirectiveOnceAndTheRestrictiveSideWins(): void
    {
        self::assertSame('noindex, nofollow', PageIndexability::merge('noindex, nofollow', 'index, follow'));
        self::assertSame('follow, noindex', PageIndexability::merge('index, follow', 'noindex, follow'));
        self::assertSame('none', PageIndexability::merge('none', 'index, follow'));
        self::assertSame('nosnippet, index, follow', PageIndexability::merge('nosnippet', 'index, follow', 'Index'));
        self::assertSame('', PageIndexability::merge(null, ''));
    }

    public function testTheLargePreviewHintStaysOutOfARestrictedPage(): void
    {
        self::assertTrue(PageIndexability::allowsLargePreview(null));
        self::assertTrue(PageIndexability::allowsLargePreview('index, follow, nosnippet'));
        self::assertFalse(PageIndexability::allowsLargePreview('noindex, follow'));
        self::assertFalse(PageIndexability::allowsLargePreview('none'));
        self::assertFalse(PageIndexability::allowsLargePreview('max-image-preview:none'));
        self::assertFalse(PageIndexability::allowsLargePreview('index, noimageindex'));
    }
}
