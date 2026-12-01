<?php
declare(strict_types=1);

namespace IwacSeo\Test\Integration;

use IwacSeo\Service\CitationData;
use IwacSeo\Service\CitationKindMap;
use IwacSeo\Service\CitationMeta;
use IwacSeo\Service\HeadMetadata;
use IwacSeo\Service\HeadWriter;
use IwacSeo\Service\Hreflang;
use IwacSeo\Service\SettingsGate;
use IwacSeo\Service\StructuredData;
use IwacSeo\Service\ZoteroRdf;
use Laminas\ServiceManager\ServiceManager;
use Laminas\View\Helper\Doctype;
use Laminas\View\Helper\HeadLink;
use Laminas\View\Helper\HeadMeta;
use Laminas\View\Helper\HeadScript;
use Laminas\View\Helper\HeadTitle;
use Laminas\View\HelperPluginManager;
use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Representation\AssetRepresentation;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Representation\MediaRepresentation;
use Omeka\Api\Representation\ResourceClassRepresentation;
use Omeka\Api\Representation\SitePageRepresentation;
use Omeka\Api\Representation\SiteRepresentation;
use Omeka\Api\Representation\ValueRepresentation;
use Omeka\Settings\Settings;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Exercises the metadata boundary against Omeka's real representation classes
 * and Laminas's real head-placeholder helpers. The representation instances
 * are PHPUnit fixtures, not local reimplementations of framework classes.
 */
final class MetadataIntegrationTest extends TestCase
{
    private const CANONICAL = 'https://example.test/s/afrique_ouest/item/42';

    private CitationKindMap $kinds;

    protected function setUp(): void
    {
        $config = require dirname(__DIR__, 2) . '/config/instance.config.php';
        $this->kinds = new CitationKindMap($config['iwac_seo']['citation']['class_kinds'], 'item');
    }

    public function testCitationMetaUsesRealLaminasHeadMetaContainer(): void
    {
        $view = $this->renderer();

        (new CitationMeta($this->kinds))->apply($view, $this->item(), self::CANONICAL);

        $metadata = $this->decoded($view->headMeta()->toString());
        self::assertStringContainsString('name="citation_title"', $metadata);
        self::assertStringContainsString('content="A & B in West Africa"', $metadata);
        self::assertStringContainsString('name="citation_author"', $metadata);
        self::assertStringContainsString('content="Frédérick Madore"', $metadata);
        self::assertStringContainsString('name="prism.publicationName"', $metadata);
        self::assertStringContainsString('content="Fraternité Matin"', $metadata);
        self::assertStringContainsString('name="DC.type" content="newspaperArticle"', $metadata);
        self::assertStringContainsString('name="DC.subject" content="Islam"', $metadata);
        self::assertStringContainsString('name="DC.subject" content="Côte d\'Ivoire"', $metadata);
        // Scholar's documented date form; Dublin Core keeps the stored value.
        self::assertStringContainsString('name="citation_publication_date" content="2025/5/13"', $metadata);
        self::assertStringContainsString('name="DC.date" content="2025-05-13"', $metadata);
    }

    public function testZoteroRdfUsesRealOmekaItemAndValueContracts(): void
    {
        $rdf = (new ZoteroRdf($this->kinds, new CitationData($this->kinds)))->render($this->item(), self::CANONICAL);

        self::assertNotNull($rdf);
        self::assertStringContainsString('<z:itemType>newspaperArticle</z:itemType>', $rdf);
        self::assertStringContainsString('<dc:title>A &amp; B in West Africa</dc:title>', $rdf);
        // An unlinked name is a literal Zotero splits itself, as citation_author is.
        self::assertStringContainsString('<dcterms:creator>Frédérick Madore</dcterms:creator>', $rdf);
        self::assertStringNotContainsString('<foaf:surname>Madore</foaf:surname>', $rdf);
        self::assertStringContainsString('<prism:publicationName>Fraternité Matin</prism:publicationName>', $rdf);
        self::assertStringContainsString('<bib:pages>3-4</bib:pages>', $rdf);
        self::assertStringContainsString('<rdf:value>iwac-article-0000042</rdf:value>', $rdf);
        self::assertStringContainsString(self::CANONICAL, $rdf);
    }

    public function testZoteroRdfSplitsOnlyANameTheRecordSplit(): void
    {
        $item = $this->resource(36, ['dcterms:title' => 'Un article', 'dcterms:creator' => [
            $this->authorityValue('Mirjam de Bruijn', 94, ['foaf:lastName' => 'de Bruijn', 'foaf:firstName' => 'Mirjam']),
            $this->value('Jean-Pierre Olivier de Sardan'),
        ]]);

        $rdf = (string) (new ZoteroRdf($this->kinds, new CitationData($this->kinds)))->render($item, self::CANONICAL);

        self::assertStringContainsString('<foaf:surname>de Bruijn</foaf:surname><foaf:givenName>Mirjam</foaf:givenName>', $rdf);
        self::assertStringContainsString('<dcterms:creator>Jean-Pierre Olivier de Sardan</dcterms:creator>', $rdf);
        self::assertStringNotContainsString('<foaf:surname>Sardan</foaf:surname>', $rdf);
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
        $itemSet = $this->getMockBuilder(\Omeka\Api\Representation\ItemSetRepresentation::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['siteUrl'])
            ->getMock();
        $itemSet->method('siteUrl')->willReturnCallback(
            static fn (string $slug): string => 'https://example.test/s/' . $slug . '/item-set/9'
        );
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

    /**
     * IWAC files an authority record under its category through the same
     * dcterms:isPartOf it uses for a parent organisation or containing place:
     * "Imam" (class 244) beside "Grande Mosquée de Ouagadougou" (class 9).
     * Only the linked record of the right class is a relationship.
     */
    public function testAPersonsCategoryAndPlaceAreNotAffiliations(): void
    {
        $data = $this->structuredData()->forResource(
            $this->resource(94, ['dcterms:title' => 'Un imam', 'dcterms:isPartOf' => [
                $this->classedLink('Grande Mosquée de Ouagadougou', 326, 9),
                $this->classedLink('Imam', 5, 244),
                $this->classedLink('Communauté musulmane du Burkina Faso', 798, 96),
            ]]),
            $this->site(),
            self::CANONICAL,
            null
        );

        self::assertSame('Person', $data['@type']);
        self::assertSame([[
            '@type' => 'Organization',
            'name' => 'Communauté musulmane du Burkina Faso',
            'url' => 'https://example.test/s/afrique_ouest/item/798',
        ]], $data['affiliation']);
    }

    public function testAPersonFiledOnlyUnderACategoryHasNoAffiliation(): void
    {
        $data = $this->structuredData()->forResource(
            $this->resource(94, ['dcterms:title' => 'Un imam', 'dcterms:isPartOf' => [$this->classedLink('Imam', 5, 244)]]),
            $this->site(),
            self::CANONICAL,
            null
        );

        self::assertArrayNotHasKey('affiliation', $data);
    }

    public function testAnOrganisationsCategoryIsNotItsParent(): void
    {
        $data = $this->structuredData()->forResource(
            $this->resource(96, ['dcterms:title' => 'Une association', 'dcterms:isPartOf' => [
                $this->classedLink('Organisation islamique', 6, 244),
            ]]),
            $this->site(),
            self::CANONICAL,
            null
        );

        self::assertSame('Organization', $data['@type']);
        self::assertArrayNotHasKey('parentOrganization', $data);
    }

    public function testAPlaceIsContainedInItsCountryNotItsCategory(): void
    {
        // Item 326 on the live site: ['Mosquée', 'Burkina Faso'], category first.
        $data = $this->structuredData()->forResource(
            $this->resource(9, ['dcterms:title' => 'Grande mosquée de Pouytenga', 'dcterms:isPartOf' => [
                $this->classedLink('Mosquée', 7, 244),
                $this->classedLink('Burkina Faso', 284, 9),
            ]]),
            $this->site(),
            self::CANONICAL,
            null
        );

        self::assertSame([
            '@type' => 'Place',
            'name' => 'Burkina Faso',
            'url' => 'https://example.test/s/afrique_ouest/item/284',
        ], $data['containedInPlace']);
    }

    public function testACountryFiledUnderPaysIsContainedInNothing(): void
    {
        $data = $this->structuredData()->forResource(
            $this->resource(9, ['dcterms:title' => 'Bénin', 'dcterms:isPartOf' => [$this->classedLink('Pays', 8, 244)]]),
            $this->site(),
            self::CANONICAL,
            null
        );

        self::assertArrayNotHasKey('containedInPlace', $data);
    }

    public function testEventIntervalBecomesStartDateAndEndDate(): void
    {
        // Class 99 stands for an installation that has remapped a class to
        // Event in local.config.php — the only way the Event branch is now
        // reached, IWAC's own events being DefinedTerm. 55 of IWAC's 243 event
        // records hold an interval, and Google rejects one handed whole to
        // startDate as "not in ISO 8601 format".
        $data = $this->structuredData()->forResource(
            $this->resource(99, ['dcterms:date' => '1979-11-04/1981-01-20', 'dcterms:spatial' => 'Burkina Faso']),
            $this->site(),
            self::CANONICAL,
            null
        );

        self::assertSame('Event', $data['@type']);
        self::assertSame('1979-11-04', $data['startDate']);
        self::assertSame('1981-01-20', $data['endDate']);
        self::assertSame([['@type' => 'Place', 'name' => 'Burkina Faso']], $data['location']);
    }

    /**
     * A linked record without a resource class (an unclassed author record)
     * takes the role's type without looking the class map up under a null
     * key, which PHP 8.5 deprecates even behind `??`.
     */
    public function testALinkedRecordWithoutAClassIsTypedQuietly(): void
    {
        $deprecations = [];
        set_error_handler(static function (int $level, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;
            return true;
        }, E_DEPRECATED);
        try {
            $data = $this->structuredData()->forResource(
                $this->resource(36, ['dcterms:title' => 'Un article'], ['dcterms:creator' => ['Jane Doe', 7]]),
                $this->site(),
                self::CANONICAL,
                null
            );
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $deprecations);
        self::assertSame('Person', $data['author'][0]['@type']);
        self::assertSame('Jane Doe', $data['author'][0]['name']);
    }

    public function testEventWithASingleDateGetsNoEndDate(): void
    {
        $data = $this->structuredData()->forResource(
            $this->resource(99, ['dcterms:date' => '1997']),
            $this->site(),
            self::CANONICAL,
            null
        );

        self::assertSame('1997', $data['startDate']);
        self::assertArrayNotHasKey('endDate', $data);
    }

    public function testEventDropsADateNoValidatorCouldRead(): void
    {
        $data = $this->structuredData()->forResource(
            $this->resource(99, ['dcterms:date' => 'vers 1997', 'dcterms:spatial' => 'Burkina Faso']),
            $this->site(),
            self::CANONICAL,
            null
        );

        // Asserted against a node that is genuinely an Event, so the absence
        // means the date was rejected rather than the branch never running.
        self::assertSame('Event', $data['@type']);
        self::assertArrayHasKey('location', $data);
        self::assertArrayNotHasKey('startDate', $data);
        self::assertArrayNotHasKey('endDate', $data);
    }

    public function testBookReviewIsAScholarlyArticleAboutTheBook(): void
    {
        // Not a schema.org Review: Google's review snippet requires a
        // reviewRating that an academic book review does not have, so the type
        // would only ever be reported invalid.
        $data = $this->structuredData()->forResource(
            $this->resource(178, [
                'dcterms:title' => 'Brégand, Denise. -- Commerce caravanier…',
                'bibo:reviewOf' => 'Commerce caravanier et relations sociales au Bénin',
            ]),
            $this->site(),
            self::CANONICAL,
            null
        );

        self::assertSame('ScholarlyArticle', $data['@type']);
        self::assertArrayNotHasKey('itemReviewed', $data);
        self::assertSame(
            ['@type' => 'Book', 'name' => 'Commerce caravanier et relations sociales au Bénin'],
            $data['about']
        );
    }

    public function testAnOrdinaryArticleGetsNoAboutNode(): void
    {
        // about is keyed on bibo:reviewOf, not on the type, because book
        // reviews now share ScholarlyArticle with ordinary journal articles.
        $data = $this->structuredData()->forResource(
            $this->resource(35, ['dcterms:title' => 'An ordinary journal article']),
            $this->site(),
            self::CANONICAL,
            null
        );

        self::assertArrayNotHasKey('about', $data);
    }

    public function testVideoThumbnailComesFromTheItemNotTheSiteDefault(): void
    {
        $own = 'https://example.test/files/large/abc.jpg';
        $data = $this->structuredData()->forResource(
            $this->resource(38, ['dcterms:date' => '2022-07-01']),
            $this->site(),
            self::CANONICAL,
            $own,
            $own
        );

        self::assertSame($own, $data['thumbnailUrl']);
        self::assertArrayNotHasKey('uploadDate', $data);
    }

    /** @return array<string,array{string,?string}> */
    public static function videoExtents(): array
    {
        return [
            'minutes and seconds' => ['PT2M49S', 'PT2M49S'],
            'hours' => ['PT1H2M3S', 'PT1H2M3S'],
            'a page count' => ['Pages: 12', null],
            'a video standard' => ['PAL', null],
            'a date duration' => ['P3D', null],
            'empty designator' => ['PT', null],
        ];
    }

    /** VideoObject and AudioObject share one strict ISO 8601 duration check. */
    #[\PHPUnit\Framework\Attributes\DataProvider('videoExtents')]
    public function testOnlyAnIsoTimeDurationBecomesTheDuration(string $extent, ?string $expected): void
    {
        $data = $this->structuredData()->forResource(
            $this->resource(38, ['dcterms:title' => 'Video', 'dcterms:extent' => $extent]),
            $this->site(),
            self::CANONICAL,
            null
        );

        self::assertSame($expected, $data['duration'] ?? null);
    }

    public function testAPrivateFirstPublisherDoesNotHideAPublicOne(): void
    {
        $data = $this->structuredData()->forResource(
            $this->resource(36, [
                'dcterms:title' => 'Article',
                'dcterms:publisher' => [
                    $this->value('Hidden Gazette', public: false),
                    $this->value('Fraternité Matin'),
                ],
            ]),
            $this->site(),
            self::CANONICAL,
            null
        );

        self::assertSame('Fraternité Matin', $data['isPartOf']['name'] ?? null);
    }

    public function testAnEmptyLabelFallsBackToTheUri(): void
    {
        $value = $this->getMockBuilder(ValueRepresentation::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['value', 'isPublic', 'valueResource', 'uri'])
            ->getMock();
        $value->method('value')->willReturn('');
        $value->method('isPublic')->willReturn(true);
        $value->method('valueResource')->willReturn(null);
        $value->method('uri')->willReturn('https://www.wikidata.org/wiki/Q1');

        self::assertSame('https://www.wikidata.org/wiki/Q1', \IwacSeo\Service\MetadataValue::text($value));
    }

    public function testVideoWithoutItsOwnThumbnailClaimsNone(): void
    {
        // HeadMetadata never passes the site default as image; this pins that
        // StructuredData still keeps thumbnailUrl to the record's own picture
        // whatever a caller passes — it would tell Google the logo is a still.
        $data = $this->structuredData()->forResource(
            $this->resource(38, ['dcterms:date' => '2022-07-01']),
            $this->site(),
            self::CANONICAL,
            'https://example.test/files/asset/site-default.webp',
            null
        );

        self::assertArrayNotHasKey('thumbnailUrl', $data);
        self::assertSame('https://example.test/files/asset/site-default.webp', $data['image']);
    }

    public function testAVideoWithoutADescriptionIsDescribedFromItsOwnFacts(): void
    {
        // item 108664: no abstract, summary or description anywhere, which
        // Search Console reports as a missing required field. The record's
        // own facts are read out in the page's language instead.
        $data = $this->structuredData()->forResource(
            $this->resource(38, [
                'dcterms:title'    => 'La communauté musulmane a prié pour la paix',
                'dcterms:date'     => '2022-04-15',
                'dcterms:extent'   => 'PT2M49S',
                'dcterms:language' => 'Français',
                'dcterms:spatial'  => 'Burkina Faso',
            ], ['dcterms:publisher' => ['RTB - Radiodiffusion Télévision du Burkina', 108405]]),
            $this->site(),
            self::CANONICAL,
            null,
            null,
            'fr'
        );

        self::assertSame(
            'Enregistrement vidéo (2 min 49 s) publié par RTB - Radiodiffusion Télévision du Burkina '
            . "le 15 avril 2022, en français. Lieux : Burkina Faso. Collection Islam Afrique de l'Ouest.",
            $data['description']
        );
        // The same facts feed the structured properties as before.
        self::assertSame('2022-04-15', $data['datePublished']);
        self::assertSame(['@type' => 'Organization', 'name' => 'RTB - Radiodiffusion Télévision du Burkina'], $data['publisher']);
    }

    public function testAVideoWithItsOwnDescriptionKeepsIt(): void
    {
        $data = $this->structuredData()->forResource(
            $this->resource(38, [
                'dcterms:description' => 'Reportage sur la Tabaski à Ouagadougou.',
                'dcterms:date'        => '2022-04-15',
                'dcterms:extent'      => 'PT2M49S',
            ]),
            $this->site(),
            self::CANONICAL,
            null,
            null,
            'fr'
        );

        self::assertSame('Reportage sur la Tabaski à Ouagadougou.', $data['description']);
    }

    public function testOnlyVideosGetAComposedDescription(): void
    {
        // A journal article without an abstract is not a required-field
        // error, so nothing is composed for it.
        $data = $this->structuredData()->forResource(
            $this->resource(35, ['dcterms:title' => 'An article', 'dcterms:date' => '2020']),
            $this->site(),
            self::CANONICAL,
            null,
            null,
            'en'
        );

        self::assertArrayNotHasKey('description', $data);
    }

    public function testAVideoWithNoFactsBeyondItsTitleGetsNoDescription(): void
    {
        $data = $this->structuredData()->forResource(
            $this->resource(38, ['dcterms:title' => 'Untitled tape']),
            $this->site(),
            self::CANONICAL,
            null,
            null,
            'en'
        );

        self::assertArrayNotHasKey('description', $data);
    }

    public function testAGenericFileIconIsNotAVideoThumbnail(): void
    {
        // item 15883: the mp4 yielded no still, so thumbnailUrl('large')
        // answers with Omeka's video.png icon. That is not a picture of the
        // video, so the VideoObject claims no thumbnail and og:image is left
        // to the site default (none configured here).
        $media = $this->getMockBuilder(MediaRepresentation::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['hasThumbnails', 'thumbnailUrl', 'isPublic', 'mediaType', 'originalUrl'])
            ->getMock();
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
        $media = $this->getMockBuilder(MediaRepresentation::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['hasThumbnails', 'thumbnailUrl', 'isPublic', 'mediaType', 'originalUrl'])
            ->getMock();
        $media->method('hasThumbnails')->willReturn(true);
        $media->method('thumbnailUrl')->willReturn('https://example.test/files/large/frame.jpg');
        $media->method('isPublic')->willReturn(true);
        $media->method('mediaType')->willReturn('video/mp4');
        $media->method('originalUrl')->willReturn('https://example.test/files/original/tape.mp4');
        $asset = $this->getMockBuilder(AssetRepresentation::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['assetUrl'])
            ->getMock();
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
        $media = $this->getMockBuilder(MediaRepresentation::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['hasThumbnails', 'thumbnailUrl', 'isPublic', 'mediaType', 'originalUrl'])
            ->getMock();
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

    public function testHostedVideoIsEmbeddableFromItsSourceUrl(): void
    {
        // 1,743 of the 1,790 videos: fabio:hasURL names the YouTube watch page,
        // and embedUrl wants the player behind it.
        $data = $this->structuredData()->forResource(
            $this->resource(38, ['dcterms:date' => '2021-08-21'], [], [], [
                'fabio:hasURL' => 'https://www.youtube.com/watch?v=UENBMWutb-w',
            ]),
            $this->site(),
            self::CANONICAL,
            null,
            null
        );

        self::assertSame('https://www.youtube.com/embed/UENBMWutb-w', $data['embedUrl']);
        self::assertArrayNotHasKey('contentUrl', $data);
    }

    public function testVideoSourceThatIsNotAPlayerYieldsNoEmbedUrl(): void
    {
        // The archive's SoundCloud track and Wayback capture: a URL that does
        // not resolve to a player is worse than no embedUrl at all.
        $data = $this->structuredData()->forResource(
            $this->resource(38, ['dcterms:date' => '2021-08-21'], [], [], [
                'fabio:hasURL' => 'https://soundcloud.com/radio-omega/libertes-religieuses',
            ]),
            $this->site(),
            self::CANONICAL,
            null,
            null
        );

        self::assertArrayNotHasKey('embedUrl', $data);
    }

    public function testVideoWithNoSourceAtAllClaimsNoPlaybackUrl(): void
    {
        $data = $this->structuredData()->forResource(
            $this->resource(38, ['dcterms:date' => '2021-08-21']),
            $this->site(),
            self::CANONICAL,
            null,
            null
        );

        self::assertArrayNotHasKey('embedUrl', $data);
        self::assertArrayNotHasKey('contentUrl', $data);
    }

    public function testDigitisedVideoNamesTheFileItServes(): void
    {
        // The 44 DVD transfers hold no source URL; the video file is the item's
        // own media, which is what contentUrl asks for.
        $file = 'https://example.test/files/original/626a1e.mp4';
        $data = $this->structuredData()->forResource(
            $this->resource(38, ['dcterms:date' => '2019'], [], [
                $this->media('image/jpeg', 'https://example.test/files/original/cover.jpg'),
                $this->media('video/mp4', $file),
            ]),
            $this->site(),
            self::CANONICAL,
            null,
            null
        );

        self::assertSame($file, $data['contentUrl']);
        self::assertArrayNotHasKey('embedUrl', $data);
        // A year is all the archive holds; uploadDate is required all the same.
        self::assertArrayNotHasKey('uploadDate', $data);
    }

    public function testVideoIgnoresMediaThatAreNotThePlayableFile(): void
    {
        // contentUrl must point at content bytes: a cover image is not the
        // video, and a private media is not servable to the crawler at all.
        $data = $this->structuredData()->forResource(
            $this->resource(38, ['dcterms:date' => '2019-08-11'], [], [
                $this->media('image/jpeg', 'https://example.test/files/original/cover.jpg'),
                $this->media('video/mp4', 'https://example.test/files/original/private.mp4', false),
                $this->media('video/mp4', null),
            ]),
            $this->site(),
            self::CANONICAL,
            null,
            null
        );

        self::assertArrayNotHasKey('contentUrl', $data);
    }

    public function testNonVideoTypesGetNoPlaybackUrls(): void
    {
        $data = $this->structuredData()->forResource(
            $this->resource(178, ['dcterms:date' => '2019-08-11'], [], [
                $this->media('video/mp4', 'https://example.test/files/original/x.mp4'),
            ]),
            $this->site(),
            self::CANONICAL,
            null,
            null
        );

        self::assertSame('ScholarlyArticle', $data['@type']);
        self::assertArrayNotHasKey('contentUrl', $data);
        self::assertArrayNotHasKey('uploadDate', $data);
    }

    public function testConferencePaperNamesItsEventByUrlWhenTheEventIsARecord(): void
    {
        // isPartOf ranges over CreativeWork or URL. A linked event record has a
        // URL, so the cross-link survives without claiming a type.
        $data = $this->structuredData()->forResource(
            $this->resource(77, ['dcterms:date' => '2022-09-16'], [
                'dcterms:isPartOf' => ['Leibniz-Zentrum Moderner Orient Open Day', 186],
            ]),
            $this->site(),
            self::CANONICAL,
            null
        );

        self::assertSame('https://example.test/s/afrique_ouest/item/186', $data['isPartOf']);
    }

    public function testConferencePaperOmitsAnEventThatIsOnlyALiteralTitle(): void
    {
        // Ten of the nineteen hold the event as a bare string. There is no
        // in-range way to say that, and a name Google cannot dereference is not
        // worth a range violation.
        $data = $this->structuredData()->forResource(
            $this->resource(77, [
                'dcterms:date'       => '2022-09-16',
                'dcterms:isPartOf'   => 'Leibniz-Zentrum Moderner Orient Open Day',
                'dcterms:provenance' => 'Berlin',
            ]),
            $this->site(),
            self::CANONICAL,
            null
        );

        self::assertArrayNotHasKey('isPartOf', $data);
    }

    public function testEventAuthorityRecordIsADefinedTermNotAnEvent(): void
    {
        // Google's Event feature is for events bookable by the public; a 1997
        // congress is ineligible by that guideline however complete its record.
        $data = $this->structuredData()->forResource(
            $this->resource(54, ['dcterms:title' => 'Congrès OJEMAO (1997)', 'dcterms:date' => '1997']),
            $this->site(),
            self::CANONICAL,
            null
        );

        self::assertSame('DefinedTerm', $data['@type']);
        self::assertArrayNotHasKey('startDate', $data);
        self::assertArrayNotHasKey('location', $data);
    }

    public function testALanguageRecordGivesItsCode(): void
    {
        $tags = \IwacSeo\Service\LanguageCode::of($this->resource(36, ['dcterms:language' => [
            $this->languageValue('Français', 'fr'),
            $this->languageValue('Dendi', 'ddn'),
            // Mooré's record holds an unaccented name where the code belongs,
            // and Spanish's holds nothing: both are known by name.
            $this->languageValue('Mooré', 'Moore'),
            $this->languageValue('Espagnol', null),
            $this->languageValue('Français', 'fr'),
        ]]));

        self::assertSame(['fr', 'ddn', 'mos', 'es'], $tags);
    }

    public function testALanguageWithNoCodeOrKnownNameYieldsNoTag(): void
    {
        $data = $this->structuredData()->forResource(
            $this->resource(36, ['dcterms:language' => [$this->languageValue('Fulfulde', null)]]),
            $this->site(),
            self::CANONICAL,
            null
        );

        // Before, the name itself went into inLanguage, which wants a BCP 47 tag.
        self::assertArrayNotHasKey('inLanguage', $data);
    }

    public function testAPrivateLanguageIsNotPublished(): void
    {
        self::assertSame([], \IwacSeo\Service\LanguageCode::of($this->resource(36, ['dcterms:language' => [
            $this->languageValue('Haoussa', 'ha', false),
        ]])));
    }

    public function testInLanguageNamesEveryLanguageTheRecordIsIn(): void
    {
        $single = $this->structuredData()->forResource(
            $this->resource(36, ['dcterms:language' => [$this->languageValue('Mooré', 'Moore')]]),
            $this->site(),
            self::CANONICAL,
            null
        );
        $bilingual = $this->structuredData()->forResource(
            $this->resource(36, ['dcterms:language' => [
                $this->languageValue('Français', 'fr'),
                $this->languageValue('Arabe', 'ar'),
            ]]),
            $this->site(),
            self::CANONICAL,
            null
        );

        self::assertSame('mos', $single['inLanguage']);
        self::assertSame(['fr', 'ar'], $bilingual['inLanguage']);
    }

    /** Zotero files its Language field, and CSL reads its language, as a tag. */
    public function testCitationsCarryTheLanguageTag(): void
    {
        $item = $this->resource(36, [
            'dcterms:title' => 'Un article',
            'dcterms:date' => '2001-02-03',
            'dcterms:language' => [$this->languageValue('Kabyè', 'Kabiye')],
        ]);
        $view = $this->renderer();

        (new CitationMeta($this->kinds))->apply($view, $item, self::CANONICAL);
        $record = (new CitationData($this->kinds))->build($item, self::CANONICAL);
        $rdf = (new ZoteroRdf($this->kinds, new CitationData($this->kinds)))->render($item, self::CANONICAL);

        $headMeta = $this->decoded($view->headMeta()->toString());
        self::assertStringContainsString('name="citation_language" content="kbp"', $headMeta);
        self::assertStringContainsString('name="DC.language" content="kbp"', $headMeta);
        self::assertNotNull($record);
        self::assertSame('kbp', $record->language);
        self::assertStringContainsString('<dc:language>kbp</dc:language>', (string) $rdf);
    }

    /**
     * Zotero's Embedded Metadata translator splits a citation_author on its
     * comma, and on its last space when there is none: a name the authority
     * record holds in its own fields is sent "Family, Given", so a multi-word
     * family name survives. Everything else goes out as the archive writes it.
     */
    public function testAuthorsWhoseRecordsHoldTheirNamesAreSentFamilyFirst(): void
    {
        $item = $this->resource(35, ['dcterms:title' => 'Anthropologie et développement'] + [
            'bibo:authorList' => [
                $this->authorityValue('Jean-Pierre Olivier de Sardan', 94, ['foaf:lastName' => 'Olivier de Sardan', 'foaf:firstName' => 'Jean-Pierre']),
                $this->value('Aminata Diallo Sow'),
                $this->value('Madore, Frédérick'),
                $this->value('Sanogo'),
                $this->authorityValue('Sanogo', 94, ['foaf:lastName' => 'Sanogo']),
            ],
            'bibo:editorList' => [
                $this->authorityValue('Mirjam de Bruijn', 94, ['foaf:familyName' => 'de Bruijn', 'foaf:givenName' => 'Mirjam']),
                $this->value('Muriel Gomez-Perez'),
            ],
        ]);
        $view = $this->renderer();

        (new CitationMeta($this->kinds))->apply($view, $item, self::CANONICAL);

        $headMeta = $view->headMeta()->toString();
        $expected = ['Olivier de Sardan, Jean-Pierre', 'Aminata Diallo Sow', 'Madore, Frédérick', 'Sanogo', 'Sanogo'];
        self::assertSame($expected, $this->metaContents($headMeta, 'citation_author'), 'a label alone is never inverted');
        self::assertSame($expected, $this->metaContents($headMeta, 'DC.creator'));
        self::assertSame(['de Bruijn, Mirjam', 'Muriel Gomez-Perez'], $this->metaContents($headMeta, 'citation_editor'));
    }

    public function testAnInstitutionalAuthorIsSentAsOneName(): void
    {
        $item = $this->resource(82, [
            'dcterms:title' => 'Rapport annuel',
            'dcterms:creator' => [$this->authorityValue("Association Islamique d'Al Mawadda Burkina Faso", 96, [])],
        ]);
        $view = $this->renderer();

        (new CitationMeta($this->kinds))->apply($view, $item, self::CANONICAL);

        $headMeta = $view->headMeta()->toString();
        self::assertSame(["Association Islamique d'Al Mawadda Burkina Faso"], $this->metaContents($headMeta, 'citation_author'));
        self::assertSame(["Association Islamique d'Al Mawadda Burkina Faso"], $this->metaContents($headMeta, 'DC.creator'));
    }

    /**
     * A lone citation_author whose two halves both hold a space is read by
     * Zotero as a comma-separated list of two people, so that one name is
     * sent as written. Dublin Core has no such reading.
     */
    public function testALoneAuthorThatZoteroWouldSplitInTwoIsSentAsWritten(): void
    {
        $item = $this->resource(35, ['dcterms:title' => 'Un article'] + [
            'bibo:authorList' => [
                $this->authorityValue('Jean Pierre Olivier de Sardan', 94, ['foaf:lastName' => 'Olivier de Sardan', 'foaf:firstName' => 'Jean Pierre']),
            ],
        ]);
        $view = $this->renderer();

        (new CitationMeta($this->kinds))->apply($view, $item, self::CANONICAL);

        $headMeta = $view->headMeta()->toString();
        self::assertSame(['Jean Pierre Olivier de Sardan'], $this->metaContents($headMeta, 'citation_author'));
        self::assertSame(['Olivier de Sardan, Jean Pierre'], $this->metaContents($headMeta, 'DC.creator'));
    }

    /** The tags read the record the "How to cite" panel shows: in the page's language. */
    public function testTheCitationTagsReadTheRecordInThePagesLanguage(): void
    {
        $item = $this->resource(35, [
            'dcterms:title' => 'Un article',
            'dcterms:abstract' => [$this->value('Un résumé.', lang: 'fr'), $this->value('An abstract.', lang: 'en')],
        ]);
        $english = $this->renderer();
        $french = $this->renderer();
        $french->getHelperPluginManager()->setService('lang', static fn (): string => 'fr');

        (new CitationMeta($this->kinds))->apply($english, $item, self::CANONICAL);
        (new CitationMeta($this->kinds))->apply($french, $item, self::CANONICAL);

        self::assertSame(['An abstract.'], $this->metaContents($english->headMeta()->toString(), 'citation_abstract'));
        self::assertSame(['An abstract.'], $this->metaContents($english->headMeta()->toString(), 'DC.description'));
        self::assertSame(['Un résumé.'], $this->metaContents($french->headMeta()->toString(), 'citation_abstract'));
        self::assertSame(
            (new CitationData($this->kinds))->build($item, self::CANONICAL, 'fr')?->abstract,
            $this->metaContents($french->headMeta()->toString(), 'citation_abstract')[0]
        );
    }

    /** A file's page is not a work: Scholar would index it as a second copy of the paper. */
    public function testAMediaPageCarriesDublinCoreOnly(): void
    {
        $media = $this->createStub(MediaRepresentation::class);
        $media->method('value')->willReturnCallback(
            fn (string $term, array $options = []) => $term === 'dcterms:title'
                ? (!empty($options['all']) ? [$this->value('Page 1')] : $this->value('Page 1'))
                : (!empty($options['all']) ? [] : null)
        );
        $view = $this->renderer();

        (new CitationMeta($this->kinds))->apply($view, $media, self::CANONICAL);

        $headMeta = $view->headMeta()->toString();
        self::assertSame(['Page 1'], $this->metaContents($headMeta, 'DC.title'));
        self::assertStringNotContainsString('citation_', $headMeta);
    }

    public function testARightsStatementIsTheLicence(): void
    {
        // IWAC's dcterms:rights values are RightsStatements.org statements:
        // the URI is the statement, the label only its name.
        $data = $this->structuredData()->forResource(
            $this->resource(36, ['dcterms:title' => 'Un article'], uris: [
                'dcterms:rights' => 'http://rightsstatements.org/vocab/InC-EDU/1.0/',
            ]),
            $this->site(),
            self::CANONICAL,
            null
        );

        self::assertSame('http://rightsstatements.org/vocab/InC-EDU/1.0/', $data['license']);
    }

    public function testALicenceIsNamedOnlyWhenItCannotBeLinked(): void
    {
        $byLabel = $this->structuredData()->forResource(
            $this->resource(35, ['dcterms:license' => 'CC BY-NC-SA 4.0', 'dcterms:rights' => 'Tous droits réservés']),
            $this->site(),
            self::CANONICAL,
            null
        );
        $freeText = $this->structuredData()->forResource(
            $this->resource(35, ['dcterms:rights' => 'Tous droits réservés']),
            $this->site(),
            self::CANONICAL,
            null
        );

        // dcterms:license outranks dcterms:rights, and a well-known label links.
        self::assertSame('https://creativecommons.org/licenses/by-nc-sa/4.0/', $byLabel['license']);
        self::assertSame('Tous droits réservés', $freeText['license']);
    }

    public function testAPrivateRightsValueIsNotPublished(): void
    {
        $data = $this->structuredData()->forResource(
            $this->resource(36, ['dcterms:rights' => [
                $this->value('In Copyright', 'http://rightsstatements.org/vocab/InC/1.0/', public: false),
            ]]),
            $this->site(),
            self::CANONICAL,
            null
        );

        self::assertArrayNotHasKey('license', $data);
    }

    /** No record is given a licence it does not state. */
    public function testARecordWithNoRightsClaimsNoLicence(): void
    {
        $data = $this->structuredData()->forResource(
            $this->resource(35, ['dcterms:title' => 'An article']),
            $this->site(),
            self::CANONICAL,
            null
        );

        self::assertArrayNotHasKey('license', $data);
    }

    /** @return array<string,array{0:int,1:array<string,mixed>,2:list<array{0:string,1:?string,2:bool}>,3:array<string,string>}> */
    public static function freelyServedWorks(): array
    {
        return [
            'public full text' => [36, ['bibo:content' => 'Le texte intégral.'], [], []],
            'public PDF' => [40, [], [['application/pdf', 'https://example.test/files/original/book.pdf', true]], []],
            'digitised recording' => [38, [], [['video/mp4', 'https://example.test/files/original/tape.mp4', true]], []],
            'hosted video' => [38, [], [], ['fabio:hasURL' => 'https://www.youtube.com/watch?v=UENBMWutb-w']],
            'photograph' => [58, [], [['image/jpeg', 'https://example.test/files/original/photo.jpg', true]], []],
        ];
    }

    /**
     * @param array<string,mixed> $values
     * @param list<array{0:string,1:?string,2:bool}> $media
     * @param array<string,string> $uris
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('freelyServedWorks')]
    public function testAWorkServedHereIsAccessibleForFree(int $classId, array $values, array $media, array $uris): void
    {
        $data = $this->structuredData()->forResource(
            $this->resource(
                $classId,
                $values + ['dcterms:title' => 'A work'],
                [],
                array_map(fn (array $m): MediaRepresentation => $this->media(...$m), $media),
                $uris
            ),
            $this->site(),
            self::CANONICAL,
            null
        );

        self::assertTrue($data['isAccessibleForFree']);
    }

    /** @return array<string,array{0:int,1:array<string,mixed>,2:list<array{0:string,1:?string,2:bool}>}> */
    public static function worksNotServedHere(): array
    {
        return [
            // Classes 40, 52, 82 and 305 keep a public cover beside private text.
            'a book with only its cover' => [40, ['bibo:content' => 'private'], [['image/jpeg', 'https://example.test/files/original/cover.jpg', true]]],
            'private full text' => [36, ['bibo:content' => 'private'], []],
            'private PDF' => [35, [], [['application/pdf', 'https://example.test/files/original/article.pdf', false]]],
            'a description and nothing more' => [35, [], []],
        ];
    }

    /**
     * Nothing is said rather than false: false is Google's paywall markup,
     * and IWAC withholds an in-copyright text without selling it.
     *
     * @param array<string,mixed> $values
     * @param list<array{0:string,1:?string,2:bool}> $media
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('worksNotServedHere')]
    public function testAWorkNotServedHereSaysNothingAboutAccess(int $classId, array $values, array $media): void
    {
        if (isset($values['bibo:content'])) {
            $values['bibo:content'] = [$this->value('Le texte intégral.', public: false)];
        }
        $data = $this->structuredData()->forResource(
            $this->resource(
                $classId,
                $values + ['dcterms:title' => 'A work'],
                [],
                array_map(fn (array $m): MediaRepresentation => $this->media(...$m), $media)
            ),
            $this->site(),
            self::CANONICAL,
            null
        );

        self::assertArrayNotHasKey('isAccessibleForFree', $data);
    }

    /** Authority records describe a person or a place, not a work anyone reads. */
    public function testAnAuthorityRecordMakesNoAccessClaim(): void
    {
        $data = $this->structuredData()->forResource(
            $this->resource(54, ['dcterms:title' => 'Congrès OJEMAO (1997)', 'bibo:content' => 'Notes.']),
            $this->site(),
            self::CANONICAL,
            null
        );

        self::assertArrayNotHasKey('isAccessibleForFree', $data);
        self::assertArrayNotHasKey('license', $data);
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

    /** @return SitePageRepresentation&\PHPUnit\Framework\MockObject\Stub */
    private function page(): SitePageRepresentation
    {
        $page = $this->createStub(SitePageRepresentation::class);
        $page->method('id')->willReturn(12);
        $page->method('title')->willReturn('About the collection');
        $page->method('siteUrl')->willReturn('https://example.test/s/afrique_ouest/page/about');
        return $page;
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

    private function structuredData(): StructuredData
    {
        return new StructuredData(
            [54 => 'DefinedTerm', 244 => 'DefinedTerm', 94 => 'Person', 96 => 'Organization', 9 => 'Place',
                77 => 'CreativeWork', 38 => 'VideoObject',
                178 => 'ScholarlyArticle', 35 => 'ScholarlyArticle', 99 => 'Event',
                36 => 'NewsArticle', 40 => 'Book', 58 => 'ImageObject'],
            'CreativeWork'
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
     * @return ItemRepresentation&MockObject
     */
    private function videoItem(?MediaRepresentation $primary, ?AssetRepresentation $asset): ItemRepresentation
    {
        $class = $this->getMockBuilder(ResourceClassRepresentation::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['id', 'label'])
            ->getMock();
        $class->method('id')->willReturn(38);
        $class->method('label')->willReturn('Audiovisual document');

        $values = ['dcterms:title' => [$this->value('A tape')], 'dcterms:date' => [$this->value('2022-07-01')]];
        $item = $this->getMockBuilder(ItemRepresentation::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['id', 'isPublic', 'value', 'media', 'resourceClass', 'displayTitle', 'siteUrl', 'primaryMedia', 'thumbnail'])
            ->getMock();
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

    /**
     * A resource mock carrying exactly $values, for the JSON-LD shape tests.
     *
     * @param array<string,string|array<int,ValueRepresentation>> $values term =>
     *   a single literal, or the term's values when a test needs several
     *   (languages, visibility)
     * @param array<string,array{0:string,1:int}> $links term => [title, item id]
     *   for values that point at another record rather than holding a literal
     * @param array<MediaRepresentation&MockObject> $media the item's media, in order
     * @param array<string,string> $uris term => URI, for the uri-typed values
     *   (fabio:hasURL, the Wikidata dcterms:identifier) whose payload is the
     *   link rather than the text
     * @return ItemRepresentation&MockObject
     */
    private function resource(
        int $classId,
        array $values,
        array $links = [],
        array $media = [],
        array $uris = []
    ): ItemRepresentation {
        $class = $this->getMockBuilder(ResourceClassRepresentation::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['id', 'label'])
            ->getMock();
        $class->method('id')->willReturn($classId);
        $class->method('label')->willReturn('Test class');

        $wrapped = [];
        foreach ($values as $term => $text) {
            $wrapped[$term] = is_array($text) ? $text : [$this->value($text)];
        }
        foreach ($links as $term => [$title, $linkedId]) {
            $wrapped[$term] = [$this->linkedValue($title, $linkedId)];
        }
        foreach ($uris as $term => $uri) {
            $wrapped[$term] = [$this->value($uri, $uri)];
        }

        $item = $this->getMockBuilder(ItemRepresentation::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['id', 'isPublic', 'value', 'media', 'resourceClass', 'displayTitle', 'siteUrl', 'primaryMedia', 'thumbnail'])
            ->getMock();
        $item->method('id')->willReturn(42);
        $item->method('value')->willReturnCallback(
            static function (string $term, array $options = []) use ($wrapped) {
                $matches = $wrapped[$term] ?? [];
                return !empty($options['all']) ? $matches : ($matches[0] ?? null);
            }
        );
        $item->method('media')->willReturn($media);
        $item->method('resourceClass')->willReturn($class);
        $item->method('displayTitle')->willReturn(is_string($values['dcterms:title'] ?? null) ? $values['dcterms:title'] : 'Untitled');
        $item->method('siteUrl')->willReturn(self::CANONICAL);
        $item->method('primaryMedia')->willReturn(null);
        $item->method('thumbnail')->willReturn(null);
        return $item;
    }

    private function renderer(string $currentUrl = self::CANONICAL): PhpRenderer
    {
        $view = new PhpRenderer();
        $helpers = new HelperPluginManager(new ServiceManager());
        $instances = [
            'doctype' => new Doctype(),
            'headMeta' => new HeadMeta(),
            'headLink' => new HeadLink(),
            'headScript' => new HeadScript(),
            'headTitle' => new HeadTitle(),
        ];
        foreach ($instances as $name => $helper) {
            $helper->setView($view);
            $helpers->setService($name, $helper);
        }
        // Laminas's real ServerUrl helper reads $_SERVER; the contract the
        // module depends on is just serverUrl(true) === "the URL being served",
        // and serverUrl('/path') === that path made absolute.
        $origin = (string) preg_replace('#^(https?://[^/]+).*$#', '$1', $currentUrl);
        $helpers->setService(
            'serverUrl',
            static fn (bool|string|null $arg = null): string => is_string($arg) ? $origin . $arg : $currentUrl
        );
        // Laminas's real Url helper needs a router; the one route the JSON-LD
        // breadcrumb asks for is the site home.
        $helpers->setService(
            'url',
            static fn (string $route, array $params = [], array $options = []): string
                => $origin . '/s/' . ($params['site-slug'] ?? 'afrique_ouest') . '/'
        );
        $view->setHelperPluginManager($helpers);
        return $view;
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

    public function testLocalisedRawValuesAndPrivateMetadata(): void
    {
        $item = $this->resource(36, [
            'dcterms:title' => 'Public title',
            'bibo:shortDescription' => [
                $this->value('Résumé français', lang: 'fr'),
                $this->value('Private English', lang: 'en', public: false),
                $this->value('English & summary', lang: 'en'),
            ],
        ]);
        self::assertSame('English & summary', \IwacSeo\Service\MetadataValue::select($item, ['bibo:shortDescription'], 'en-GB'));
        self::assertSame('Résumé français', \IwacSeo\Service\MetadataValue::select($item, ['bibo:shortDescription'], 'fr'));
    }

    public function testCombinedIssueAndRangeReachAllExports(): void
    {
        $item = $this->resource(60, [
            'dcterms:title' => 'Al Mawadda #48-49', 'dcterms:date' => '2009-05/2009-08',
            'dcterms:publisher' => 'Al Mawadda',
            'bibo:issue' => [$this->value('48'), $this->value('49')],
        ]);
        $record = (new \IwacSeo\Service\CitationData($this->kinds))->build($item, self::CANONICAL);
        self::assertNotNull($record);
        self::assertSame('periodical-issue', $record->kind->value);
        self::assertSame('48–49', $record->issue);
        $export = new \IwacSeo\Service\CitationExport();
        $csl = json_decode($export->serialize($record, 'csljson'), true, 512, JSON_THROW_ON_ERROR)[0];
        self::assertSame('periodical', $csl['type']);
        self::assertSame([[2009, 5], [2009, 8]], $csl['issued']['date-parts']);
        self::assertStringContainsString('2009-05/2009-08', $export->serialize($record, 'ris'));
        self::assertMatchesRegularExpression('/date\\s+= \\{2009-05\\/2009-08\\}/', $export->serialize($record, 'bibtex'));
    }

    public function testAudioIsNotMisrepresentedAsVideo(): void
    {
        $item = $this->resource(38, ['dcterms:title' => 'Radio interview'], media: [
            $this->media('audio/mpeg', 'https://example.test/radio.mp3'),
        ]);
        $record = (new \IwacSeo\Service\CitationData($this->kinds))->build($item, self::CANONICAL);
        self::assertSame('audio', $record->kind->value);
        $data = $this->structuredData()->forResource($item, $this->site(), self::CANONICAL, null);
        self::assertSame('AudioObject', $data['@type']);
        self::assertSame('https://example.test/radio.mp3', $data['contentUrl']);
        self::assertArrayNotHasKey('uploadDate', $data);
    }

    public function testOnlyExplicitUploadTimestampIsEmitted(): void
    {
        $item = $this->resource(38, ['dcterms:title' => 'A video', 'dcterms:date' => '1990',
            'dcterms:issued' => '2025-05-13T10:30:00Z']);
        $data = $this->structuredData()->forResource($item, $this->site(), self::CANONICAL, null);
        self::assertSame('2025-05-13T10:30:00+00:00', $data['uploadDate']);
        self::assertSame('1990', $data['datePublished']);
    }

    public function testAllMappedWorkClassesPreserveTheirCatalogueTitle(): void
    {
        foreach ([36, 60, 38, 49, 58, 35, 178, 43, 40, 52, 88, 82, 77, 305] as $classId) {
            $item = $this->resource($classId, ['dcterms:title' => 'Islam & société?', 'dcterms:date' => '2024',
                'dcterms:creator' => 'Aminata Diallo', 'dcterms:publisher' => 'Éditions du Sahel',
                'dcterms:alternative' => 'Ouvrage collectif']);
            $record = (new \IwacSeo\Service\CitationData($this->kinds))->build($item, self::CANONICAL);
            self::assertNotNull($record, 'Class ' . $classId);
            foreach (['chicago', 'apa', 'mla'] as $style) {
                foreach (['en', 'fr'] as $locale) {
                    $html = (new \IwacSeo\Service\CitationFormatter())->format($record, $style, $locale);
                    self::assertStringContainsString('Islam &amp; société?', $html);
                    self::assertStringNotContainsString('?.', $html);
                    self::assertStringNotContainsString('PhD', $html);
                }
            }
        }
    }

    /**
     * The contents of every <meta name="$name">, in document order.
     *
     * @return string[]
     */
    private function metaContents(string $html, string $name): array
    {
        preg_match_all('#<meta name="' . preg_quote($name, '#') . '" content="([^"]*)"#', $this->decoded($html), $matches);
        return $matches[1];
    }

    /**
     * A value linking an authority record of class $classId that holds
     * $fields (foaf:lastName, foaf:firstName …) as its own values.
     *
     * @param array<string,string> $fields
     */
    private function authorityValue(string $title, int $classId, array $fields): ValueRepresentation
    {
        $class = $this->createStub(ResourceClassRepresentation::class);
        $class->method('id')->willReturn($classId);
        $wrapped = array_map(fn (string $text): array => [$this->value($text)], $fields);
        $record = $this->createStub(ItemRepresentation::class);
        $record->method('isPublic')->willReturn(true);
        $record->method('displayTitle')->willReturn($title);
        $record->method('resourceClass')->willReturn($class);
        $record->method('value')->willReturnCallback(
            static fn (string $term, array $options = []) => !empty($options['all']) ? ($wrapped[$term] ?? []) : ($wrapped[$term][0] ?? null)
        );

        $value = $this->createStub(ValueRepresentation::class);
        $value->method('isPublic')->willReturn(true);
        $value->method('__toString')->willReturn($title);
        $value->method('valueResource')->willReturn($record);
        return $value;
    }

    private function decoded(string $html): string
    {
        return html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** @return ItemRepresentation&MockObject */
    private function item(): ItemRepresentation
    {
        $values = [
            'dcterms:title' => [$this->value('A & B in West Africa')],
            'dcterms:creator' => [$this->value('Frédérick Madore')],
            'dcterms:date' => [$this->value('2025-05-13')],
            'dcterms:publisher' => [$this->value('Fraternité Matin')],
            'dcterms:language' => [$this->value('Français')],
            'dcterms:subject' => [$this->value('Islam')],
            'dcterms:spatial' => [$this->value("Côte d'Ivoire")],
            'dcterms:abstract' => [$this->value('A formal abstract.')],
            'bibo:shortDescription' => [$this->value('A concise newspaper summary.')],
            'bibo:issue' => [$this->value('1234')],
            'bibo:pageStart' => [$this->value('3')],
            'bibo:pageEnd' => [$this->value('4')],
            'dcterms:identifier' => [$this->value('iwac-article-0000042')],
        ];

        $class = $this->getMockBuilder(ResourceClassRepresentation::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['id', 'label'])
            ->getMock();
        $class->method('id')->willReturn(36);
        $class->method('label')->willReturn('Newspaper article');

        $item = $this->getMockBuilder(ItemRepresentation::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['id', 'isPublic', 'value', 'media', 'resourceClass', 'displayTitle', 'siteUrl', 'primaryMedia', 'thumbnail'])
            ->getMock();
        $item->method('id')->willReturn(42);
        $item->method('value')->willReturnCallback(
            static function (string $term, array $options = []) use ($values) {
                $matches = $values[$term] ?? [];
                return !empty($options['all']) ? $matches : ($matches[0] ?? null);
            }
        );
        $item->method('media')->willReturn([]);
        $item->method('resourceClass')->willReturn($class);
        $item->method('displayTitle')->willReturn('A & B in West Africa');
        $item->method('siteUrl')->willReturnCallback(
            static function (string $slug, bool $canonical = false): string {
                return 'https://example.test/s/' . $slug . '/item/42';
            }
        );
        $item->method('primaryMedia')->willReturn(null);
        $item->method('thumbnail')->willReturn(null);
        return $item;
    }

    /**
     * A value pointing at another record, so firstLink() resolves a URL.
     *
     * @return ValueRepresentation&MockObject
     */
    /** A value linking record $linkedId, of resource class $classId. */
    private function classedLink(string $title, int $linkedId, int $classId): ValueRepresentation
    {
        $class = $this->createStub(ResourceClassRepresentation::class);
        $class->method('id')->willReturn($classId);
        $linked = $this->createStub(ItemRepresentation::class);
        $linked->method('isPublic')->willReturn(true);
        $linked->method('displayTitle')->willReturn($title);
        $linked->method('resourceClass')->willReturn($class);
        $linked->method('value')->willReturnCallback(static fn ($term, $options = []) => !empty($options['all']) ? [] : null);
        $linked->method('siteUrl')->willReturnCallback(
            static fn (string $slug, bool $canonical = false): string
                => 'https://example.test/s/' . $slug . '/item/' . $linkedId
        );

        $value = $this->createStub(ValueRepresentation::class);
        $value->method('isPublic')->willReturn(true);
        $value->method('__toString')->willReturn($title);
        $value->method('valueResource')->willReturn($linked);
        return $value;
    }

    private function linkedValue(string $title, int $linkedId): ValueRepresentation
    {
        $linked = $this->getMockBuilder(ItemRepresentation::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['displayTitle', 'siteUrl', 'isPublic', 'resourceClass', 'value'])
            ->getMock();
        $linked->method('isPublic')->willReturn(true);
        $linked->method('value')->willReturnCallback(static fn ($term, $options = []) => !empty($options['all']) ? [] : null);
        $linked->method('displayTitle')->willReturn($title);
        $linked->method('siteUrl')->willReturnCallback(
            static fn (string $slug, bool $canonical = false): string
                => 'https://example.test/s/' . $slug . '/item/' . $linkedId
        );

        $value = $this->getMockBuilder(ValueRepresentation::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['__toString', 'value', 'isPublic', 'lang', 'valueResource', 'uri'])
            ->getMock();
        $value->method('isPublic')->willReturn(true);
        $value->method('__toString')->willReturn($title);
        $value->method('valueResource')->willReturn($linked);
        $value->method('uri')->willReturn(null);
        return $value;
    }

    /**
     * A dcterms:language value linking a language record shaped like IWAC's:
     * titled in French, with what passes for its code in dcterms:alternative.
     *
     * @return ValueRepresentation&\PHPUnit\Framework\MockObject\Stub
     */
    private function languageValue(string $title, ?string $alternative, bool $public = true): ValueRepresentation
    {
        $alternatives = $alternative !== null ? [$this->value($alternative)] : [];
        $record = $this->createStub(ItemRepresentation::class);
        $record->method('isPublic')->willReturn(true);
        $record->method('displayTitle')->willReturn($title);
        $record->method('value')->willReturnCallback(
            static function (string $term, array $options = []) use ($alternatives) {
                $matches = $term === 'dcterms:alternative' ? $alternatives : [];
                return !empty($options['all']) ? $matches : ($matches[0] ?? null);
            }
        );

        $value = $this->createStub(ValueRepresentation::class);
        $value->method('isPublic')->willReturn($public);
        $value->method('__toString')->willReturn($title);
        $value->method('valueResource')->willReturn($record);
        return $value;
    }

    /** @return ValueRepresentation&MockObject */
    /**
     * A media mock for the contentUrl tests: the 44 DVD-digitised videos hold
     * the file itself, so what matters is its type, its visibility and its URL.
     *
     * @return MediaRepresentation&MockObject
     */
    private function media(string $mediaType, ?string $originalUrl, bool $public = true): MediaRepresentation
    {
        $media = $this->getMockBuilder(MediaRepresentation::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['isPublic', 'mediaType', 'originalUrl'])
            ->getMock();
        $media->method('isPublic')->willReturn($public);
        $media->method('mediaType')->willReturn($mediaType);
        $media->method('originalUrl')->willReturn($originalUrl);
        return $media;
    }

    private function value(string $text, ?string $uri = null, ?string $lang = null, bool $public = true): ValueRepresentation
    {
        $value = $this->getMockBuilder(ValueRepresentation::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['__toString', 'value', 'isPublic', 'lang', 'valueResource', 'uri'])
            ->getMock();
        $value->method('value')->willReturn($uri === null ? $text : null);
        $value->method('isPublic')->willReturn($public);
        $value->method('lang')->willReturn($lang);
        $value->method('__toString')->willReturn($text);
        $value->method('valueResource')->willReturn(null);
        $value->method('uri')->willReturn($uri);
        return $value;
    }

    /** @return SiteRepresentation&MockObject */
    private function site(): SiteRepresentation
    {
        $site = $this->getMockBuilder(SiteRepresentation::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['slug', 'title'])
            ->getMock();
        $site->method('slug')->willReturn('afrique_ouest');
        $site->method('title')->willReturn("Collection Islam Afrique de l'Ouest");
        return $site;
    }

    /** @param array<string,mixed> $values */
    private function settings(array $values): Settings
    {
        $settings = $this->getMockBuilder(Settings::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get'])
            ->getMock();
        $settings->method('get')->willReturnCallback(
            static fn (string $id, $default = null) => $values[$id] ?? $default
        );
        return $settings;
    }
}
