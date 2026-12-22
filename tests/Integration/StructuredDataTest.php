<?php
declare(strict_types=1);

namespace IwacSeo\Test\Integration;

use IwacSeo\Service\CitationData;
use IwacSeo\Service\HeadMetadata;
use IwacSeo\Service\StructuredData;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Representation\MediaRepresentation;
use Omeka\Api\Representation\ResourceClassRepresentation;
use Omeka\Api\Representation\ValueRepresentation;
use PHPUnit\Framework\TestCase;

/**
 * The schema.org shape of a record, against Omeka's real representation classes.
 */
final class StructuredDataTest extends TestCase
{
    use MetadataFixtures;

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

    public function testAnItemsBreadcrumbPassesThroughItsFirstPublicSet(): void
    {
        $item = $this->createStub(ItemRepresentation::class);
        $item->method('displayTitle')->willReturn('An article');
        $item->method('itemSets')->willReturn([$this->itemSet(public: false), $this->itemSet()]);

        $data = $this->structuredData()->breadcrumb($this->renderer(), $item, $this->site(), self::CANONICAL);

        self::assertSame(
            ["Collection Islam Afrique de l'Ouest", 'Sidwaya', 'An article'],
            array_column($data['itemListElement'] ?? [], 'name')
        );
        self::assertSame('https://example.test/s/afrique_ouest/item-set/9', $data['itemListElement'][1]['item']);
    }

    public function testCoordinatesOutsideTheGlobeAreNotPublished(): void
    {
        $geo = fn (string $raw): mixed => $this->structuredData()
            ->forResource($this->resource(9, ['curation:coordinates' => $raw]), $this->site(), self::CANONICAL, null)['geo'] ?? null;

        self::assertSame(12.37, $geo('12.37, -1.52')['latitude'] ?? null);
        self::assertNull($geo('120.5, 12.3'));
        self::assertNull($geo('12.3, 181'));
    }

    public function testTwoPeopleOfOneNameStayTwo(): void
    {
        $item = $this->resource(36, ['dcterms:creator' => [
            $this->value('Amadou Diallo'),
            $this->classedLink('Amadou Diallo', 7, 94),
            $this->value('Aminata Traoré'),
            $this->classedLink('Amadou Diallo', 8, 94),
        ]]);

        $authors = $this->structuredData()->forResource($item, $this->site(), self::CANONICAL, null)['author'] ?? [];

        // The literal only repeats the name of the records linked beside it.
        self::assertSame(['Amadou Diallo', 'Aminata Traoré', 'Amadou Diallo'], array_column($authors, 'name'));
        self::assertSame(
            ['https://example.test/s/afrique_ouest/item/7', 'https://example.test/s/afrique_ouest/item/8'],
            array_column($authors, 'url')
        );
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
        $value = $this->createStub(ValueRepresentation::class);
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

    /**
     * A value pointing at another record, so firstLink() resolves a URL.
     *
     * @return ValueRepresentation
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

    /** @return ValueRepresentation */
    /**
     * A media mock for the contentUrl tests: the 44 DVD-digitised videos hold
     * the file itself, so what matters is its type, its visibility and its URL.
     *
     * @return MediaRepresentation
     */
    private function media(string $mediaType, ?string $originalUrl, bool $public = true): MediaRepresentation
    {
        $media = $this->createStub(MediaRepresentation::class);
        $media->method('isPublic')->willReturn($public);
        $media->method('mediaType')->willReturn($mediaType);
        $media->method('originalUrl')->willReturn($originalUrl);
        return $media;
    }
}
