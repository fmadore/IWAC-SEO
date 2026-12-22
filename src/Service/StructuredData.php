<?php
declare(strict_types=1);

namespace IwacSeo\Service;

use IwacSeo\Service\Concern\ResourceValueReader;
use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Representation\AbstractResourceEntityRepresentation;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Representation\ItemSetRepresentation;
use Omeka\Api\Representation\MediaRepresentation;
use Omeka\Api\Representation\SiteRepresentation;
use Omeka\Api\Representation\ValueRepresentation;

/**
 * Builds schema.org JSON-LD documents for resource and site pages.
 *
 * The **resource class** id selects the @type (see the 'iwac_seo.structured_data'
 * config map). IWAC dispatches on class, not template: template 8 historically
 * held both newspaper articles (class 36) and Islamic-publication issues
 * (class 60), and the bibliographic references share templates across classes.
 *
 * Authority records (Person / Place / Organization / Event / subject) get an
 * entity shape; everything else gets a "creative work" shape with authors,
 * dates, subjects, language, coverage and containment. Container/publisher
 * sources are class-dependent in IWAC (the journal/newspaper sits in
 * dcterms:publisher; a book chapter's book title sits in dcterms:alternative),
 * so the work decorator branches on the resolved @type. Linked-authority labels
 * come for free via displayTitle().
 */
class StructuredData
{
    use ResourceValueReader;

    /** @type values that are descriptive authority records, not creative works. */
    private const ENTITY_TYPES = ['Person', 'Place', 'Organization', 'Event', 'DefinedTerm'];

    /**
     * @param array<int,string> $classTypes resource class id => schema @type
     */
    public function __construct(
        private readonly array $classTypes,
        private readonly string $defaultType = 'CreativeWork',
    ) {
    }

    /**
     * @param ?string $image     the JSON-LD image, or null. HeadMetadata passes the
     *   resource's own thumbnail here too: the site's default share graphic
     *   stands in for og:image, never for a record's schema.org image
     * @param ?string $thumbnail the resource's *own* media thumbnail, or null. Kept
     *   a separate parameter because schema.org's thumbnailUrl must depict the
     *   resource whatever a caller passes as $image.
     * @param string  $locale    the page language ('fr' or 'en'), for the one
     *   sentence the module composes itself: {@see VideoDescription}
     * @return array<mixed>|null
     */
    public function forResource(
        AbstractResourceEntityRepresentation $resource,
        SiteRepresentation $site,
        ?string $canonical,
        ?string $image,
        ?string $thumbnail = null,
        string $locale = 'en'
    ): ?array {
        $type = $this->typeFor($resource);

        $data = [
            '@context' => 'https://schema.org',
            '@type'    => $type,
            'name'     => (string) $resource->displayTitle(),
        ];
        if ($canonical) {
            $data['url'] = $canonical;
            $data['@id'] = $canonical . '#resource';
            $data['mainEntityOfPage'] = ['@type' => 'WebPage', '@id' => $canonical, 'url' => $canonical];
        }
        if ($image) {
            $data['image'] = $image;
        }
        $description = MetadataValue::select($resource, [
            'dcterms:abstract', 'bibo:shortDescription', 'dcterms:description', 'bibo:abstract',
        ], $locale);
        if ($description !== null) {
            $data['description'] = $description;
        }

        $sameAs = $this->sameAsFor($resource);
        if ($sameAs) {
            $data['sameAs'] = $sameAs;
        }

        if (in_array($type, self::ENTITY_TYPES, true)) {
            $this->decorateEntity($data, $type, $resource, $site);
        } else {
            $this->decorateWork($data, $type, $resource, $site, $thumbnail, $locale);
        }

        return $data;
    }

    /**
     * The schema.org @type the resource is published as: its class's, with a
     * sound recording in the audiovisual class as an AudioObject. An item set
     * and a media are what they are, whatever class they carry.
     */
    public function typeFor(AbstractResourceEntityRepresentation $resource): string
    {
        if ($resource instanceof ItemSetRepresentation) {
            return 'Collection';
        }
        if ($resource instanceof MediaRepresentation) {
            return 'MediaObject';
        }
        $classId = ResourceUrl::classId($resource);
        $type = ($classId !== null ? $this->classTypes[$classId] ?? null : null) ?? $this->defaultType;
        return $type === 'VideoObject' && MetadataValue::isAudio($resource) ? 'AudioObject' : $type;
    }

    /** @return array<mixed>|null */
    public function breadcrumb(
        PhpRenderer $view,
        AbstractResourceEntityRepresentation $resource,
        SiteRepresentation $site,
        ?string $canonical
    ): ?array {
        if (!$canonical) {
            return null;
        }
        $trail = [['name' => $site->title(), 'item' => $this->homeUrl($view, $site)]];
        // An item's trail passes through its item set, whose page lists it.
        $parent = $this->parentSet($resource, $site);
        if ($parent !== null) {
            $trail[] = $parent;
        }
        $trail[] = ['name' => (string) $resource->displayTitle(), 'item' => $canonical];

        return [
            '@context'        => 'https://schema.org',
            '@type'           => 'BreadcrumbList',
            'itemListElement' => array_map(
                static fn (int $index, array $step): array => [
                    '@type'    => 'ListItem',
                    'position' => $index + 1,
                    'name'     => $step['name'],
                    'item'     => $step['item'],
                ],
                array_keys($trail),
                $trail
            ),
        ];
    }

    /**
     * The item's first public item set.
     *
     * @return array{name:string,item:string}|null
     */
    private function parentSet(AbstractResourceEntityRepresentation $resource, SiteRepresentation $site): ?array
    {
        if (!$resource instanceof ItemRepresentation) {
            return null;
        }
        foreach ($resource->itemSets() as $itemSet) {
            $url = $itemSet->isPublic() ? ResourceUrl::forSite($itemSet, $site->slug()) : null;
            if ($url !== null) {
                return ['name' => (string) $itemSet->displayTitle(), 'item' => $url];
            }
        }
        return null;
    }

    /** @return array<mixed> */
    public function webSite(PhpRenderer $view, SiteRepresentation $site): array
    {
        $home = $this->homeUrl($view, $site);
        return [
            '@context'        => 'https://schema.org',
            '@type'           => 'WebSite',
            'name'            => $site->title(),
            'url'             => $home,
        ];
    }

    // ─── @type-specific decoration ──────────────────────────────────────────

    /** @param array<mixed> $data */
    private function decorateEntity(
        array &$data,
        string $type,
        AbstractResourceEntityRepresentation $resource,
        SiteRepresentation $site
    ): void {
        if ($type === 'Person') {
            $given = $this->firstString($resource, ['foaf:firstName']);
            if ($given !== null) {
                $data['givenName'] = $given;
            }
            $family = $this->firstString($resource, ['foaf:lastName']);
            if ($family !== null) {
                $data['familyName'] = $family;
            }
            // dcterms:isPartOf is also where IWAC files a record under its
            // category (class 244: "Imam", "Journaliste") or a place; only a
            // linked Organisation is an affiliation.
            $affiliations = $this->links($resource, ['dcterms:isPartOf'], $site, 'Organization', 'Organization');
            if ($affiliations) {
                $data['affiliation'] = $affiliations;
            }
        } elseif ($type === 'Place') {
            // IWAC stores a place's coordinates as a single "lat, lng" literal
            // in curation:coordinates (not separate schema:latitude/longitude).
            $coords = $this->coordinates($resource);
            if ($coords !== null) {
                $data['geo'] = [
                    '@type'     => 'GeoCoordinates',
                    'latitude'  => $coords[0],
                    'longitude' => $coords[1],
                ];
            }
            // The first containing *place*: a country or mosque is also filed
            // under its category ("Pays", "Mosquée"), often listed first.
            $within = $this->firstLink($resource, 'dcterms:isPartOf', $site, 'Place');
            if ($within) {
                $data['containedInPlace'] = array_filter([
                    '@type' => 'Place',
                    'name'  => $within['name'],
                    'url'   => $within['url'],
                ]);
            }
        } elseif ($type === 'Organization') {
            // Skips the category ("Organisation islamique", "Parti politique").
            $parents = $this->links($resource, ['dcterms:isPartOf'], $site, 'Organization', 'Organization');
            if ($parents) {
                $data['parentOrganization'] = $parents;
            }
        } elseif ($type === 'Event') {
            // Unreachable on IWAC, whose events are DefinedTerm — kept because
            // class_types is overridable in local.config.php, and an
            // installation whose events *are* bookable wants this shape.
            $raw = $this->firstString($resource, ['dcterms:date']);
            if ($raw !== null) {
                [$start, $end] = Text::dateRange($raw);
                if ($start !== null) {
                    $data['startDate'] = $start;
                }
                if ($end !== null) {
                    $data['endDate'] = $end;
                }
            }
            $places = $this->labels($resource, 'dcterms:spatial');
            if ($places) {
                $data['location'] = array_map(
                    static fn (string $name) => ['@type' => 'Place', 'name' => $name],
                    $places
                );
            }
        }
        // DefinedTerm (subjects / authority files): name + description + sameAs
        // from the shared base are sufficient.
    }

    /** @param array<mixed> $data */
    private function decorateWork(
        array &$data,
        string $type,
        AbstractResourceEntityRepresentation $resource,
        SiteRepresentation $site,
        ?string $thumbnail = null,
        string $locale = 'en'
    ): void {
        $authors = $this->links($resource, ['bibo:authorList', 'dcterms:creator'], $site, 'Person');
        if ($authors) {
            $data['author'] = $authors;
        }
        $editors = $this->links($resource, ['bibo:editorList'], $site, 'Person');
        if ($editors) {
            $data['editor'] = $editors;
        }
        $contributors = $this->links($resource, ['dcterms:contributor'], $site, 'Person');
        if ($contributors) {
            $data['contributor'] = $contributors;
        }

        $date = $this->firstString($resource, ['dcterms:date', 'dcterms:issued']);
        $issued = \IwacSeo\Service\Citation\IssuedDate::parse($date ?? '');
        if ($issued->hasYear() && $issued->end === null) {
            $data['datePublished'] = $issued->iso();
        }

        // inLanguage takes BCP 47 tags, one per language the record is in; the
        // name stays for the composed video description below.
        $language = $this->firstLabel($resource, 'dcterms:language');
        $languages = LanguageCode::of($resource);
        if ($languages) {
            $data['inLanguage'] = count($languages) === 1 ? $languages[0] : $languages;
        }
        if (in_array($type, ['NewsArticle', 'ScholarlyArticle', 'BlogPosting'], true)) {
            $data['headline'] = (string) $resource->displayTitle();
        }
        $doi = $this->doi($resource);
        if ($doi !== null) {
            $data['identifier'] = ['@type' => 'PropertyValue', 'propertyID' => 'DOI', 'value' => $doi];
        }
        foreach (['pageStart' => 'bibo:pageStart', 'pageEnd' => 'bibo:pageEnd', 'isbn' => 'bibo:isbn'] as $key => $term) {
            $value = $this->firstString($resource, [$term]);
            if ($value !== null && ($key !== 'isbn' || $type === 'Book')) {
                $data[$key] = $value;
            }
        }

        $subjects = $this->labels($resource, 'dcterms:subject');
        if ($subjects) {
            $data['keywords'] = implode(', ', $subjects);
        }

        $places = $this->labels($resource, 'dcterms:spatial');
        if ($places) {
            $data['spatialCoverage'] = array_map(
                static fn (string $name) => ['@type' => 'Place', 'name' => $name],
                $places
            );
        }

        // Audiovisual: an ISO-8601 duration and an upload date round out the
        // VideoObject (which schema.org expects for video rich results).
        if ($type === 'VideoObject') {
            $duration = $this->extentDuration($resource);
            if ($duration !== null) {
                $data['duration'] = $duration;
            }
            $published = $this->firstString($resource, ['dcterms:issued']);
            if ($published !== null) {
                // uploadDate is validated as a date-time with an offset, which
                // a NumericDataTypes timestamp is not; datePublished above
                // keeps the archive's own precision. Text::uploadDate().
                $upload = Text::uploadDate($published);
                if ($upload !== null) {
                    $data['uploadDate'] = $upload;
                }
            }
            // thumbnailUrl is required of a VideoObject and is not satisfied by
            // image: only the item's own media depicts the video, whereas image
            // falls back to the site's default share graphic.
            if ($thumbnail !== null) {
                $data['thumbnailUrl'] = $thumbnail;
            }
            $data += $this->videoUrls($resource);
        }
        if ($type === 'AudioObject' && $resource instanceof ItemRepresentation) {
            foreach ($resource->media() as $media) {
                if ($media->isPublic() && str_starts_with((string) $media->mediaType(), 'audio/')) {
                    $url = MetadataValue::url(UrlPolicy::publicFileUrl((string) $media->originalUrl()));
                    if ($url !== null) {
                        $data['contentUrl'] = $url;
                        break;
                    }
                }
            }
            $duration = $this->extentDuration($resource);
            if ($duration !== null) {
                $data['duration'] = $duration;
            }
        }

        // fabio:BookReview records name the book they review in bibo:reviewOf.
        // They are typed ScholarlyArticle, not Review: Google's review snippet
        // requires reviewRating.ratingValue, and an academic book review awards
        // no score — a Review without one is reported invalid in perpetuity, so
        // claiming the type buys an error and no feature. As a scholarly
        // article *about* a book the relationship survives in a form that
        // validates. Keyed on the property rather than the type because the
        // class shares its @type with ordinary journal articles.
        $reviewed = $this->firstString($resource, ['bibo:reviewOf']);
        if ($reviewed !== null) {
            $data['about'] = ['@type' => 'Book', 'name' => $reviewed];
        }

        $this->decorateContainer($data, $type, $resource, $site);

        $publisher = $this->publisherFor($type, $resource);
        if ($publisher !== null) {
            $data['publisher'] = ['@type' => 'Organization', 'name' => $publisher];
        }

        // license is valid on any creative work; emit it whenever the record
        // states one — on IWAC, its RightsStatements.org statement. No default
        // is asserted for a record that states none.
        $license = $this->licenseValue($resource, $site);
        if ($license !== null) {
            $data['license'] = $license;
        }
        if ($this->servesTheWork($type, $resource, $data)) {
            $data['isAccessibleForFree'] = true;
        }

        // description is required of a VideoObject, and 310 of IWAC's videos
        // hold no descriptive text at all. Rather than leave the node invalid
        // or invent prose, read the record's own facts out as a sentence in
        // the page's language — VideoDescription explains the trade-off. A
        // record with any real description keeps it (set in forResource()).
        if ($type === 'VideoObject' && !isset($data['description'])) {
            $composed = VideoDescription::compose([
                'authors'    => array_column($authors, 'name'),
                'publisher'  => $publisher,
                'date'       => $date,
                'duration'   => $this->firstString($resource, ['dcterms:extent']),
                'language'   => $language,
                'places'     => $places,
                'subjects'   => $subjects,
                'collection' => $site->title(),
            ], $locale);
            if ($composed !== null) {
                $data['description'] = $composed;
            }
        }
    }

    /**
     * The container the work belongs to (schema:isPartOf). IWAC keeps it in
     * different properties per type:
     *   - journal article / book review → dcterms:publisher (the periodical)
     *   - newspaper article / publication issue → dcterms:publisher (the title,
     *     a linked item set with its own page)
     *   - book chapter → dcterms:alternative (the book title)
     *   - communication / talk → dcterms:isPartOf (the event)
     *
     * @param array<mixed> $data
     */
    private function decorateContainer(
        array &$data,
        string $type,
        AbstractResourceEntityRepresentation $resource,
        SiteRepresentation $site
    ): void {
        if (in_array($type, ['ScholarlyArticle', 'Review', 'NewsArticle', 'PublicationIssue'], true)) {
            $periodical = $this->firstLink($resource, 'dcterms:publisher', $site);
            if ($periodical) {
                $data['isPartOf'] = array_filter([
                    '@type' => 'Periodical',
                    'name'  => $periodical['name'],
                    'url'   => $periodical['url'],
                ]);
            }
            if ($type === 'PublicationIssue') {
                $issue = implode('–', $this->labels($resource, 'bibo:issue')) ?: null;
                if ($issue !== null) {
                    $data['issueNumber'] = $issue;
                }
            }
            return;
        }
        if ($type === 'Chapter') {
            $book = $this->firstString($resource, ['dcterms:alternative']);
            if ($book !== null) {
                $data['isPartOf'] = ['@type' => 'Book', 'name' => $book];
            }
            return;
        }
        if ($type === 'CreativeWork') {
            // Personal communication / conference talk → the event it was given
            // at, emitted as a bare URL. isPartOf ranges over CreativeWork or
            // URL, so the Event node this used to build was out of range twice
            // over: wrong for the property, and an Event that IWAC's events can
            // never satisfy (see the class map's note on class 54). Six of the
            // nineteen name a linked event record and keep their cross-link;
            // the ten that hold only a literal title have no in-range form, and
            // a name Google cannot dereference is not worth a range violation.
            $event = $this->firstLink($resource, 'dcterms:isPartOf', $site);
            if ($event && $event['url'] !== null) {
                $data['isPartOf'] = $event['url'];
            }
        }
    }


    /**
     * dcterms:publisher used as the actual publisher/institution (not as the
     * periodical container, which decorateContainer() already handled).
     */
    private function publisherFor(string $type, AbstractResourceEntityRepresentation $resource): ?string
    {
        $publisherTypes = ['Book', 'Chapter', 'Thesis', 'Report', 'BlogPosting', 'VideoObject', 'AudioObject', 'DigitalDocument'];
        if (!in_array($type, $publisherTypes, true)) {
            return null;
        }
        return $this->firstLabel($resource, 'dcterms:publisher');
    }

    /**
     * The record's licence ({@see Licence}): its URL when it resolves to one —
     * the rights statement's own URI, a licence registry URL on a linked
     * licence item, or the canonical URL of a well-known Creative Commons
     * label — else, for a linked licence item, a CreativeWork named by its
     * label at its page, else the literal text.
     *
     * @return string|array<string,string>|null
     */
    private function licenseValue(AbstractResourceEntityRepresentation $resource, SiteRepresentation $site): string|array|null
    {
        $licence = Licence::of($resource);
        if ($licence === null) {
            return null;
        }
        if ($licence->url !== null) {
            return $licence->url;
        }
        if ($licence->item !== null) {
            return array_filter([
                '@type' => 'CreativeWork',
                'name'  => $licence->name,
                'url'   => ResourceUrl::forSite($licence->item, $site->slug()),
            ], static fn (?string $value): bool => $value !== null);
        }
        return $licence->name;
    }

    /**
     * Whether the work itself — not only its description — can be read,
     * viewed or heard here without charge, which is what isAccessibleForFree
     * claims. It does when:
     *
     *   - its full text is public: bibo:content, the OCR or the transcription
     *     (every newspaper article and issue sampled on 2026-10-29);
     *   - it has a public file in its own form: a PDF, an audio or video file,
     *     or — for a photograph only — the image. A book's or a report's
     *     public JPEG is its cover, and the text behind it is private;
     *   - or the record names a player for it (a video's embedUrl).
     *
     * Otherwise nothing is said, never false: Google reads
     * isAccessibleForFree=false as paywall markup, which wants the paywalled
     * part marked with hasPart and cssSelector. IWAC withholds the text of an
     * in-copyright reference rather than selling it, and its record — the
     * description, the summary, the citation — stays free, so false would
     * describe it wrongly and draw a structured-data error besides.
     *
     * @param array<mixed> $data the node so far, for the playback URLs
     */
    private function servesTheWork(string $type, AbstractResourceEntityRepresentation $resource, array $data): bool
    {
        if (isset($data['embedUrl']) || isset($data['contentUrl'])) {
            return true;
        }
        foreach ($resource->value('bibo:content', ['all' => true]) as $value) {
            // Not MetadataValue::text(): an OCR text runs to hundreds of
            // kilobytes, and only its being public and non-empty matters.
            if ($value instanceof ValueRepresentation && $value->isPublic() && trim((string) $value->value()) !== '') {
                return true;
            }
        }
        if (!$resource instanceof ItemRepresentation) {
            return false;
        }
        foreach ($resource->media() as $media) {
            if (!$media->isPublic() || MetadataValue::url($media->originalUrl()) === null) {
                continue;
            }
            $mediaType = (string) $media->mediaType();
            if (
                $mediaType === 'application/pdf'
                || str_starts_with($mediaType, 'audio/')
                || str_starts_with($mediaType, 'video/')
                || ($type === 'ImageObject' && str_starts_with($mediaType, 'image/'))
            ) {
                return true;
            }
        }
        return false;
    }

    // ─── Value readers ──────────────────────────────────────────────────────
    // firstString(), firstLabel() and labels() live in the shared
    // ResourceValueReader trait; only the JSON-LD-specific readers remain here.

    /**
     * Where the video can actually be played: schema.org's contentUrl (the
     * file's own bytes) and embedUrl (a player), whichever the record supports.
     *
     * Neither was emitted before, which Search Console reports against every
     * video page in the archive. The two sources are disjoint in IWAC and
     * between them cover 1,789 of the 1,790 records:
     *
     *   - 1,745 name their source in fabio:hasURL, all but two of them a
     *     YouTube watch page → embedUrl, via {@see Text::youtubeEmbedUrl()}.
     *   - the 44 digitised from DVD hold the video itself as an item media
     *     → contentUrl, the media's original file URL.
     *
     * contentUrl is taken only from a media Omeka serves as video/*: it must
     * point at content bytes, so an item's cover image or a PDF programme is
     * not a candidate, and a private media is not one either.
     *
     * @return array{contentUrl?: string, embedUrl?: string}
     */
    private function videoUrls(AbstractResourceEntityRepresentation $resource): array
    {
        $out = [];

        foreach ($resource->value('fabio:hasURL', ['all' => true]) as $value) {
            if (!$value instanceof ValueRepresentation) {
                continue;
            }
            if (!$value->isPublic()) {
                continue;
            }
            $embed = Text::youtubeEmbedUrl($value->uri() ?: (MetadataValue::text($value) ?? ''));
            if ($embed !== null) {
                $out['embedUrl'] = $embed;
                break;
            }
        }

        if ($resource instanceof ItemRepresentation) {
            foreach ($resource->media() as $media) {
                if (!$media->isPublic() || !str_starts_with((string) $media->mediaType(), 'video/')) {
                    continue;
                }
                $url = MetadataValue::url(UrlPolicy::publicFileUrl((string) $media->originalUrl()));
                if ($url !== null) {
                    $out['contentUrl'] = $url;
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * Linked (or literal) resources for the first of $terms that has values.
     *
     * With $linkedOnly, a linked record is kept only when its class maps to
     * that @type; literals are kept either way.
     *
     * @param string[] $terms
     * @return array<array{'@type': string, name: string, url?: string}>
     */
    private function links(
        AbstractResourceEntityRepresentation $resource,
        array $terms,
        SiteRepresentation $site,
        string $type,
        ?string $linkedOnly = null
    ): array {
        // Keyed by URL, so two people of one name stay two, in the order the
        // record gives them; a literal repeating a linked name is dropped.
        $out = $linkedNames = [];
        foreach ($terms as $term) {
            foreach ($resource->value($term, ['all' => true]) as $value) {
                if (!$value instanceof ValueRepresentation) {
                    continue;
                }
                $label = MetadataValue::text($value);
                if ($label === null) {
                    continue;
                }
                $linked = $value->valueResource();
                if ($linked) {
                    if ($linkedOnly !== null && $this->mappedType($linked) !== $linkedOnly) {
                        continue;
                    }
                    $linkedType = $this->mappedType($linked) ?? $type;
                    $node = ['@type' => $linkedType === 'Organization' ? 'Organization' : $type, 'name' => $label];
                    $url = ResourceUrl::forSite($linked, $site->slug());
                    if ($url !== null) {
                        $node['url'] = $url;
                    }
                    $out[$url ?? 'name:' . $label] = $node;
                    $linkedNames['name:' . $label] = $url !== null;
                } else {
                    $out['name:' . $label] ??= ['@type' => $type, 'name' => $label];
                }
            }
            $out = array_diff_key($out, array_filter($linkedNames));
            if ($out) {
                break; // first populated term wins
            }
        }
        return array_values($out);
    }

    /**
     * An ISO 8601 time duration (PT2M49S, PT181M, PT1H2M3S) or null. Every
     * audiovisual extent IWAC holds has this shape; anything else in
     * dcterms:extent ("Pages: 12", "PAL") is not a duration and would make
     * the node invalid.
     */
    private static function duration(?string $extent): ?string
    {
        return $extent !== null && $extent !== 'PT'
            && preg_match('/^PT(?:\d+H)?(?:\d+M)?(?:\d+(?:\.\d+)?S)?$/D', $extent) === 1
            ? $extent
            : null;
    }

    /** A recording's dcterms:extent as a schema.org duration, or null. */
    private function extentDuration(AbstractResourceEntityRepresentation $resource): ?string
    {
        return self::duration($this->firstString($resource, ['dcterms:extent']));
    }

    /**
     * The @type a linked record's class maps to, or null for an unclassed or
     * unmapped one. An unclassed record never looks the map up: PHP 8.5
     * deprecates null as an array key, even behind ??.
     */
    private function mappedType(AbstractResourceEntityRepresentation $linked): ?string
    {
        $classId = ResourceUrl::classId($linked);
        return $classId !== null ? $this->classTypes[$classId] ?? null : null;
    }

    /**
     * The first public value of $term, as a name and URL. With $linkedOnly, a
     * linked record counts only when its class maps to that @type.
     *
     * @return array{name:string,url:?string}|null
     */
    private function firstLink(
        AbstractResourceEntityRepresentation $resource,
        string $term,
        SiteRepresentation $site,
        ?string $linkedOnly = null
    ): ?array {
        // The first *public* value: a private first value must not hide a
        // public second one.
        $value = null;
        foreach ($resource->value($term, ['all' => true]) as $candidate) {
            if (!$candidate instanceof ValueRepresentation || MetadataValue::text($candidate) === null) {
                continue;
            }
            $linked = $candidate->valueResource();
            if ($linkedOnly !== null && $linked && $this->mappedType($linked) !== $linkedOnly) {
                continue;
            }
            $value = $candidate;
            break;
        }
        if ($value === null) {
            return null;
        }
        $linked = $value->valueResource();
        return [
            'name' => (string) MetadataValue::text($value),
            'url'  => $linked ? ResourceUrl::forSite($linked, $site->slug()) : null,
        ];
    }

    /**
     * Parse IWAC's "lat, lng" coordinate literal (curation:coordinates).
     *
     * @return array{0:float,1:float}|null
     */
    private function coordinates(AbstractResourceEntityRepresentation $resource): ?array
    {
        $raw = $this->firstString($resource, ['curation:coordinates']);
        if ($raw === null) {
            return null;
        }
        $parts = array_map('trim', explode(',', $raw));
        if (count($parts) !== 2 || !is_numeric($parts[0]) || !is_numeric($parts[1])) {
            return null;
        }
        [$latitude, $longitude] = [(float) $parts[0], (float) $parts[1]];
        // Swapped or mistyped values name no place, and invalidate the node.
        return abs($latitude) <= 90 && abs($longitude) <= 180 ? [$latitude, $longitude] : null;
    }

    /**
     * External authority links for schema:sameAs. IWAC carries these in
     * dcterms:identifier as URI values (Wikidata, GeoNames, VIAF …). The same
     * property also holds opaque internal ids ("iwac-article-0000001") as plain
     * literals, so only URI-typed (or http-looking) values are emitted.
     * Public, because a Signposting `author` link names a person by the same
     * authority URIs.
     *
     * @return string[]
     */
    public function sameAsFor(AbstractResourceEntityRepresentation $resource): array
    {
        $out = [];
        foreach ($resource->value('dcterms:identifier', ['all' => true]) as $value) {
            if (!$value instanceof ValueRepresentation || !$value->isPublic()) {
                continue;
            }
            $uri = $value->uri();
            if (!$uri) {
                $candidate = MetadataValue::text($value) ?? '';
                $uri = preg_match('#^https?://#i', $candidate) ? $candidate : null;
            }
            if (MetadataValue::url($uri) !== null) {
                $out[$uri] = $uri;
            }
        }
        return array_values($out);
    }

    /**
     * The site's home at the URL that answers: its home page's own, which the
     * bare site URL only redirects to, else the site URL as the router builds
     * it (a trailing slash matches no route).
     */
    private function homeUrl(PhpRenderer $view, SiteRepresentation $site): string
    {
        $homepage = $site->homepage();
        $url = $homepage !== null && $homepage->isPublic() ? ResourceUrl::forSite($homepage, $site->slug()) : null;
        return $url ?? rtrim(
            UrlPolicy::publicUrl($view->url('site', ['site-slug' => $site->slug()], ['force_canonical' => true])),
            '/'
        );
    }
}
