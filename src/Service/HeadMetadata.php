<?php
declare(strict_types=1);

namespace IwacSeo\Service;

use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Representation\AbstractResourceEntityRepresentation;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Representation\ItemSetRepresentation;
use Omeka\Api\Representation\MediaRepresentation;
use Omeka\Api\Representation\SitePageRepresentation;
use Omeka\Api\Representation\SiteRepresentation;

/**
 * Computes and injects every <head> SEO signal into Omeka's request-global head
 * placeholder helpers (headTitle / headMeta / headLink / headScript). The
 * theme echoes those helpers in <head>, so nothing here needs a theme edit.
 *
 * One shared instance lives for the whole request (registered shared in the
 * service manager). The Module's listeners call it in two phases:
 *
 *   1. During the action view render (view.show.after / view.browse.after) the
 *      resource- or page-specific signals are applied — these always win.
 *   2. During the layout render (view.layout, fired last) applyGlobals() adds
 *      the site-wide constants (og:site_name, verification tags, …) and
 *      gap-fills anything the first phase did not set.
 *
 * Which signals phase 1 produced is tracked by {@see HeadWriter}, which also
 * performs the writes, so phase 2 only fills gaps and never clobbers a resource
 * value. This class is the policy — what a resource, page or browse listing
 * should say — and holds no per-request state beyond a memoised default image.
 */
class HeadMetadata
{
    private const DESCRIPTION_MAX = 160;

    /** X's limit on image alt text; Open Graph sets none. */
    private const IMAGE_ALT_MAX = 420;

    /** @var array{url:string,alt:?string}|null */
    private ?array $defaultImage = null;
    private bool $defaultImageResolved = false;

    /**
     * @param ImageDimensions|null $imageDimensions null leaves og:image:width
     *   and og:image:height out, as for any image whose size is unknown
     * @param Signposting|null $signposting null emits no FAIR Signposting links
     */
    public function __construct(
        private readonly SettingsGate $settings,
        private readonly HeadWriter $head,
        private readonly StructuredData $structuredData,
        private readonly CitationMeta $citationMeta,
        private readonly Hreflang $hreflang,
        private readonly ZoteroRdf $zoteroRdf,
        private readonly ?ImageDimensions $imageDimensions = null,
        private readonly ?Signposting $signposting = null,
    ) {
    }

    // ─── Phase 1: resource pages ────────────────────────────────────────────

    /**
     * @return string|null Optional body markup to echo after the resource view:
     *   the unAPI <abbr class="unapi-id"> element for items served as Zotero RDF,
     *   or null. Everything else here goes into the <head> placeholder helpers.
     */
    public function applyResource(
        PhpRenderer $view,
        AbstractResourceEntityRepresentation $resource,
        SiteRepresentation $site
    ): ?string {
        $title = (string) $resource->displayTitle();
        $locale = ViewLocale::forCitation($view);
        $description = $this->resourceDescription($resource, $site, $locale);
        $canonical = ResourceUrl::forSite($resource, $site->slug());
        $thumbnail = $this->resourceThumbnail($view, $resource);

        $this->head->openGraph($view, [
            'og:type'  => 'article',
            'og:title' => $title,
            'og:url'   => $canonical,
        ]);
        // Never empty: resourceDescription() falls back to the title.
        $this->head->description($view, $description);
        $this->head->openGraph($view, ['og:description' => $description]);
        if ($canonical !== null) {
            $this->head->canonical($view, $canonical);
        }
        // A picture of the record is described by its own alt text, else by
        // the record's title. The site's share graphic stands in when it has
        // none, and is described as itself, never as the record.
        if ($thumbnail !== null) {
            $this->shareImage($view, $thumbnail['url'], $thumbnail['alt'] ?? $title);
        } else {
            $this->defaultShareImage($view, $site);
        }
        $this->head->mark('og:title');

        $this->resourceJsonLd($view, $resource, $site, $canonical, $thumbnail['url'] ?? null, $locale);

        // Highwire Press + Dublin Core <meta> so Zotero / Google Scholar capture
        // the page as a reference.
        if ($this->settings->isOn('iwac_seo_citation_meta', true)) {
            $this->citationMeta->apply($view, $resource, $canonical);
        }

        // FAIR Signposting: the same record pointed out to machines — what to
        // cite, its citation downloads, its type, authors, licence and files.
        if ($canonical !== null) {
            $this->signpost($view, $resource, $canonical, $site);
        }

        // Bilingual: link this item to its counterpart on the other-language
        // site (the same o:id, different site slug).
        $this->alternates($view, $this->hreflang->forResource($resource));

        // unAPI discovery for primary-source items. Advertise a Zotero-RDF
        // endpoint so the Zotero Connector imports the rich record (call number,
        // single-field institutional creators, tags) — unAPI outranks Embedded
        // Metadata, so for these kinds it supersedes the meta tags emitted above.
        // Returns the <abbr class="unapi-id"> element to echo in the page body.
        if (
            $canonical !== null
            && $resource instanceof ItemRepresentation
            && $this->settings->isOn('iwac_seo_unapi', true)
            && $this->zoteroRdf->isEligible(ResourceUrl::classId($resource))
        ) {
            $view->headLink([
                'rel'   => 'unapi-server',
                'type'  => 'application/xml',
                'title' => 'unAPI',
                'href'  => UrlPolicy::publicUrl($view->serverUrl('/unapi')),
            ]);
            return sprintf(
                '<abbr class="unapi-id" title="%s"></abbr>',
                $view->escapeHtmlAttr($canonical)
            );
        }
        return null;
    }

    /**
     * The Signposting links the page emitted, for the Module to repeat as an
     * HTTP `Link` header. Empty on any page that is not a record's.
     *
     * @return array<int,array{rel:string,href:string,type?:string}>
     */
    public function signposts(): array
    {
        return $this->head->writtenSignposts();
    }

    // ─── Phase 1: static site pages ─────────────────────────────────────────

    /**
     * @param array{title?:string,description?:string,image?:int|string,robots?:string} $overrides
     */
    public function applyPage(
        PhpRenderer $view,
        SitePageRepresentation $page,
        SiteRepresentation $site,
        array $overrides,
        bool $isHomepage
    ): void {
        $canonical = ResourceUrl::forSite($page, $site->slug());
        $this->head->canonical($view, $canonical);

        $title = isset($overrides['title']) && $overrides['title'] !== ''
            ? $overrides['title']
            : (string) $page->title();
        // Fully own the <title> when an editor set a custom one (clear the stack
        // first so the page's default title segment is replaced, not appended);
        // the theme appends the site + installation suffix afterwards.
        if (isset($overrides['title']) && $overrides['title'] !== '') {
            $this->head->title($view, (string) $overrides['title']);
        }

        $description = isset($overrides['description']) && $overrides['description'] !== ''
            ? $this->truncate($overrides['description'])
            : $this->pageDescription($page, $isHomepage);
        if ($description !== null) {
            $this->head->description($view, $description);
        }

        $image = null;
        if (!empty($overrides['image'])) {
            $image = $this->asset($view, (int) $overrides['image']);
        }
        if ($image !== null) {
            $this->shareImage($view, $image['url'], $image['alt'] ?? $title);
        }

        $this->head->openGraph($view, array_filter([
            'og:type'        => 'website',
            'og:title'       => $title,
            'og:url'         => $canonical,
            'og:description' => $description,
        ], static fn ($v) => $v !== null && $v !== ''));
        $this->head->mark('og:title');

        if (!empty($overrides['robots'])) {
            $this->head->robots($view, (string) $overrides['robots']);
        }

        if ($isHomepage && $this->jsonLdEnabled()) {
            $this->head->jsonLd($view, $this->structuredData->webSite($view, $site));
        }

        // Bilingual: link this static page to its translated counterpart on the
        // other-language site (resolved from the configured page-slug map).
        $this->alternates($view, $this->hreflang->forPage($view, $page, $site));
    }

    // ─── Phase 1: browse / search listing pages ─────────────────────────────

    /**
     * @param ItemSetRepresentation|null $itemSet the item set whose page this
     *   is: Omeka renders /item-set/{id} as a browse of its items
     */
    public function applyBrowse(PhpRenderer $view, SiteRepresentation $site, ?ItemSetRepresentation $itemSet = null): void
    {
        // Self-referential canonical (full current URL) keeps facet/sort
        // variants from looking like duplicate content while staying safe for
        // paginated pages (no collapsing page 2 onto page 1).
        $current = UrlPolicy::canonical(UrlPolicy::publicUrl($view->serverUrl(true)));
        $this->head->canonical($view, $current);

        // Noindex filtered/sorted variants. Clean pagination and landing pages
        // stay indexable — crucially the
        // item-set pages (/item-set/{id}), which are listed in the sitemap;
        // marking them noindex made Search Console reject that sitemap.
        if ($this->isVariant($current) && $this->settings->isOn('iwac_seo_noindex_browse')) {
            $this->head->robots($view, 'noindex, follow');
        }

        // An item set's landing page is the set's own page, signposted like a
        // record and paired with its other-language twin, as the sitemap pairs
        // it — on its clean URL only: a filtered or later page is noindex or a
        // series member, and an alternate must name the page's own canonical.
        if ($itemSet !== null && Text::withoutQuery($current) === $current) {
            $this->describeItemSet($view, $itemSet, $site, $current);
            $this->signpost($view, $itemSet, $current, $site);
            $this->alternates($view, $this->hreflang->forResource($itemSet));
        }
    }

    /** An item set's title, description, picture and JSON-LD, on its own page. */
    private function describeItemSet(
        PhpRenderer $view,
        ItemSetRepresentation $itemSet,
        SiteRepresentation $site,
        string $canonical
    ): void {
        $title = (string) $itemSet->displayTitle();
        $locale = ViewLocale::forCitation($view);
        $description = $this->resourceDescription($itemSet, $site, $locale);
        $this->head->description($view, $description);
        $this->head->openGraph($view, [
            'og:type'        => 'website',
            'og:title'       => $title,
            'og:url'         => $canonical,
            'og:description' => $description,
        ]);
        $this->head->mark('og:title');

        $thumbnail = $this->resourceThumbnail($view, $itemSet);
        if ($thumbnail !== null) {
            $this->shareImage($view, $thumbnail['url'], $thumbnail['alt'] ?? $title);
        }
        $this->resourceJsonLd($view, $itemSet, $site, $canonical, $thumbnail['url'] ?? null, $locale);
    }

    // ─── Phase 2: site-wide constants + gap-fill (view.layout) ──────────────

    public function applyGlobals(PhpRenderer $view, SiteRepresentation $site): void
    {
        $headMeta = $view->headMeta();

        // Master noindex (staging) overrides everything.
        if ($this->settings->isOn('iwac_seo_noindex_site')) {
            $this->head->robots($view, 'noindex, nofollow', true);
        }

        // Verification tags — site-wide, on every public page.
        $gsc = Text::extractToken($this->settings->raw('iwac_seo_gsc_verification'));
        if ($gsc !== '') {
            $headMeta->appendName('google-site-verification', $gsc);
        }
        $bing = Text::extractToken($this->settings->raw('iwac_seo_bing_verification'));
        if ($bing !== '') {
            $headMeta->appendName('msvalidate.01', $bing);
        }

        // Open Graph / Twitter constants.
        $this->head->openGraph($view, ['og:site_name' => $site->title()]);
        // Through ogLocale() so a bare site locale ("fr") still emits the
        // language_TERRITORY form Open Graph expects, matching the
        // og:locale:alternate values below.
        $this->head->openGraph($view, ['og:locale' => $this->ogLocale(ViewLocale::resolve($view))]);
        // Advertise the other-language site(s) as og:locale:alternate.
        if ($this->hreflang->isEnabled()) {
            $currentSlug = $site->slug();
            foreach ($this->hreflang->sites() as $slug => $lang) {
                if ($slug !== $currentSlug) {
                    $this->head->appendOpenGraph(
                        $view,
                        'og:locale:alternate',
                        $this->ogLocale((string) $lang)
                    );
                }
            }
        }
        $headMeta->appendName('twitter:card', 'summary_large_image');
        $twitter = $this->settings->text('iwac_seo_twitter_site');
        if ($twitter !== '') {
            $headMeta->appendName('twitter:site', $twitter);
        }

        // Gap-fills (only when phase 1 set nothing).
        if (!$this->head->has('description')) {
            $default = $this->settings->text('iwac_seo_default_description');
            if ($default !== '') {
                $this->head->description($view, $this->truncate($default));
            }
        }
        if (!$this->head->has('image')) {
            $this->defaultShareImage($view, $site);
        }
        // Apply the shared URL policy to routes without resource/page metadata.
        // Filter variants receive noindex; tracking and pagination use the same
        // rules as Omeka browse routes.
        if (!$this->head->has('canonical')) {
            $current = UrlPolicy::publicUrl($view->serverUrl(true));
            $this->head->canonical($view, UrlPolicy::canonical($current));
            if ($this->isVariant($current) && $this->settings->isOn('iwac_seo_noindex_browse')) {
                $this->head->robots($view, 'noindex, follow');
            }
        }
        if (!$this->head->has('og:title')) {
            // Mirror the rendered <title>'s leading segment as og/twitter title.
            $title = $this->head->leadingTitle($view) ?? $site->title();
            if ($title !== '') {
                $this->head->openGraph($view, ['og:title' => $title, 'og:type' => 'website']);
            }
        }
        // Mirror description → og/twitter description if still missing.
        $written = $this->head->writtenDescription();
        if ($written !== null && !$this->head->has('og:description')) {
            $this->head->openGraph($view, ['og:description' => $written]);
        }
        // og:url is a page's identity to anything that shares it, so mirror
        // whatever canonical was written rather than re-deriving it — the two
        // disagreeing is how a share of /search?facet[…] gets its own card.
        if (!$this->head->has('og:url')) {
            $url = $this->head->writtenCanonical() ?? UrlPolicy::publicUrl($view->serverUrl(true));
            $this->head->openGraph($view, ['og:url' => $url]);
        }
        // Last, once every indexing directive above (page override, browse
        // rule, staging switch) has had its say; the writer drops the hint on
        // a noindex page whichever order they come in.
        $this->head->largeImagePreview($view);
    }

    // ─── Helpers ────────────────────────────────────────────────────────────

    /** The record's schema.org document and its breadcrumb. */
    private function resourceJsonLd(
        PhpRenderer $view,
        AbstractResourceEntityRepresentation $resource,
        SiteRepresentation $site,
        ?string $canonical,
        ?string $thumbnail,
        string $locale
    ): void {
        if (!$this->jsonLdEnabled()) {
            return;
        }
        $data = $this->structuredData->forResource($resource, $site, $canonical, $thumbnail, $thumbnail, $locale);
        if ($data !== null) {
            $this->head->jsonLd($view, $data);
        }
        $breadcrumb = $this->structuredData->breadcrumb($view, $resource, $site, $canonical);
        if ($breadcrumb !== null) {
            $this->head->jsonLd($view, $breadcrumb);
        }
    }

    /**
     * What a page without a description of its own says: its opening text. The
     * home page stands for the site, so the site's description comes first
     * there, and is left to the gap-fill.
     */
    private function pageDescription(SitePageRepresentation $page, bool $isHomepage): ?string
    {
        if ($isHomepage && $this->settings->text('iwac_seo_default_description') !== '') {
            return null;
        }
        $excerpt = PageExcerpt::of($page);
        return $excerpt !== null ? $this->truncate($excerpt) : null;
    }

    /** Write the record's Signposting links, kept for the HTTP Link header too. */
    private function signpost(
        PhpRenderer $view,
        AbstractResourceEntityRepresentation $resource,
        string $canonical,
        SiteRepresentation $site
    ): void {
        if ($this->signposting === null) {
            return;
        }
        $origin = UrlPolicy::publicUrl($view->serverUrl('/'));
        $this->head->signposts(
            $view,
            $this->signposting->links($resource, $canonical, $site->slug(), $origin)
        );
    }

    private function resourceDescription(
        AbstractResourceEntityRepresentation $resource,
        SiteRepresentation $site,
        string $locale
    ): string {
        // Newspaper articles carry their summary in bibo:shortDescription (the
        // AI summary); references and publication issues use dcterms:abstract;
        // authority records (persons, organisations, events) use
        // dcterms:description. Try them in that order. NOTE: this order is
        // deliberately different from ResourceValueReader::ABSTRACT_TERMS —
        // a meta description wants the punchy summary, a citation wants the
        // formal abstract. Do not unify the two.
        foreach (['bibo:shortDescription', 'dcterms:abstract', 'dcterms:description', 'bibo:abstract'] as $term) {
            $text = MetadataValue::select($resource, [$term], $locale);
            if ($text !== null) {
                return $this->truncate($text);
            }
        }
        // Fallback so the tag is never empty and stays unique per page: the
        // title within the collection. Built from the (already localised) site
        // title, so it reads correctly on both the French and English IWAC
        // sites without needing translation here.
        $title = (string) $resource->displayTitle();
        if ($title === '') {
            $title = ResourceUrl::classLabel($resource) ?? 'Record';
        }
        return $this->truncate(sprintf('%s — %s', $title, $site->title()));
    }

    /**
     * The resource's *own* thumbnail, with no site-default fallback.
     *
     * Kept separate from the share image because the two answer different
     * questions. og:image may honestly fall back to the site's default graphic —
     * a share card needs some picture. schema.org's thumbnailUrl claims to
     * depict the resource, so falling back there would tell Google the site
     * logo is a still from the video.
     *
     * Its alt text comes from wherever the picture does — the asset's, or the
     * media's as Omeka resolves it for its own thumbnails (the media's alt
     * text, else the property the installation names in
     * `media_alt_text_property`) — so the share card describes the same
     * picture the page shows.
     *
     * @return array{url:string,alt:?string}|null
     */
    private function resourceThumbnail(
        PhpRenderer $view,
        AbstractResourceEntityRepresentation $resource
    ): ?array {
        // An asset assigned to the resource itself comes first: it is the
        // editor's explicit choice of picture, and the one way to give a video
        // whose file yielded no still a thumbnail that is actually of it.
        $asset = $resource->thumbnail();
        if ($asset !== null) {
            $url = (string) $asset->assetUrl();
            if ($url !== '') {
                return ['url' => $this->absolutize($view, $url), 'alt' => self::altText(static fn () => $asset->altText())];
            }
        }

        $media = null;
        if ($resource instanceof ItemRepresentation) {
            $media = $resource->primaryMedia();
        } elseif ($resource instanceof MediaRepresentation) {
            $media = $resource;
        }
        // thumbnailUrl() never returns null: a media with no derivatives — a
        // video the server could not extract a frame from — gets Omeka's
        // generic file-type icon instead. That icon is not a picture of the
        // resource, so it is not a thumbnail here any more than the site's
        // share graphic is; only a media that has its own derivatives counts.
        if ($media instanceof MediaRepresentation && $media->isPublic() && $media->hasThumbnails()) {
            $thumb = $media->thumbnailUrl('large');
            if ($thumb) {
                return [
                    'url' => $this->absolutize($view, $thumb),
                    'alt' => self::altText(static fn () => $media->altTextResolved()),
                ];
            }
        }
        // Item sets, and media without a thumbnail, simply have none.
        return null;
    }

    /**
     * Alt text as Omeka holds it, or null when there is none. The fallback
     * property can hand back a value representation rather than a string, and
     * a lookup that fails costs the card its alt text, never the page.
     *
     * @param callable():mixed $read
     */
    private static function altText(callable $read): ?string
    {
        try {
            $text = trim((string) $read());
        } catch (\Throwable $e) {
            return null;
        }
        return $text !== '' ? $text : null;
    }

    /** Write the share image, with its size when the file store knows it. */
    private function shareImage(PhpRenderer $view, string $url, string $alt): void
    {
        $this->head->image(
            $view,
            $url,
            Text::truncate($alt, self::IMAGE_ALT_MAX),
            $this->imageDimensions?->of($url)
        );
    }

    /**
     * The site's default share graphic, if one is configured — described by
     * its own alt text, else as the site it stands for.
     */
    private function defaultShareImage(PhpRenderer $view, SiteRepresentation $site): void
    {
        $image = $this->resolveDefaultImage($view);
        if ($image !== null) {
            $this->shareImage($view, $image['url'], $image['alt'] ?? (string) $site->title());
        }
    }

    /**
     * Omeka file/asset URLs are usually absolute already, but built from the
     * request's host; a root-relative path gets the host prepended. Either way
     * the result is pinned to the public origin ({@see UrlPolicy::publicFileUrl()}).
     */
    private function absolutize(PhpRenderer $view, string $url): string
    {
        if ($url === '') {
            return $url;
        }
        if (preg_match('#^https?://#i', $url)) {
            return UrlPolicy::publicFileUrl($url);
        }
        return UrlPolicy::publicUrl($view->serverUrl($url));
    }

    /** @return array{url:string,alt:?string}|null */
    private function resolveDefaultImage(PhpRenderer $view): ?array
    {
        if ($this->defaultImageResolved) {
            return $this->defaultImage;
        }
        $this->defaultImageResolved = true;
        $assetId = $this->settings->int('iwac_seo_default_share_image');
        if ($assetId > 0) {
            $this->defaultImage = $this->asset($view, $assetId);
        }
        return $this->defaultImage;
    }

    /** @return array{url:string,alt:?string}|null */
    private function asset(PhpRenderer $view, int $assetId): ?array
    {
        if ($assetId <= 0) {
            return null;
        }
        try {
            $asset = $view->api()->read('assets', $assetId)->getContent();
            $url = $this->absolutize($view, (string) $asset->assetUrl());
        } catch (\Throwable $e) {
            return null;
        }
        return $url !== '' ? ['url' => $url, 'alt' => self::altText(static fn () => $asset->altText())] : null;
    }

    private function truncate(string $text): string
    {
        return Text::truncate($text, self::DESCRIPTION_MAX);
    }

    /**
     * @param array<int,array{lang:string,href:string,slug:string}> $alternates
     */
    private function alternates(PhpRenderer $view, array $alternates): void
    {
        $this->head->alternates($view, $alternates, $this->hreflang->xDefaultSlug());
    }

    /**
     * Map a bare language code to an Open Graph locale (language_TERRITORY).
     * Codes that already carry a territory ("en_US", "en-GB") pass through
     * with the separator normalised.
     */
    private function ogLocale(string $lang): string
    {
        $map = ['fr' => 'fr_FR', 'en' => 'en_US'];
        if (isset($map[$lang])) {
            return $map[$lang];
        }
        return str_contains($lang, '-') ? str_replace('-', '_', $lang) : $lang;
    }

    /**
     * Is this URL a filtered / paginated / sorted variant of a page rather than
     * the page itself? Carrying a query string is the whole test.
     */
    private function isVariant(string $url): bool
    {
        return UrlPolicy::isFiltered($url);
    }

    private function jsonLdEnabled(): bool
    {
        return $this->settings->isOn('iwac_seo_jsonld_enabled', true);
    }
}
