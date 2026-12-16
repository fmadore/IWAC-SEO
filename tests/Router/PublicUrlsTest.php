<?php
declare(strict_types=1);

namespace IwacSeo\Test\Router;

use IwacSeo\Router\IwacIdentifier;
use IwacSeo\Router\PublicUrls;
use IwacSeo\Router\RecordUrl;
use IwacSeo\Service\LlmsTxt;
use IwacSeo\Service\RobotsTxt;
use IwacSeo\Test\Double\InMemoryIdentifierResolver;
use PHPUnit\Framework\TestCase;

final class PublicUrlsTest extends TestCase
{
    protected function tearDown(): void
    {
        PublicUrls::reset();
    }

    public function testIdentifierShapes(): void
    {
        foreach (['article', 'issue', 'video', 'document', 'image', 'reference', 'index'] as $kind) {
            self::assertSame(IwacIdentifier::ITEMS, IwacIdentifier::typeOf('iwac-' . $kind . '-0000123'), $kind);
        }
        self::assertSame(IwacIdentifier::ITEM_SETS, IwacIdentifier::typeOf('iwac-collection-0000012'));
        foreach (['IWAC-ARTICLE-0000123', 'iwac-article-000012', 'iwac-article-00001234', 'iwac-person-0000123', 'Q42', "iwac-article-0000123\n", ' iwac-article-0000123'] as $other) {
            self::assertNull(IwacIdentifier::typeOf($other), var_export($other, true));
        }
        self::assertFalse(IwacIdentifier::isValid(IwacIdentifier::ITEMS, 'iwac-collection-0000012'));
    }

    public function testTheConfigBlockIsReadStrictlyAndAbsentMeansOff(): void
    {
        self::assertSame(['bare_slugs' => [], 'identifier_urls' => false], PublicUrls::settings([]));
        self::assertSame(
            ['bare_slugs' => ['afrique_ouest', 'westafrica'], 'identifier_urls' => true],
            PublicUrls::settings(['iwac_seo' => ['urls' => [
                // As a local.config.php override appended by Laminas's merge.
                'bare_slugs' => ['afrique_ouest', 'westafrica', 'afrique_ouest', 'bad slug', 42, '../x'],
                'identifier_urls' => true,
            ]]])
        );
        $instance = require dirname(__DIR__, 2) . '/config/instance.config.php';
        self::assertSame(
            ['bare_slugs' => ['afrique_ouest', 'westafrica'], 'identifier_urls' => true],
            PublicUrls::settings($instance),
            'both changes are on for this instance'
        );
    }

    public function testUnconfiguredIsCore(): void
    {
        self::assertSame([], PublicUrls::bareSlugs());
        self::assertNull(PublicUrls::resolver());
        self::assertSame('12345', PublicUrls::resourceKey(IwacIdentifier::ITEMS, 12345));
    }

    public function testTheResolverIsUsedOnlyWhileIdentifierUrlsAreOn(): void
    {
        $resolver = new InMemoryIdentifierResolver([IwacIdentifier::ITEMS => [12345 => 'iwac-article-0000123']]);
        PublicUrls::configure([], true, $resolver);
        self::assertSame('iwac-article-0000123', PublicUrls::resourceKey(IwacIdentifier::ITEMS, 12345));
        self::assertSame('777', PublicUrls::resourceKey(IwacIdentifier::ITEMS, 777));
        PublicUrls::prefetch(IwacIdentifier::ITEMS, [1, 2]);
        PublicUrls::prefetch(IwacIdentifier::ITEMS, []);
        self::assertSame([[IwacIdentifier::ITEMS, [1, 2]]], $resolver->prefetches);

        $on = PublicUrls::fingerprint();
        PublicUrls::configure([], false, $resolver);
        self::assertSame('12345', PublicUrls::resourceKey(IwacIdentifier::ITEMS, 12345));
        self::assertNotSame($on, PublicUrls::fingerprint());
    }

    public function testLegacyPathsInConfiguredTextFollowTheBareSlugs(): void
    {
        $slugs = ['afrique_ouest', 'westafrica'];
        self::assertSame('/westafrica/', PublicUrls::withoutLegacyPrefix('/s/westafrica/', $slugs));
        self::assertSame('/westafrica', PublicUrls::withoutLegacyPrefix('/s/westafrica', $slugs));
        self::assertSame('French: /afrique_ouest/recherche)', PublicUrls::withoutLegacyPrefix('French: /s/afrique_ouest/recherche)', $slugs));
        self::assertSame('/s/staging/item', PublicUrls::withoutLegacyPrefix('/s/staging/item', $slugs), 'a site not listed keeps it');
        self::assertSame('/s/westafricax/', PublicUrls::withoutLegacyPrefix('/s/westafricax/', $slugs));
        self::assertSame('https://x.org/s/westafrica/', PublicUrls::withoutLegacyPrefix('https://x.org/s/westafrica/', $slugs), 'only root-relative paths');
        self::assertSame('/s/westafrica/', PublicUrls::withoutLegacyPrefix('/s/westafrica/', []));
    }

    public function testAnUnapiIdIsReadInEveryFormTheRoutesServe(): void
    {
        PublicUrls::configure(['westafrica'], true, new InMemoryIdentifierResolver([IwacIdentifier::ITEMS => [12345 => 'iwac-article-0000123']]));
        $cases = [
            'https://islam.zmo.de/s/westafrica/item/12345' => ['id' => 12345, 'site' => 'westafrica'],
            'https://islam.zmo.de/westafrica/item/12345' => ['id' => 12345, 'site' => 'westafrica'],
            'https://islam.zmo.de/westafrica/item/iwac-article-0000123' => ['id' => 12345, 'site' => 'westafrica'],
            'https://islam.zmo.de/s/afrique_ouest/item/IWAC-ARTICLE-0000123?lr_page=2#top' => ['id' => 12345, 'site' => 'afrique_ouest'],
            'https://islam.zmo.de/omeka/s/afrique_ouest/item/42/' => ['id' => 42, 'site' => 'afrique_ouest'],
            'https://islam.zmo.de/westafrica/item/iwac-article-0009999' => null,
            'https://islam.zmo.de/westafrica/item/iwac-collection-0000012' => null,
            'https://islam.zmo.de/westafrica/media/12345' => null,
            'https://islam.zmo.de/westafrica/item/12345x' => null,
            'not a url' => null,
        ];
        foreach ($cases as $url => $expected) {
            self::assertSame($expected, RecordUrl::item($url), $url);
        }
        PublicUrls::reset();
        self::assertNull(RecordUrl::item('https://islam.zmo.de/westafrica/item/iwac-article-0000123'), 'identifiers resolve only while they are URLs');
        self::assertSame(['id' => 12345, 'site' => 'westafrica'], RecordUrl::item('https://islam.zmo.de/s/westafrica/item/12345'));
    }

    public function testRobotsRulesCoverTheBarePathsAndKeepThePrefixedOnes(): void
    {
        $robots = new RobotsTxt(['/s/*/item?', '/search?'], ['/s/*/item?page='], ['westafrica']);
        $body = $robots->render(null);
        self::assertStringContainsString("Disallow: /s/*/item?\nDisallow: /westafrica/item?\n", $body);
        self::assertStringContainsString("Allow: /s/*/item?page=\nAllow: /westafrica/item?page=\n", $body);
        self::assertSame(1, substr_count($body, '/search?'), 'a rule outside the site prefix is not repeated');
        self::assertFalse($robots->allows('/westafrica/item?sort_by=title'));
        self::assertTrue($robots->allows('/westafrica/item?page=2'));
        self::assertTrue($robots->allows('/westafrica/item/iwac-article-0000123'));
    }

    public function testLlmsTxtPrintsTheBareFormOfConfiguredPaths(): void
    {
        $config = [
            'title' => 'IWAC',
            'notes' => ['Search in French at /s/afrique_ouest/recherche.'],
            'sections' => ['Website' => [
                ['title' => 'English site', 'url' => '/s/westafrica/', 'notes' => 'French: /s/afrique_ouest/'],
                ['title' => 'Staging', 'url' => '/s/staging/'],
            ]],
        ];
        $bare = (new LlmsTxt($config, ['afrique_ouest', 'westafrica']))->render('https://islam.zmo.de', true);
        self::assertStringContainsString('- Search in French at /afrique_ouest/recherche.', $bare);
        self::assertStringContainsString('- [English site](https://islam.zmo.de/westafrica/): French: /afrique_ouest/', $bare);
        self::assertStringContainsString('(https://islam.zmo.de/s/staging/)', $bare);

        $core = (new LlmsTxt($config))->render('https://islam.zmo.de', true);
        self::assertStringContainsString('(https://islam.zmo.de/s/westafrica/)', $core);
    }
}
