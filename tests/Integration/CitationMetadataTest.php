<?php
declare(strict_types=1);

namespace IwacSeo\Test\Integration;

use IwacSeo\Service\CitationData;
use IwacSeo\Service\CitationMeta;
use IwacSeo\Service\ZoteroRdf;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Representation\MediaRepresentation;
use Omeka\Api\Representation\ResourceClassRepresentation;
use Omeka\Api\Representation\ValueRepresentation;
use PHPUnit\Framework\TestCase;

/**
 * The record as a citation: Highwire and Dublin Core tags, Zotero RDF, exports.
 */
final class CitationMetadataTest extends TestCase
{
    use MetadataFixtures;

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
}
