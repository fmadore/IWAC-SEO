<?php
declare(strict_types=1);

namespace IwacSeo\Controller;

use IwacSeo\Controller\Concern\SendsResponses;
use IwacSeo\Router\RecordUrl;
use IwacSeo\Service\ResourceUrl;
use IwacSeo\Service\SettingsGate;
use IwacSeo\Service\SiteResolver;
use IwacSeo\Service\UrlPolicy;
use IwacSeo\Service\ViewLocale;
use IwacSeo\Service\ZoteroRdf;
use Laminas\Http\Response;
use Laminas\Mvc\Controller\AbstractActionController;
use Omeka\Api\Manager as ApiManager;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Settings\SiteSettings;

/**
 * unAPI endpoint (/unapi) — serves IWAC primary-source items as Zotero RDF.
 *
 *   GET /unapi                                  → supported-formats list (HTTP 200)
 *   GET /unapi?id={itemURL}                     → formats for that id (HTTP 300)
 *   GET /unapi?id={itemURL}&format=rdf_zotero   → the item as Zotero RDF (HTTP 200)
 *
 * The id is the item's public page URL — the value of the page's
 * <abbr class="unapi-id"> (emitted by HeadMetadata). Zotero ranks the unAPI
 * translator (priority 300) above Embedded Metadata (400), so when both are
 * present the Connector imports this RDF instead of scraping the meta tags,
 * which is what lets us set the call number (Cote) and single-field creators.
 *
 * The RDF and both format lists carry an ETag and may be cached for five
 * minutes; the RDF also carries the item's last change as Last-Modified.
 *
 * The RDF reads in the language of the site the id names (`/s/{slug}/item/…`,
 * or `/{slug}/item/…` for a site served without the prefix; the id may be
 * numeric or an IWAC identifier, {@see RecordUrl}),
 * as the /cite downloads read in their `?site=`'s: an English page must not
 * hand Zotero the French abstract.
 *
 * @see \IwacSeo\Service\ZoteroRdf
 */
class UnapiController extends AbstractActionController
{
    use SendsResponses;

    /** The only format we serve; rdf_zotero is Zotero's most-preferred unAPI format. */
    private const FORMAT = 'rdf_zotero';

    public function __construct(
        private readonly ZoteroRdf $zoteroRdf,
        private readonly ApiManager $api,
        private readonly SettingsGate $settings,
        private readonly SiteResolver $siteResolver,
        private readonly SiteSettings $siteSettings,
    ) {
    }

    public function unapiAction(): Response
    {
        if (!$this->enabled()) {
            return $this->status(404);
        }

        $id = trim((string) $this->params()->fromQuery('id', ''));
        $format = trim((string) $this->params()->fromQuery('format', ''));

        // No id → advertise the server's formats (Zotero's first, default request).
        if ($id === '') {
            return $this->formats(200);
        }

        $item = $this->resolveItem($id);
        if ($item === null) {
            return $this->status(404);
        }

        // id but no format → the formats available for this id (unAPI: HTTP 300).
        if ($format === '') {
            return $this->formats(300);
        }
        if ($format !== self::FORMAT) {
            return $this->status(406);
        }

        $rdf = $this->zoteroRdf->render($item, $id, $this->locale($id));
        if ($rdf === null) {
            return $this->status(404);
        }
        return $this->body($rdf, 'application/rdf+xml; charset=utf-8', 200, self::modified($item));
    }

    // ─── Helpers ────────────────────────────────────────────────────────────

    /**
     * Resolve a unAPI id (an item page URL on this host) to a public, eligible
     * item. Rejects ids that are not for this host so the endpoint cannot be
     * used to reflect arbitrary URLs into the served RDF.
     */
    private function resolveItem(string $id): ?ItemRepresentation
    {
        if (!UrlPolicy::isOwnHost($id, $this->httpRequest()->getUri()->getHost())) {
            return null;
        }
        $record = RecordUrl::item($id);
        if ($record === null) {
            return null;
        }

        try {
            $item = $this->api->read('items', $record['id'])->getContent();
        } catch (\Omeka\Api\Exception\NotFoundException | \Omeka\Api\Exception\PermissionDeniedException $e) {
            return null;
        }
        if (!$item instanceof ItemRepresentation) {
            return null;
        }
        if (!$item->isPublic()) {
            return null;
        }
        return $this->zoteroRdf->isEligible(ResourceUrl::classId($item)) ? $item : null;
    }

    /**
     * The language of the site an id names, else the default site's — the
     * download controller's rule, read from the URL rather than `?site=`.
     */
    private function locale(string $id): ?string
    {
        $record = RecordUrl::item($id);
        $site = $record !== null ? $this->siteResolver->publicSite($record['site']) : null;
        $site ??= $this->siteResolver->defaultSite();
        return $site !== null ? ViewLocale::forSite($this->siteSettings, $this->settings, $site) : null;
    }

    private function formats(int $status): Response
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<formats>' . "\n"
            . '  <format name="' . self::FORMAT . '" type="application/rdf+xml"/>' . "\n"
            . '</formats>' . "\n";
        return $this->body($xml, 'application/xml; charset=utf-8', $status);
    }

    private function enabled(): bool
    {
        return $this->settings->isOn('iwac_seo_unapi', true);
    }

    private function body(string $content, string $contentType, int $status = 200, ?\DateTimeInterface $modified = null): Response
    {
        return $this->respondCacheable($content, $contentType, $modified, $status);
    }

    /** When the item last changed, else when it was made, for Last-Modified. */
    private static function modified(ItemRepresentation $item): ?\DateTimeInterface
    {
        try {
            $date = $item->modified() ?? $item->created();
        } catch (\Throwable $e) {
            return null;
        }
        return $date instanceof \DateTimeInterface ? $date : null;
    }

    private function status(int $code): Response
    {
        return $this->respondWithStatus($code);
    }
}
