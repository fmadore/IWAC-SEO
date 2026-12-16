<?php
declare(strict_types=1);

namespace IwacSeo\Controller;

use IwacSeo\Controller\Concern\SendsResponses;
use IwacSeo\Service\Hreflang;
use IwacSeo\Service\HttpCache;
use IwacSeo\Service\LlmsTxt;
use IwacSeo\Service\RobotsTxt;
use IwacSeo\Service\SettingsGate;
use IwacSeo\Service\Sitemap\SitemapDocument;
use IwacSeo\Service\SitemapGenerator;
use IwacSeo\Service\SiteResolver;
use Laminas\Http\Response;
use Laminas\Mvc\Controller\AbstractActionController;
use Omeka\Api\Representation\SiteRepresentation;

/**
 * Public, anonymous endpoints served at the host root (the routes fall through
 * nginx to Omeka's index.php — no web-server config needed):
 *
 *   /sitemap.xml               sitemap index
 *   /sitemap-pages.xml         site pages (+ home)
 *   /sitemap-item-sets.xml     item-set browse pages
 *   /sitemap-items-{n}.xml     items, chunked at iwac_seo.sitemap.item_chunk_size
 *   /robots.txt                points crawlers at the sitemap
 *   /llms.txt                  guides AI agents to the machine interfaces
 *   /{indexnow-key}.txt        IndexNow ownership key
 */
class SitemapController extends AbstractActionController
{
    use SendsResponses;

    private ?int $ttl = null;

    public function __construct(
        private readonly SitemapGenerator $generator,
        private readonly SiteResolver $siteResolver,
        private readonly SettingsGate $settings,
        private readonly Hreflang $hreflang,
        private readonly RobotsTxt $robots,
        private readonly LlmsTxt $llms,
    ) {
    }

    public function sitemapIndexAction(): Response
    {
        if (!$this->sitemapEnabled()) {
            return $this->notFound();
        }
        $site = $this->resolveSite();
        if (!$site) {
            return $this->notFound();
        }
        $pageSites = [];
        foreach (array_keys($this->hreflang->sites()) as $slug) {
            if ($slug !== $site->slug() && $this->siteResolver->publicSite($slug)) {
                $pageSites[] = $slug;
            }
        }
        return $this->xml($this->generator->buildIndex($this->hostUrl($site), $site->id(), $this->ttl(), $pageSites));
    }

    public function pagesAction(): Response
    {
        if (!$this->sitemapEnabled()) {
            return $this->notFound();
        }
        $site = $this->resolveSite();
        if (!$site) {
            return $this->notFound();
        }

        // Pass the site navigation tree + homepage so the sitemap mirrors the
        // menu structure (order + depth-based priority). Guarded so a missing
        // method or empty nav simply degrades to listing every public page.
        $navTree = [];
        $homepageId = null;
        try {
            $nav = $site->navigation();
            $navTree = is_array($nav) ? $nav : [];
            $homepage = $site->homepage();
            $homepageId = $homepage ? $homepage->id() : null;
        } catch (\Throwable $e) {
            // degrade gracefully
        }

        return $this->xml($this->generator->buildPages(
            $this->siteUrl($site),
            $site->id(),
            $this->ttl(),
            $navTree,
            $homepageId
        ));
    }

    public function itemSetsAction(): Response
    {
        if (!$this->sitemapEnabled()) {
            return $this->notFound();
        }
        $site = $this->resolveSite();
        if (!$site) {
            return $this->notFound();
        }
        return $this->xml($this->generator->buildItemSets(
            $this->siteUrl($site),
            $site->id(),
            $this->ttl(),
            $this->altBases($site),
            $this->xDefaultBase($site)
        ));
    }

    public function itemsAction(): Response
    {
        if (!$this->sitemapEnabled()) {
            return $this->notFound();
        }
        $site = $this->resolveSite();
        if (!$site) {
            return $this->notFound();
        }
        $chunk = (int) $this->params()->fromRoute('chunk', 1);
        if ($chunk < 1) {
            return $this->notFound();
        }
        // Null past the last chunk. A cached chunk is served first, so cached
        // requests stay query-free whichever chunk they ask for.
        $document = $this->generator->buildItems(
            $this->siteUrl($site),
            $site->id(),
            $chunk,
            $this->ttl(),
            $this->altBases($site),
            $this->xDefaultBase($site)
        );
        return $document === null ? $this->notFound() : $this->xml($document);
    }

    public function robotsAction(): Response
    {
        // Crawlers must be able to fetch noindex, so the staging switch adds no
        // Disallow here; private staging requires authentication.
        $site = $this->resolveSite();
        $sitemap = $this->sitemapEnabled() && $site ? $this->hostUrl($site) . '/sitemap.xml' : null;
        return $this->text($this->robots->render($sitemap));
    }

    public function llmsAction(): Response
    {
        $site = $this->resolveSite();
        if (!$site || !$this->llms->isConfigured()) {
            return $this->notFound();
        }
        // A document, so noindex like the module's other machine-readable
        // files: it should not compete with the home page in search results.
        return $this->respond(
            $this->llms->render($this->hostUrl($site), $this->sitemapEnabled()),
            'text/plain; charset=utf-8',
            200,
            ['Cache-Control' => 'public, max-age=' . HttpCache::MAX_AGE]
        );
    }

    public function indexNowKeyAction(): Response
    {
        $configured = $this->settings->text('iwac_seo_indexnow_key');
        $requested = (string) $this->params()->fromRoute('key', '');
        if ($configured === '' || !hash_equals($configured, $requested)) {
            return $this->notFound();
        }
        // Short-lived: after a key rotation no cache may go on serving the old one.
        return $this->text($configured . "\n", ['Cache-Control' => 'public, max-age=' . HttpCache::MAX_AGE]);
    }

    // ─── Helpers ────────────────────────────────────────────────────────────

    private function resolveSite(): ?SiteRepresentation
    {
        $slug = $this->params()->fromRoute('site-slug');
        if (is_string($slug) && $slug !== '') {
            return $this->siteResolver->publicSite($slug);
        }
        return $this->siteResolver->defaultSite();
    }

    public function onDispatch(\Laminas\Mvc\MvcEvent $e): mixed
    {
        try {
            return parent::onDispatch($e);
        } catch (\Throwable $error) {
            error_log('IwacSeo: sitemap unavailable: ' . $error->getMessage());
            return $this->respond(
                'Temporarily unavailable',
                'text/plain; charset=utf-8',
                503,
                ['Retry-After' => '300', 'Cache-Control' => 'no-store']
            );
        }
    }

    private function siteUrl(SiteRepresentation $site): string
    {
        return $this->siteBase($site->slug());
    }

    /**
     * A site's root URL as the `site` route builds it (`/s/{slug}`, or the
     * bare `/{slug}` for a site in iwac_seo.urls.bare_slugs), without a
     * trailing slash.
     */
    private function siteBase(string $slug): string
    {
        return rtrim(
            \IwacSeo\Service\UrlPolicy::publicUrl($this->url()->fromRoute('site', ['site-slug' => $slug], ['force_canonical' => true])),
            '/'
        );
    }

    private function hostUrl(SiteRepresentation $site): string
    {
        return SiteResolver::hostFromUrl($this->siteUrl($site));
    }

    /**
     * Per-language site bases for hreflang annotations in the sitemap, e.g.
     * ['lang' => 'fr', 'base' => 'https://host/afrique_ouest']. Each shared
     * resource has the same path under every base. Empty when hreflang is off.
     *
     * @return array<int,array{lang:string,base:string}>
     */
    private function altBases(SiteRepresentation $site): array
    {
        if (!$this->hreflang->isEnabled()) {
            return [];
        }
        $bases = [];
        foreach ($this->hreflang->sites() as $slug => $lang) {
            $bases[] = ['lang' => (string) $lang, 'base' => $this->siteBase((string) $slug)];
        }
        return $bases;
    }

    private function xDefaultBase(SiteRepresentation $site): ?string
    {
        if (!$this->hreflang->isEnabled()) {
            return null;
        }
        $slug = $this->hreflang->xDefaultSlug();
        return $slug !== null ? $this->siteBase($slug) : null;
    }

    /** Memoised: every action reads it for the build and again for the header. */
    private function ttl(): int
    {
        return $this->ttl ??= $this->settings->int('iwac_seo_sitemap_ttl', 86400);
    }

    private function sitemapEnabled(): bool
    {
        return $this->settings->isOn('iwac_seo_sitemap_enabled', true);
    }

    /**
     * The XML is already file-cached server-side, so crawlers and any CDN are
     * told to reuse it for the same window, and a revalidation after that
     * window is answered 304 while the document is unchanged. The document
     * carries its own generation time, so Last-Modified is honest whether it
     * was served from the cache or built just now; the ETag covers a rebuild
     * that produced the same bytes.
     */
    private function xml(SitemapDocument $document): Response
    {
        return $this->respondCacheable(
            $document->xml,
            'application/xml; charset=utf-8',
            (new \DateTimeImmutable())->setTimestamp($document->lastModified),
            200,
            [],
            $this->ttl()
        );
    }

    /**
     * @param array<string,string> $headers extra header lines
     */
    private function text(string $body, array $headers = []): Response
    {
        // robots.txt is a directive file, not a document: no X-Robots-Tag.
        return $this->respond($body, 'text/plain; charset=utf-8', 200, $headers, false);
    }

    private function notFound(): Response
    {
        return $this->respondWithStatus(404);
    }
}
