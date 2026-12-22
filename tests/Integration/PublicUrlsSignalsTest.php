<?php
declare(strict_types=1);

namespace IwacSeo\Test\Integration;

use IwacSeo\Router\IwacIdentifier;
use IwacSeo\Router\PublicUrls;
use IwacSeo\Router\RecordUrl;
use IwacSeo\Service\CitationData;
use IwacSeo\Service\CitationKindMap;
use IwacSeo\Service\CitationMeta;
use IwacSeo\Service\HeadMetadata;
use IwacSeo\Service\HeadWriter;
use IwacSeo\Service\Hreflang;
use IwacSeo\Service\ResourceUrl;
use IwacSeo\Service\SettingsGate;
use IwacSeo\Service\Signposting;
use IwacSeo\Service\Sitemap\UrlsetWriter;
use IwacSeo\Service\Sitemap\XmlCache;
use IwacSeo\Service\SitemapGenerator;
use IwacSeo\Service\StructuredData;
use IwacSeo\Service\ZoteroRdf;
use IwacSeo\Test\Double\InMemoryIdentifierResolver;
use IwacSeo\Test\Double\InMemorySitemapRepository;
use Laminas\Router\Http\TreeRouteStack;
use Laminas\ServiceManager\ServiceManager;
use Laminas\Uri\Http as HttpUri;
use Laminas\View\Helper\Doctype;
use Laminas\View\Helper\HeadLink;
use Laminas\View\Helper\HeadMeta;
use Laminas\View\Helper\HeadScript;
use Laminas\View\Helper\HeadTitle;
use Laminas\View\Helper\ServerUrl;
use Laminas\View\Helper\Url;
use Laminas\View\HelperPluginManager;
use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Representation\AbstractRepresentation;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Representation\ItemSetRepresentation;
use Omeka\Api\Representation\MediaRepresentation;
use Omeka\Api\Representation\ResourceClassRepresentation;
use Omeka\Api\Representation\SiteRepresentation;
use Omeka\Api\Representation\ValueRepresentation;
use Omeka\Settings\Settings;
use PHPUnit\Framework\TestCase;

/**
 * Every URL signal the module prints, built from Omeka's own siteUrl() code
 * on the real Laminas url helper and the merged routes: the routes are the
 * only place the identifier and the bare prefix come from, and
 * ResourceUrl::forSite() needed no change to follow them.
 */
final class PublicUrlsSignalsTest extends TestCase
{
    private const ORIGIN = 'https://islam.zmo.de';
    private const FR = self::ORIGIN . '/afrique_ouest/item/iwac-article-0000123';
    private const EN = self::ORIGIN . '/westafrica/item/iwac-article-0000123';

    /** @var TreeRouteStack<\Laminas\Router\Http\HttpRouteInterface> */
    private TreeRouteStack $router;
    private HelperPluginManager $helpers;

    protected function setUp(): void
    {
        PublicUrls::configure(['afrique_ouest', 'westafrica'], true, new InMemoryIdentifierResolver([
            IwacIdentifier::ITEMS => [12345 => 'iwac-article-0000123'],
            IwacIdentifier::ITEM_SETS => [456 => 'iwac-collection-0000012'],
        ]));
        $this->router = PublicUrlsRoutingTest::moduleRouter();
        $this->router->setRequestUri(new HttpUri(self::ORIGIN . '/'));
        $this->helpers = new HelperPluginManager(new ServiceManager());
        $url = new Url();
        $url->setRouter($this->router);
        $this->helpers->setService(Url::class, $url);
        $serverUrl = new ServerUrl();
        $serverUrl->setScheme('https')->setHost('islam.zmo.de');
        $this->helpers->setService(ServerUrl::class, $serverUrl);
    }

    protected function tearDown(): void
    {
        PublicUrls::reset();
    }

    public function testOmekasOwnSiteUrlPrintsTheIdentifierUrl(): void
    {
        self::assertSame(self::FR, ResourceUrl::forSite($this->item(12345), 'afrique_ouest'));
        self::assertSame(self::EN, ResourceUrl::forSite($this->item(12345), 'westafrica'));
        self::assertSame(self::ORIGIN . '/westafrica/item/777', ResourceUrl::forSite($this->item(777), 'westafrica'));
        self::assertSame(
            self::ORIGIN . '/westafrica/item-set/iwac-collection-0000012',
            ResourceUrl::forSite($this->representation(ItemSetRepresentation::class, 456), 'westafrica')
        );
        self::assertSame(
            self::ORIGIN . '/westafrica/media/900',
            ResourceUrl::forSite($this->representation(MediaRepresentation::class, 900), 'westafrica')
        );
        // Relative links, as templates print them.
        self::assertSame('/afrique_ouest/item/iwac-article-0000123', $this->item(12345)->siteUrl('afrique_ouest'));
    }

    public function testWithBothSwitchesOffSiteUrlIsCores(): void
    {
        PublicUrls::reset();
        self::assertSame(self::ORIGIN . '/s/afrique_ouest/item/12345', ResourceUrl::forSite($this->item(12345), 'afrique_ouest'));
        self::assertSame(
            self::ORIGIN . '/s/afrique_ouest/item-set/456',
            ResourceUrl::forSite($this->representation(ItemSetRepresentation::class, 456), 'afrique_ouest')
        );
    }

    /** Canonical, og:url, hreflang, citation meta, unAPI id and Signposting cite-as. */
    public function testEveryHeadSignalCarriesTheNewUrl(): void
    {
        $kinds = new CitationKindMap([36 => 'newspaper'], 'item');
        $settings = new SettingsGate($this->settings([
            'iwac_seo_jsonld_enabled' => '0',
            'iwac_seo_citation_meta' => '1',
            'iwac_seo_unapi' => '1',
        ]));
        $metadata = new HeadMetadata(
            $settings,
            new HeadWriter(),
            new StructuredData([36 => 'NewsArticle'], 'CreativeWork'),
            new CitationMeta($kinds),
            new Hreflang(['sites' => ['afrique_ouest' => 'fr', 'westafrica' => 'en'], 'x_default' => 'afrique_ouest']),
            new ZoteroRdf($kinds, new CitationData($kinds)),
            null,
            new Signposting(
                new StructuredData([36 => 'NewsArticle'], 'CreativeWork'),
                new CitationData($kinds),
                new ZoteroRdf($kinds, new CitationData($kinds)),
                $settings,
            ),
        );
        $view = $this->renderer(self::FR);

        $body = html_entity_decode((string) $metadata->applyResource($view, $this->item(12345), $this->site('afrique_ouest')));

        $links = html_entity_decode($view->headLink()->toString());
        $meta = html_entity_decode($view->headMeta()->toString());
        self::assertStringContainsString('<link href="' . self::FR . '" rel="canonical">', $links);
        self::assertStringContainsString('href="' . self::FR . '" hreflang="fr"', $links);
        self::assertStringContainsString('href="' . self::EN . '" hreflang="en"', $links);
        self::assertStringContainsString('href="' . self::FR . '" hreflang="x-default"', $links);
        self::assertStringContainsString('property="og:url" content="' . self::FR . '"', $meta);
        self::assertStringContainsString('name="citation_public_url" content="' . self::FR . '"', $meta);
        self::assertStringContainsString('<abbr class="unapi-id" title="' . self::FR . '">', $body);
        self::assertSame(['rel' => 'cite-as', 'href' => self::FR], $metadata->signposts()[0]);
        self::assertStringNotContainsString('/s/', $links . $meta . $body);
        self::assertStringNotContainsString('/item/12345', $links . $meta . $body);

        // The unAPI id the page hands Zotero leads back to the item.
        self::assertSame(['id' => 12345, 'site' => 'afrique_ouest'], RecordUrl::item(self::FR));
    }

    public function testTheSitemapWritesTheIdentifierPathsOnTheBareSiteBase(): void
    {
        $repository = new InMemorySitemapRepository();
        $repository->items = [
            ['id' => 777, 'modified' => null, 'storage_id' => 'abc'],
            ['id' => 12345, 'modified' => null],
        ];
        $repository->itemSets = [['id' => 456, 'modified' => null]];
        $cache = sys_get_temp_dir() . '/iwac-seo-urls-' . bin2hex(random_bytes(4));
        $generator = new SitemapGenerator($repository, new UrlsetWriter(), new XmlCache($cache), ['include_images' => true]);
        $bases = [
            ['lang' => 'fr', 'base' => self::ORIGIN . '/afrique_ouest'],
            ['lang' => 'en', 'base' => self::ORIGIN . '/westafrica'],
        ];
        try {
            $items = (string) $generator->buildItems(self::ORIGIN . '/afrique_ouest', 1, 1, 0, $bases, self::ORIGIN . '/afrique_ouest')?->xml;
            $sets = $generator->buildItemSets(self::ORIGIN . '/afrique_ouest', 1, 0, $bases)->xml;
        } finally {
            (new XmlCache($cache))->destroy();
        }

        self::assertStringContainsString('<loc>' . self::FR . '</loc>', $items);
        self::assertStringContainsString('hreflang="en" href="' . self::EN . '"', $items);
        self::assertStringContainsString('<loc>' . self::ORIGIN . '/afrique_ouest/item/777</loc>', $items);
        self::assertStringContainsString('<image:loc>' . self::ORIGIN . '/files/large/abc.jpg</image:loc>', $items, 'files live at the install root, not under the site');
        self::assertStringContainsString('<loc>' . self::ORIGIN . '/afrique_ouest/item-set/iwac-collection-0000012</loc>', $sets);
        self::assertStringNotContainsString('/s/', $items . $sets);
    }

    // ─── Fixtures ───────────────────────────────────────────────────────────

    private function item(int $id): ItemRepresentation
    {
        $class = $this->createStub(ResourceClassRepresentation::class);
        $class->method('id')->willReturn(36);
        $class->method('label')->willReturn('Article');
        $values = ['dcterms:title' => [$this->value('Le Hadj 2018')]];
        $item = self::getStubBuilder(ItemRepresentation::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['id', 'isPublic', 'value', 'media', 'itemSets', 'resourceClass', 'displayTitle', 'primaryMedia', 'thumbnail'])
            ->getStub();
        $item->method('id')->willReturn($id);
        $item->method('isPublic')->willReturn(true);
        $item->method('value')->willReturnCallback(static function (string $term, array $options = []) use ($values) {
            $matches = $values[$term] ?? [];
            return !empty($options['all']) ? $matches : ($matches[0] ?? null);
        });
        $item->method('media')->willReturn([]);
        $item->method('itemSets')->willReturn([]);
        $item->method('resourceClass')->willReturn($class);
        $item->method('displayTitle')->willReturn('Le Hadj 2018');
        $item->method('primaryMedia')->willReturn(null);
        $item->method('thumbnail')->willReturn(null);
        $this->withHelpers($item);
        return $item;
    }

    /**
     * A representation whose siteUrl() is Omeka's own code.
     *
     * @param class-string<ItemSetRepresentation|MediaRepresentation> $class
     */
    private function representation(string $class, int $id): AbstractRepresentation
    {
        $resource = self::getStubBuilder($class)->disableOriginalConstructor()->onlyMethods(['id'])->getStub();
        $resource->method('id')->willReturn($id);
        $this->withHelpers($resource);
        return $resource;
    }

    private function withHelpers(AbstractRepresentation $representation): void
    {
        $property = new \ReflectionProperty(AbstractRepresentation::class, 'viewHelperManager');
        $property->setValue($representation, $this->helpers);
    }

    private function renderer(string $currentUrl): PhpRenderer
    {
        $view = new PhpRenderer();
        $helpers = new HelperPluginManager(new ServiceManager());
        foreach (['doctype' => new Doctype(), 'headMeta' => new HeadMeta(), 'headLink' => new HeadLink(), 'headScript' => new HeadScript(), 'headTitle' => new HeadTitle()] as $name => $helper) {
            $helper->setView($view);
            $helpers->setService($name, $helper);
        }
        $helpers->setService('url', $this->helpers->get('url'));
        $helpers->setService(
            'serverUrl',
            static fn (bool|string|null $arg = null): string => is_string($arg) ? self::ORIGIN . $arg : $currentUrl
        );
        $site = $this->site('afrique_ouest');
        $helpers->setService('currentSite', static fn (): SiteRepresentation => $site);
        $view->setHelperPluginManager($helpers);
        return $view;
    }

    private function site(string $slug): SiteRepresentation
    {
        $site = $this->createStub(SiteRepresentation::class);
        $site->method('slug')->willReturn($slug);
        $site->method('title')->willReturn('Islam West Africa Collection');
        $site->method('isPublic')->willReturn(true);
        return $site;
    }

    private function value(string $text): ValueRepresentation
    {
        $value = $this->createStub(ValueRepresentation::class);
        $value->method('value')->willReturn($text);
        $value->method('isPublic')->willReturn(true);
        $value->method('lang')->willReturn(null);
        $value->method('__toString')->willReturn($text);
        $value->method('valueResource')->willReturn(null);
        $value->method('uri')->willReturn(null);
        return $value;
    }

    /** @param array<string,string> $values */
    private function settings(array $values): Settings
    {
        $settings = $this->createStub(Settings::class);
        $settings->method('get')->willReturnCallback(static fn (string $id, $default = null) => $values[$id] ?? $default);
        return $settings;
    }
}
