<?php
declare(strict_types=1);

namespace IwacSeo\Test\Integration;

use IwacSeo\Service\CitationData;
use IwacSeo\Service\CitationMeta;
use IwacSeo\Service\HeadMetadata;
use IwacSeo\Service\HeadWriter;
use IwacSeo\Service\Hreflang;
use IwacSeo\Service\SettingsGate;
use IwacSeo\Service\StructuredData;
use IwacSeo\Service\ZoteroRdf;
use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Representation\AssetRepresentation;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Representation\MediaRepresentation;
use Omeka\Api\Representation\ResourceClassRepresentation;
use Omeka\Api\Representation\SitePageRepresentation;
use PHPUnit\Framework\TestCase;

/**
 * What each kind of public page writes in its head, through Laminas's real
 * head-placeholder helpers and Omeka's real representation classes.
 */
final class HeadMetadataTest extends TestCase
{
    use MetadataFixtures;

    /** @var string[] */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $root) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($root);
        }
    }

    public function testHeadMetadataWritesThroughRealLaminasHelpers(): void
    {
        $view = $this->renderer();
        $settings = $this->settings([
            'iwac_seo_jsonld_enabled' => '0',
            'iwac_seo_citation_meta' => '1',
            'iwac_seo_unapi' => '0',
        ]);
        $head = new HeadWriter();
        $metadata = new HeadMetadata(
            new SettingsGate($settings),
            $head,
            new StructuredData([], 'CreativeWork'),
            new CitationMeta($this->kinds),
            new Hreflang(['enabled' => false]),
            new ZoteroRdf($this->kinds, new CitationData($this->kinds)),
        );

        $body = $metadata->applyResource($view, $this->item(), $this->site());

        self::assertNull($body);
        $headMeta = $this->decoded($view->headMeta()->toString());
        self::assertStringContainsString('name="description"', $headMeta);
        self::assertStringContainsString('A concise newspaper summary.', $headMeta);
        self::assertStringContainsString('property="og:title" content="A & B in West Africa"', $headMeta);
        self::assertStringContainsString('name="citation_title"', $headMeta);

        $headLink = $this->decoded($view->headLink()->toString());
        self::assertStringContainsString('rel="canonical"', $headLink);
        self::assertStringContainsString(self::CANONICAL, $headLink);
    }

    public function testJsonLdNoEscapeOptionDoesNotLeakToLaterScripts(): void
    {
        $view = $this->renderer();
        $writer = new HeadWriter();

        $writer->jsonLd($view, ['@context' => 'https://schema.org', 'name' => 'A & B']);
        $view->headScript()->appendScript('const label = "A & B";');
        $scripts = $this->decoded($view->headScript()->toString());

        self::assertStringContainsString('type="application/ld+json"', $scripts);
        self::assertMatchesRegularExpression(
            '#<script type="application/ld\+json">\s*\{.*"name": "A & B".*</script>#s',
            $scripts
        );
        self::assertMatchesRegularExpression(
            '#<script[^>]*>\s*//(?:<!\[CDATA\[|<!--).*const label = "A & B";#s',
            $scripts
        );
    }

    public function testLayoutGapFillUsesTheSharedFilterPolicy(): void
    {
        // /s/{site}/search is IwacSearch's controller, so no phase-1 listener
        // claims it and only the layout pass runs. Every facet permutation used
        // to emit a self-referential canonical and no robots directive, which
        // is what let ~1,300 legacy facet URLs into the index.
        $search = 'https://example.test/s/afrique_ouest/search';
        $view = $this->renderer($search . "?facet%5Bdcterms_type_ss%5D%5B9%5D=Article d'encyclopédie&page=2");
        $search .= '?facet%5Bdcterms_type_ss%5D%5B9%5D=Article%20d%27encyclop%C3%A9die&page=2';

        $this->metadata(['iwac_seo_noindex_browse' => '1'])->applyGlobals($view, $this->site());

        $headLink = $this->decoded($view->headLink()->toString());
        self::assertStringContainsString('rel="canonical"', $headLink);
        self::assertStringContainsString('href="' . $search . '"', $headLink);


        $headMeta = $this->decoded($view->headMeta()->toString());
        self::assertStringContainsString('name="robots" content="noindex, follow"', $headMeta);
        // og:url is the page's identity when shared; it must not disagree.
        self::assertStringContainsString('property="og:url" content="' . $search . '"', $headMeta);
    }

    public function testLayoutGapFillLeavesAQuerylessPageIndexable(): void
    {
        $search = 'https://example.test/s/afrique_ouest/search';
        $view = $this->renderer($search);

        $this->metadata(['iwac_seo_noindex_browse' => '1'])->applyGlobals($view, $this->site());

        self::assertStringContainsString(
            'href="' . $search . '"',
            $this->decoded($view->headLink()->toString())
        );
        // No indexing directive; only the large-preview hint every indexable page carries.
        self::assertStringContainsString(
            'name="robots" content="max-image-preview:large"',
            $this->decoded($view->headMeta()->toString())
        );
    }

    public function testBrowseKeepsPaginationIndexableAndSelfCanonical(): void
    {
        // Browse pagination is a genuine series: page 2 must not collapse onto
        // page 1, so the canonical here stays self-referential — noindex, not
        // the canonical, is what keeps the variant out of the index.
        $paged = 'https://example.test/s/afrique_ouest/item?page=2';
        $view = $this->renderer($paged);

        $this->metadata(['iwac_seo_noindex_browse' => '1'])->applyBrowse($view, $this->site());

        self::assertStringContainsString('href="' . $paged . '"', $this->decoded($view->headLink()->toString()));
        self::assertStringNotContainsString(
            'name="robots" content="noindex, follow"',
            $this->decoded($view->headMeta()->toString())
        );
    }

    /** @return array<string,array{string}> */
    public static function numericQueryKeys(): array
    {
        return [
            'zero' => ['?0=1'],
            'several digits beside a real filter' => ['?123=x&page=2'],
        ];
    }

    /**
     * A numeric query key reaches both canonical paths: the browse listener
     * and the layout gap-fill for routes nothing else claims. parse_str()
     * makes the key an int, which used to throw a TypeError (HTTP 500).
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('numericQueryKeys')]
    public function testANumericQueryKeyNeitherBreaksBrowseNorTheGapFill(string $query): void
    {
        $browse = 'https://example.test/s/afrique_ouest/item' . $query;
        $view = $this->renderer($browse);
        $this->metadata(['iwac_seo_noindex_browse' => '1'])->applyBrowse($view, $this->site());
        self::assertStringContainsString('href="' . $browse . '"', $this->decoded($view->headLink()->toString()));
        self::assertStringContainsString('content="noindex, follow"', $this->decoded($view->headMeta()->toString()));

        $other = 'https://example.test/s/afrique_ouest/search' . $query;
        $view = $this->renderer($other);
        $this->metadata(['iwac_seo_noindex_browse' => '1'])->applyGlobals($view, $this->site());
        self::assertStringContainsString('href="' . $other . '"', $this->decoded($view->headLink()->toString()));
        self::assertStringContainsString('content="noindex, follow"', $this->decoded($view->headMeta()->toString()));
    }

    /**
     * The sitemap pairs every item set's page across the two sites; the page
     * itself must say the same, on its clean URL only.
     */
    public function testAnItemSetPageCarriesItsHreflangAlternates(): void
    {
        $itemSet = $this->itemSet();
        $metadata = new HeadMetadata(
            new SettingsGate($this->settings(['iwac_seo_noindex_browse' => '1'])),
            new HeadWriter(),
            new StructuredData([], 'CreativeWork'),
            new CitationMeta($this->kinds),
            new Hreflang(['sites' => ['afrique_ouest' => 'fr', 'westafrica' => 'en'], 'x_default' => 'afrique_ouest']),
            new ZoteroRdf($this->kinds, new CitationData($this->kinds)),
        );

        $view = $this->renderer('https://example.test/s/afrique_ouest/item-set/9');
        $metadata->applyBrowse($view, $this->site(), $itemSet);
        $links = $this->decoded($view->headLink()->toString());
        self::assertStringContainsString('href="https://example.test/s/westafrica/item-set/9" hreflang="en"', $links);
        self::assertStringContainsString('href="https://example.test/s/afrique_ouest/item-set/9" hreflang="fr"', $links);
        self::assertStringContainsString('hreflang="x-default"', $links);

        // A filtered view of the set names no alternates: they would point
        // away from its own (self-referential, noindexed) canonical.
        $view = $this->renderer('https://example.test/s/afrique_ouest/item-set/9?sort_by=title');
        $metadata->applyBrowse($view, $this->site(), $itemSet);
        self::assertStringNotContainsString('hreflang=', $this->decoded($view->headLink()->toString()));
    }

    public function testAnItemSetPageDescribesTheSet(): void
    {
        $asset = $this->createStub(AssetRepresentation::class);
        $asset->method('assetUrl')->willReturn('https://example.test/files/asset/sidwaya.jpg');
        $asset->method('altText')->willReturn('Front page of Sidwaya');
        $itemSet = $this->itemSet(['dcterms:description' => 'State daily of Burkina Faso, founded in 1984.'], $asset);
        $home = $this->page(slug: 'accueil');
        $view = $this->renderer('https://example.test/s/afrique_ouest/item-set/9');

        $metadata = $this->metadata([]);
        $metadata->applyBrowse($view, $this->site($home), $itemSet);
        $metadata->applyGlobals($view, $this->site($home));

        $meta = $this->decoded($view->headMeta()->toString());
        self::assertStringContainsString('name="description" content="State daily of Burkina Faso, founded in 1984."', $meta);
        self::assertStringContainsString('property="og:title" content="Sidwaya"', $meta);
        self::assertStringContainsString('property="og:image" content="https://example.test/files/asset/sidwaya.jpg"', $meta);
        self::assertStringContainsString('property="og:image:alt" content="Front page of Sidwaya"', $meta);
        $data = $this->jsonLd($view);
        self::assertSame('Collection', $data['@type']);
        self::assertSame('Sidwaya', $data['name']);
        self::assertSame(
            [
                ["Collection Islam Afrique de l'Ouest", 'https://example.test/s/afrique_ouest/page/accueil'],
                ['Sidwaya', 'https://example.test/s/afrique_ouest/item-set/9'],
            ],
            $this->breadcrumb($view)
        );
    }

    public function testALaterPageOfAnItemSetIsNotTheSet(): void
    {
        $view = $this->renderer('https://example.test/s/afrique_ouest/item-set/9?page=2');
        $this->metadata([])->applyBrowse($view, $this->site(), $this->itemSet(['dcterms:description' => 'State daily.']));

        self::assertStringNotContainsString('State daily.', $view->headMeta()->toString());
        self::assertStringNotContainsString('ld+json', $view->headScript()->toString());
    }

    public function testAPageWithoutADescriptionIsDescribedByItsOpeningText(): void
    {
        $page = $this->page([
            ['pageTitle', []],
            ['html', ['html' => '<h2>Historique du projet</h2>']],
            ['html', ['html' => '<h2>Origines</h2><p>La <em>CIAO</em>, collection en libre accès, documente l’islam&nbsp;en Afrique de l’Ouest.</p><script>x()</script>']],
        ]);
        $settings = ['iwac_seo_default_description' => 'The whole site.'];

        $view = $this->renderer();
        $metadata = $this->metadata($settings);
        $metadata->applyPage($view, $page, $this->site(), [], false);
        $metadata->applyGlobals($view, $this->site());
        $opening = 'La CIAO, collection en libre accès, documente l’islam en Afrique de l’Ouest.';
        self::assertSame([$opening], $this->metaContents($view->headMeta()->toString(), 'description'));

        // An editor's own text comes first.
        $view = $this->renderer();
        $this->metadata($settings)->applyPage($view, $page, $this->site(), ['description' => 'By hand.'], false);
        self::assertSame(['By hand.'], $this->metaContents($view->headMeta()->toString(), 'description'));

        // The home page stands for the site, and so does the site's description.
        $view = $this->renderer();
        $metadata = $this->metadata($settings);
        $metadata->applyPage($view, $page, $this->site(), [], true);
        $metadata->applyGlobals($view, $this->site());
        self::assertSame(['The whole site.'], $this->metaContents($view->headMeta()->toString(), 'description'));
    }

    public function testAPageWithNoProseFallsBackToTheSiteDescription(): void
    {
        $view = $this->renderer();
        $metadata = $this->metadata(['iwac_seo_default_description' => 'The whole site.']);
        $metadata->applyPage($view, $this->page([['iwacSearch', []]]), $this->site(), [], false);
        $metadata->applyGlobals($view, $this->site());
        self::assertSame(['The whole site.'], $this->metaContents($view->headMeta()->toString(), 'description'));
    }

    public function testTheWebSiteNamesTheHomePageItself(): void
    {
        $home = $this->page(slug: 'accueil');
        $view = $this->renderer();
        $this->metadata([])->applyPage($view, $home, $this->site($home), [], true);
        self::assertSame('https://example.test/s/afrique_ouest/page/accueil', $this->jsonLd($view)['url']);

        // Without a home page, the site URL: no trailing slash, which matches no route.
        $view = $this->renderer();
        $this->metadata([])->applyPage($view, $home, $this->site(), [], true);
        self::assertSame('https://example.test/s/afrique_ouest', $this->jsonLd($view)['url']);
    }

    public function testResourceCanonicalSurvivesTheLayoutGapFill(): void
    {
        // A paginated resource page (?page=N on the linked-resources table)
        // canonicalises to the resource itself, and phase 2 must not touch it.
        $view = $this->renderer(self::CANONICAL . '?page=380');
        $metadata = $this->metadata([
            'iwac_seo_jsonld_enabled' => '0',
            'iwac_seo_citation_meta'  => '0',
            'iwac_seo_unapi'          => '0',
            'iwac_seo_noindex_browse' => '1',
        ]);

        $metadata->applyResource($view, $this->item(), $this->site());
        $metadata->applyGlobals($view, $this->site());

        $headLink = $this->decoded($view->headLink()->toString());
        self::assertStringContainsString('href="' . self::CANONICAL . '"', $headLink);
        self::assertStringNotContainsString('page=380', $headLink);
        self::assertStringContainsString(
            'name="robots" content="max-image-preview:large"',
            $this->decoded($view->headMeta()->toString())
        );
    }

    public function testAGenericFileIconIsNotAVideoThumbnail(): void
    {
        // item 15883: the mp4 yielded no still, so thumbnailUrl('large')
        // answers with Omeka's video.png icon. That is not a picture of the
        // video, so the VideoObject claims no thumbnail and og:image is left
        // to the site default (none configured here).
        $media = $this->createStub(MediaRepresentation::class);
        $media->method('hasThumbnails')->willReturn(false);
        $media->method('thumbnailUrl')->willReturn('https://example.test/application/asset/thumbnails/video.png');
        $media->method('isPublic')->willReturn(true);
        $media->method('mediaType')->willReturn('video/mp4');
        $media->method('originalUrl')->willReturn('https://example.test/files/original/tape.mp4');
        $item = $this->videoItem($media, null);

        $view = $this->renderer();
        $this->videoMetadata()->applyResource($view, $item, $this->site());

        $data = $this->jsonLd($view);
        self::assertSame('VideoObject', $data['@type']);
        self::assertArrayNotHasKey('thumbnailUrl', $data);
        self::assertArrayNotHasKey('image', $data);
        self::assertSame('https://example.test/files/original/tape.mp4', $data['contentUrl']);
        self::assertStringNotContainsString('video.png', $this->decoded($view->headMeta()->toString()));
    }

    public function testAnAssignedAssetIsTheVideoThumbnail(): void
    {
        // The editor's fix for such a record: assign an asset as the item's
        // thumbnail. It outranks the media's own derivative.
        $media = $this->createStub(MediaRepresentation::class);
        $media->method('hasThumbnails')->willReturn(true);
        $media->method('thumbnailUrl')->willReturn('https://example.test/files/large/frame.jpg');
        $media->method('isPublic')->willReturn(true);
        $media->method('mediaType')->willReturn('video/mp4');
        $media->method('originalUrl')->willReturn('https://example.test/files/original/tape.mp4');
        $asset = $this->createStub(AssetRepresentation::class);
        $asset->method('assetUrl')->willReturn('https://example.test/files/asset/still.jpg');
        $item = $this->videoItem($media, $asset);

        $view = $this->renderer();
        $this->videoMetadata()->applyResource($view, $item, $this->site());

        $data = $this->jsonLd($view);
        self::assertSame('https://example.test/files/asset/still.jpg', $data['thumbnailUrl']);
        self::assertSame('https://example.test/files/asset/still.jpg', $data['image']);
    }

    public function testAMediaWithItsOwnDerivativeIsTheVideoThumbnail(): void
    {
        $media = $this->createStub(MediaRepresentation::class);
        $media->method('hasThumbnails')->willReturn(true);
        $media->method('thumbnailUrl')->willReturn('https://example.test/files/large/frame.jpg');
        $media->method('isPublic')->willReturn(true);
        $media->method('mediaType')->willReturn('image/jpeg');
        $media->method('originalUrl')->willReturn('https://example.test/files/original/frame.jpg');
        $item = $this->videoItem($media, null);

        $view = $this->renderer();
        $this->videoMetadata()->applyResource($view, $item, $this->site());

        self::assertSame('https://example.test/files/large/frame.jpg', $this->jsonLd($view)['thumbnailUrl']);
    }

    public function testTheShareImageCarriesItsAltTextAndItsSize(): void
    {
        $files = $this->fileStore(['large/scan.jpg' => [1200, 800]]);
        $media = $this->thumbnailMedia('https://example.test/files/large/scan.jpg', 'Front page of Fraternité Matin, 13 May 2025');
        $view = $this->renderer();

        $this->shareMetadata(new \IwacSeo\Service\ImageDimensions($files))
            ->applyResource($view, $this->videoItem($media, null), $this->site());

        $headMeta = $this->decoded($view->headMeta()->toString());
        self::assertStringContainsString('property="og:image" content="https://example.test/files/large/scan.jpg"', $headMeta);
        self::assertStringContainsString('property="og:image:width" content="1200"', $headMeta);
        self::assertStringContainsString('property="og:image:height" content="800"', $headMeta);
        self::assertStringContainsString('property="og:image:alt" content="Front page of Fraternité Matin, 13 May 2025"', $headMeta);
        self::assertStringContainsString('name="twitter:image:alt" content="Front page of Fraternité Matin, 13 May 2025"', $headMeta);
        // The structured properties follow og:image, as Open Graph orders them.
        self::assertLessThan(strpos($headMeta, 'og:image:width'), strpos($headMeta, 'property="og:image"'));
    }

    public function testAPictureWithNoAltTextIsDescribedByTheRecordTitle(): void
    {
        $media = $this->thumbnailMedia('https://example.test/files/large/scan.jpg', null);
        $view = $this->renderer();

        // No file store: the size is unknown, and so left out, not guessed.
        $this->shareMetadata()->applyResource($view, $this->videoItem($media, null), $this->site());

        $headMeta = $this->decoded($view->headMeta()->toString());
        self::assertStringContainsString('property="og:image:alt" content="A tape"', $headMeta);
        self::assertStringContainsString('name="twitter:image:alt" content="A tape"', $headMeta);
        self::assertStringNotContainsString('og:image:width', $headMeta);
        self::assertStringNotContainsString('og:image:height', $headMeta);
    }

    /** The site's share graphic stands in for a record with no picture; it is not a picture of the record. */
    public function testTheSiteShareGraphicIsDescribedAsItselfNotAsTheRecord(): void
    {
        $files = $this->fileStore(['asset/logo.png' => [1200, 630]]);
        $view = $this->renderer();
        $this->withAssets($view, [7 => ['https://example.test/files/asset/logo.png', null]]);
        $metadata = $this->shareMetadata(new \IwacSeo\Service\ImageDimensions($files), ['iwac_seo_default_share_image' => '7']);

        $metadata->applyResource($view, $this->videoItem(null, null), $this->site());

        $headMeta = $this->decoded($view->headMeta()->toString());
        self::assertStringContainsString('property="og:image" content="https://example.test/files/asset/logo.png"', $headMeta);
        self::assertStringContainsString('property="og:image:width" content="1200"', $headMeta);
        self::assertStringContainsString('property="og:image:alt" content="Collection Islam Afrique de l\'Ouest"', $headMeta);
        self::assertStringNotContainsString('A tape', $this->imageTags($headMeta));
    }

    public function testAnAssetsOwnAltTextDescribesIt(): void
    {
        $view = $this->renderer();
        $this->withAssets($view, [7 => ['https://example.test/files/asset/logo.png', 'The IWAC logo: a lamp over a map of West Africa']]);

        $this->shareMetadata(null, ['iwac_seo_default_share_image' => '7'])->applyGlobals($view, $this->site());

        self::assertStringContainsString(
            'property="og:image:alt" content="The IWAC logo: a lamp over a map of West Africa"',
            $this->decoded($view->headMeta()->toString())
        );
    }

    public function testLargeImagePreviewJoinsAnIndexDirective(): void
    {
        $view = $this->renderer();
        $metadata = $this->shareMetadata();

        $metadata->applyPage($view, $this->page(), $this->site(), ['robots' => 'index, follow'], false);
        $metadata->applyGlobals($view, $this->site());

        self::assertSame(['index, follow, max-image-preview:large'], $this->robots($view));
    }

    /** @return array<string,array{0:array<string,string>,1:array<string,mixed>,2:string}> */
    public static function noindexSources(): array
    {
        return [
            'page override' => [['robots' => 'noindex, follow'], [], 'https://example.test/s/afrique_ouest/page/about'],
            'staging switch' => [[], ['iwac_seo_noindex_site' => '1'], 'https://example.test/s/afrique_ouest/page/about'],
            'filtered variant' => [[], ['iwac_seo_noindex_browse' => '1'], 'https://example.test/s/afrique_ouest/search?q=tabaski'],
        ];
    }

    /**
     * @param array<string,string> $overrides
     * @param array<string,mixed> $settings
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('noindexSources')]
    public function testANoindexPageCarriesNoPreviewHint(array $overrides, array $settings, string $url): void
    {
        $view = $this->renderer($url);
        $metadata = $this->shareMetadata(null, $settings);

        if ($overrides !== []) {
            $metadata->applyPage($view, $this->page(), $this->site(), $overrides, false);
        }
        $metadata->applyGlobals($view, $this->site());

        $robots = $this->robots($view);
        self::assertCount(1, $robots);
        self::assertStringStartsWith('noindex', $robots[0]);
        self::assertStringNotContainsString('max-image-preview', $robots[0]);
    }

    /** Merged, not competing: a noindex written after the hint still wins, and replaces the tag. */
    public function testTheHintNeverBlocksALaterNoindex(): void
    {
        $view = $this->renderer();
        $writer = new HeadWriter();

        $writer->largeImagePreview($view);
        self::assertSame(['max-image-preview:large'], $this->robots($view));

        $writer->robots($view, 'noindex, follow');
        self::assertSame(['noindex, follow'], $this->robots($view));

        $writer->robots($view, 'noindex, nofollow', true);
        self::assertSame(['noindex, nofollow'], $this->robots($view));
    }

    /**
     * A robots tag the theme or another module wrote first survives the
     * module's writes: its noindex is kept and keeps the hint out, and a
     * permissive one gains the hint beside its own directives.
     */
    public function testARobotsTagWrittenFirstIsKeptNotReplaced(): void
    {
        $view = $this->renderer();
        $view->headMeta()->setName('robots', 'noindex, nofollow');
        $writer = new HeadWriter();
        $writer->largeImagePreview($view);
        self::assertSame(['noindex, nofollow'], $this->robots($view));
        $writer->robots($view, 'index, follow');
        self::assertSame(['noindex, nofollow'], $this->robots($view), 'the restrictive directive wins');

        $view = $this->renderer();
        $view->headMeta()->setName('robots', 'max-image-preview:standard');
        $writer = new HeadWriter();
        $writer->largeImagePreview($view);
        self::assertSame(['max-image-preview:standard'], $this->robots($view), 'an existing preview size is not overridden');

        $view = $this->renderer();
        $view->headMeta()->setName('robots', 'nosnippet');
        $writer = new HeadWriter();
        $writer->robots($view, 'index, follow');
        $writer->largeImagePreview($view);
        self::assertSame(['nosnippet, index, follow, max-image-preview:large'], $this->robots($view));
    }

    /** @return string[] the content of every robots meta tag */
    private function robots(PhpRenderer $view): array
    {
        preg_match_all('/<meta name="robots" content="([^"]*)"/', $this->decoded($view->headMeta()->toString()), $m);
        return $m[1];
    }

    /** Only the image-related tags, so a test can ask what they say without the title tags in the way. */
    private function imageTags(string $headMeta): string
    {
        return implode("\n", preg_grep('/image/', explode("\n", $headMeta)) ?: []);
    }

    /**
     * A throwaway local file store holding image headers of the given sizes —
     * enough for getimagesize(), which reads no further.
     *
     * @param array<string,array{0:int,1:int}> $files path under files/ => [width, height]
     */
    private function fileStore(array $files): string
    {
        $root = sys_get_temp_dir() . '/iwac-seo-files-' . bin2hex(random_bytes(4));
        foreach ($files as $path => [$width, $height]) {
            $file = $root . '/' . $path;
            @mkdir(dirname($file), 0777, true);
            file_put_contents($file, "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', $width, $height) . "\x08\x02\x00\x00\x00" . pack('N', 0));
        }
        $this->tempFiles[] = $root;
        return $root;
    }

    /** @return MediaRepresentation&\PHPUnit\Framework\MockObject\Stub a public media with a large derivative */
    private function thumbnailMedia(string $large, ?string $alt): MediaRepresentation
    {
        $media = $this->createStub(MediaRepresentation::class);
        $media->method('hasThumbnails')->willReturn(true);
        $media->method('thumbnailUrl')->willReturn($large);
        $media->method('isPublic')->willReturn(true);
        $media->method('mediaType')->willReturn('image/jpeg');
        $media->method('originalUrl')->willReturn(str_replace('/large/', '/original/', $large));
        $media->method('altTextResolved')->willReturn($alt);
        return $media;
    }

    /**
     * Answer `$view->api()->read('assets', $id)` from a fixed table.
     *
     * @param array<int,array{0:string,1:?string}> $assets id => [url, alt text]
     */
    private function withAssets(PhpRenderer $view, array $assets): void
    {
        $mocks = [];
        foreach ($assets as $id => [$url, $alt]) {
            $asset = $this->createStub(AssetRepresentation::class);
            $asset->method('assetUrl')->willReturn($url);
            $asset->method('altText')->willReturn($alt);
            $mocks[$id] = $asset;
        }
        $view->getHelperPluginManager()->setService('api', static fn () => new class ($mocks) {
            /** @param array<int,AssetRepresentation> $assets */
            public function __construct(private array $assets)
            {
            }

            public function read(string $resource, int $id): object
            {
                return new class ($this->assets[$id]) {
                    public function __construct(private object $content)
                    {
                    }

                    public function getContent(): object
                    {
                        return $this->content;
                    }
                };
            }
        });
    }

    /**
     * The head pipeline with JSON-LD and citations off, for the share-card
     * and robots tests.
     *
     * @param array<string,mixed> $settings
     */
    private function shareMetadata(?\IwacSeo\Service\ImageDimensions $dimensions = null, array $settings = []): HeadMetadata
    {
        return new HeadMetadata(
            new SettingsGate($this->settings($settings + [
                'iwac_seo_jsonld_enabled' => '0',
                'iwac_seo_citation_meta' => '0',
                'iwac_seo_unapi' => '0',
            ])),
            new HeadWriter(),
            $this->structuredData(),
            new CitationMeta($this->kinds),
            new Hreflang(['enabled' => false]),
            new ZoteroRdf($this->kinds, new CitationData($this->kinds)),
            $dimensions,
        );
    }

    /** The head pipeline with JSON-LD on and the class map above, for the thumbnail tests. */
    private function videoMetadata(): HeadMetadata
    {
        return new HeadMetadata(
            new SettingsGate($this->settings(['iwac_seo_jsonld_enabled' => '1', 'iwac_seo_citation_meta' => '0', 'iwac_seo_unapi' => '0'])),
            new HeadWriter(),
            $this->structuredData(),
            new CitationMeta($this->kinds),
            new Hreflang(['enabled' => false]),
            new ZoteroRdf($this->kinds, new CitationData($this->kinds)),
        );
    }

    /**
     * A video item whose thumbnail sources are the test's to set: the primary
     * media (with or without derivatives) and an optional assigned asset.
     *
     * @return ItemRepresentation
     */
    private function videoItem(?MediaRepresentation $primary, ?AssetRepresentation $asset): ItemRepresentation
    {
        $class = $this->createStub(ResourceClassRepresentation::class);
        $class->method('id')->willReturn(38);
        $class->method('label')->willReturn('Audiovisual document');

        $values = ['dcterms:title' => [$this->value('A tape')], 'dcterms:date' => [$this->value('2022-07-01')]];
        $item = $this->createStub(ItemRepresentation::class);
        $item->method('id')->willReturn(42);
        $item->method('value')->willReturnCallback(
            static function (string $term, array $options = []) use ($values) {
                $matches = $values[$term] ?? [];
                return !empty($options['all']) ? $matches : ($matches[0] ?? null);
            }
        );
        $item->method('media')->willReturn($primary ? [$primary] : []);
        $item->method('resourceClass')->willReturn($class);
        $item->method('displayTitle')->willReturn('A tape');
        $item->method('siteUrl')->willReturn(self::CANONICAL);
        $item->method('primaryMedia')->willReturn($primary);
        $item->method('thumbnail')->willReturn($asset);
        $item->method('itemSets')->willReturn([]);
        return $item;
    }

    /**
     * The first non-breadcrumb JSON-LD document the view was given.
     *
     * @return array<mixed>
     */
    private function jsonLd(PhpRenderer $view): array
    {
        $scripts = $this->decoded($view->headScript()->toString());
        preg_match_all('#<script type="application/ld\+json">\s*(\{.*?\})\s*</script>#s', $scripts, $matches);
        foreach ($matches[1] as $json) {
            $data = json_decode($json, true);
            if (is_array($data) && ($data['@type'] ?? null) !== 'BreadcrumbList') {
                return $data;
            }
        }
        self::fail('No JSON-LD document was written.');
    }

    /** @param array<string,mixed> $settings */
    private function metadata(array $settings): HeadMetadata
    {
        return new HeadMetadata(
            new SettingsGate($this->settings($settings)),
            new HeadWriter(),
            new StructuredData([], 'CreativeWork'),
            new CitationMeta($this->kinds),
            new Hreflang(['enabled' => false]),
            new ZoteroRdf($this->kinds, new CitationData($this->kinds)),
        );
    }

    /** @return list<array{string,string}> the breadcrumb's [name, URL] steps */
    private function breadcrumb(PhpRenderer $view): array
    {
        preg_match('#\{[^<]*"BreadcrumbList".*?(?=</script>)#s', $view->headScript()->toString(), $match);
        $data = json_decode($match[0] ?? '', true);
        self::assertIsArray($data);
        self::assertSame(range(1, count($data['itemListElement'])), array_column($data['itemListElement'], 'position'));
        return array_map(
            static fn (array $step): array => [$step['name'], $step['item']],
            $data['itemListElement']
        );
    }
}
