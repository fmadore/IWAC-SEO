<?php
declare(strict_types=1);

namespace IwacSeo\Service;

use IwacSeo\Router\IwacIdentifier;
use Laminas\EventManager\EventInterface;
use Laminas\Log\LoggerInterface;
use Omeka\Api\Representation\AbstractResourceEntityRepresentation;
use Omeka\Api\Representation\SitePageRepresentation;
use Omeka\Api\Request;

/**
 * What a save changes for search engines: the sitemap is rebuilt, and the
 * record's URL is queued for IndexNow. The Module attaches it to the API
 * events of items, item sets and pages.
 *
 * The events carry the Doctrine entity in its state of the moment, so the URL
 * a record had is noted before the operation: afterwards an update has given
 * it its new visibility, identifier or slug, and a delete has cleared its id.
 *
 * @phpstan-type AnyEvent EventInterface<object|string|null, array<mixed>|\ArrayAccess<mixed, mixed>|object>
 */
final class ContentChanges
{
    /**
     * The public URL each request's record had before it. Keyed by the request
     * object, so an entry lives exactly as long as its request (batch
     * operations finalize each sub-request separately).
     *
     * @var \WeakMap<Request,string>
     */
    private \WeakMap $urlBefore;

    public function __construct(
        private readonly SettingsGate $settings,
        private readonly SitemapGenerator $sitemap,
        private readonly PingQueue $queue,
        private readonly SiteResolver $sites,
        private readonly IdentifierLookup $identifiers,
        private readonly LoggerInterface $logger,
    ) {
        $this->urlBefore = new \WeakMap();
    }

    /**
     * On api.hydrate.pre, the last point at which an updated entity still
     * holds its stored values.
     *
     * @param AnyEvent $event
     */
    public function beforeUpdate(EventInterface $event): void
    {
        $request = $event->getParam('request');
        $entity = $event->getParam('entity');
        if (
            !$request instanceof Request || $request->getOperation() !== Request::UPDATE
            || !is_object($entity) || !$this->queue->isEnabled()
        ) {
            return;
        }
        $this->note($request, $this->publicUrl($event->getTarget(), $entity));
    }

    /**
     * On api.delete.pre. The ping itself waits for the post-event: a delete
     * that fails pings nothing.
     *
     * @param AnyEvent $event
     */
    public function beforeDelete(EventInterface $event): void
    {
        $request = $event->getParam('request');
        $adapter = $event->getTarget();
        if (
            !$request instanceof Request || !$this->queue->isEnabled()
            || !is_object($adapter) || !method_exists($adapter, 'findEntity')
        ) {
            return;
        }
        try {
            $entity = $adapter->findEntity($request->getId(), $request);
        } catch (\Throwable $e) {
            return;
        }
        $this->note($request, is_object($entity) ? $this->url($adapter, $entity) : null);
    }

    /** @param AnyEvent $event */
    public function afterChange(EventInterface $event): void
    {
        $response = $event->getParam('response');
        $entity = $response ? $response->getContent() : null;
        if (!is_object($entity)) {
            return;
        }
        // Read what the request's pre-event noted, whether or not a ping follows.
        $request = $event->getParam('request');
        $before = null;
        if ($request instanceof Request) {
            $before = $this->urlBefore[$request] ?? null;
            unset($this->urlBefore[$request]);
        }

        $this->invalidateSitemap();
        // The save may have given the record its identifier, or changed it.
        $this->forgetIdentifier($event->getTarget(), $entity);

        if (!$this->queue->isEnabled()) {
            return;
        }
        // The URL the record has now, if public, and the one it had, if that
        // no longer answers: it was deleted, made private, or moved to a new
        // identifier or slug. Engines recrawl it and drop it.
        $after = (string) $event->getName() === 'api.delete.post'
            ? null
            : $this->publicUrl($event->getTarget(), $entity);
        $urls = array_unique(array_filter([$after, $before]));
        if ($urls === []) {
            return;
        }
        try {
            foreach ($urls as $url) {
                $this->queue->push($url);
            }
            $this->queue->dispatchIfDue();
        } catch (\Throwable $error) {
            $this->logger->err('IwacSeo: failed to queue an IndexNow URL.', [
                'url' => implode(' ', $urls),
                'exception' => $error,
            ]);
        }
    }

    /**
     * Invalidate the sitemap cache so a change shows up on the next crawl
     * instead of after the TTL. Any create/update can affect the URL set or a
     * <lastmod> (including a public→private edit), so there is no public check.
     * The sweep of the cached files is debounced per request, so a bulk import
     * pays for it once; the generation stamp is still renewed on every save,
     * which is what keeps a concurrent rebuild from publishing a stale
     * document ({@see Sitemap\XmlCache::clear()}).
     */
    public function invalidateSitemap(): void
    {
        if (!$this->settings->isOn('iwac_seo_sitemap_enabled', true)) {
            return;
        }
        try {
            $this->sitemap->clearCache();
        } catch (\Throwable $e) {
            // never let SEO bookkeeping break a save
        }
    }

    private function note(Request $request, ?string $url): void
    {
        if ($url !== null) {
            $this->urlBefore[$request] = $url;
        }
    }

    /** Drop what the identifier lookup memoised for a saved item or item set. */
    private function forgetIdentifier(mixed $adapter, object $entity): void
    {
        $type = is_object($adapter) && method_exists($adapter, 'getResourceName') ? $adapter->getResourceName() : null;
        if (!in_array($type, [IwacIdentifier::ITEMS, IwacIdentifier::ITEM_SETS], true) || !method_exists($entity, 'getId')) {
            return;
        }
        try {
            $this->identifiers->forget($type, (int) $entity->getId());
        } catch (\Throwable $e) {
            // nothing memoised to drop
        }
    }

    /** The entity's URL, or null while it is private. */
    private function publicUrl(mixed $adapter, object $entity): ?string
    {
        return method_exists($entity, 'isPublic') && !$entity->isPublic() ? null : $this->url($adapter, $entity);
    }

    /**
     * The URL a record is pinged at. Items and item sets are pinged on the
     * default site; a page exists only on its own site, so it is pinged there,
     * and not at all when that site is private.
     */
    private function url(mixed $adapter, object $entity): ?string
    {
        $resource = $this->representation($adapter, $entity);
        if ($resource instanceof SitePageRepresentation) {
            $site = $resource->site();
            return $site->isPublic() ? ResourceUrl::forSite($resource, $site->slug()) : null;
        }
        return $resource !== null ? ResourceUrl::forSite($resource, $this->sites->defaultSlug()) : null;
    }

    /**
     * The API representation of an entity. The api.* events carry the
     * Doctrine entity, which has no siteUrl() — the API manager turns the
     * response into a representation only after the post-events have run —
     * so it is built from the adapter.
     */
    private function representation(mixed $adapter, object $entity): ?object
    {
        if ($entity instanceof AbstractResourceEntityRepresentation || $entity instanceof SitePageRepresentation) {
            return $entity;
        }
        if (!is_object($adapter) || !method_exists($adapter, 'getRepresentation')) {
            return null;
        }
        try {
            return $adapter->getRepresentation($entity);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
