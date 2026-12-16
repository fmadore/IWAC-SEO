<?php
declare(strict_types=1);

namespace IwacSeo\Router;

use IwacSeo\Service\UrlPolicy;
use Laminas\Http\Request as HttpRequest;
use Laminas\Http\Response as HttpResponse;
use Laminas\Mvc\MvcEvent;
use Laminas\Router\RouteMatch;
use Laminas\Router\RouteStackInterface;
use Laminas\Stdlib\RequestInterface;

/**
 * Redirects a public request whose URL is not canonical to its canonical URL,
 * in one 301.
 *
 * The routes mark what they matched liberally, and the two marks are fixed
 * differently:
 *
 * - {@see IdentifierSegment::NON_CANONICAL} is set only by this module's id
 *   routes. The path is rebuilt from the route match through the router, so
 *   a legacy prefix and a numeric id are fixed together:
 *   `/s/afrique_ouest/item/12345?lr_page=2` goes straight to
 *   `/afrique_ouest/item/iwac-article-0000123?lr_page=2`.
 * - {@see SiteRoute::LEGACY_PREFIX} alone can be set under any child of
 *   `site`, other modules' included, and those need not survive a
 *   match-then-assemble round trip (Regex and Wildcard routes, optional
 *   segments, a default action spelled out, parameters that are not in the
 *   path). So the `/s` segment is cut out of the request path as it arrived,
 *   right after the router's base URL, and everything else is kept byte for
 *   byte: `/s/afrique_ouest/item/browse` becomes `/afrique_ouest/item/browse`.
 *
 * The query string is kept byte for byte in both cases.
 *
 * GET and HEAD only: any other method is served at the old URL, as it was.
 * Only site routes carry the marks, so admin, the API and the module's
 * host-root routes are never redirected.
 */
final class CanonicalRedirect
{
    /** Route-match parameters that are flags of this module, never route parameters. */
    public const FLAGS = [SiteRoute::LEGACY_PREFIX, IdentifierSegment::NON_CANONICAL];

    /** Laminas' ModuleRouteListener keys (the constants live on two different classes across releases). */
    private const ORIGINAL_CONTROLLER = '__CONTROLLER__';
    private const MODULE_NAMESPACE = '__NAMESPACE__';

    public static function isMarked(RouteMatch $match): bool
    {
        foreach (self::FLAGS as $flag) {
            if ($match->getParam($flag)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The canonical path and query for a request that needs a redirect, or
     * null when it needs none.
     *
     * @template TRoute of \Laminas\Router\RouteInterface
     * @param RouteStackInterface<TRoute> $router
     */
    public static function target(RequestInterface $request, RouteMatch $match, RouteStackInterface $router): ?string
    {
        if (
            !$request instanceof HttpRequest
            || !in_array(strtoupper($request->getMethod()), [HttpRequest::METHOD_GET, HttpRequest::METHOD_HEAD], true)
            || !$match->getParam('__SITE__')
            || !self::isMarked($match)
        ) {
            return null;
        }
        $current = (string) $request->getUri()->getPath();
        $path = $match->getParam(IdentifierSegment::NON_CANONICAL)
            ? self::assembled($match, $router)
            : self::withoutLegacyPrefix($current, $router);
        if ($path === null || $path === '' || $path === $current) {
            return null;
        }
        $query = (string) $request->getUri()->getQuery();
        return $path . ($query !== '' ? '?' . $query : '');
    }

    /**
     * The URL the router builds for this match: only for this module's id
     * routes, whose match and assemble are written to agree.
     *
     * @template TRoute of \Laminas\Router\RouteInterface
     * @param RouteStackInterface<TRoute> $router
     */
    private static function assembled(RouteMatch $match, RouteStackInterface $router): ?string
    {
        $name = $match->getMatchedRouteName();
        if (!is_string($name) || $name === '') {
            return null;
        }
        try {
            $path = $router->assemble(self::params($match), ['name' => $name]);
        } catch (\Throwable $e) {
            return null;
        }
        return is_string($path) ? $path : null;
    }

    /**
     * $path with the `/s` segment that follows the base URL removed, nothing
     * else touched; null when the path does not start that way.
     *
     * @template TRoute of \Laminas\Router\RouteInterface
     * @param RouteStackInterface<TRoute> $router
     */
    private static function withoutLegacyPrefix(string $path, RouteStackInterface $router): ?string
    {
        $base = method_exists($router, 'getBaseUrl') ? rtrim((string) $router->getBaseUrl(), '/') : '';
        $prefix = $base . '/s/';
        if (!str_starts_with($path, $prefix)) {
            return null;
        }
        return $base . substr($path, strlen($base) + 2);
    }

    /**
     * The parameters to assemble a route match with: as the url() helper
     * reuses them — the controller as matched, not as ModuleRouteListener
     * prefixed it — without this module's flags.
     *
     * @return array<string,mixed>
     */
    public static function params(RouteMatch $match): array
    {
        $params = $match->getParams();
        if (isset($params[self::ORIGINAL_CONTROLLER])) {
            $params['controller'] = $params[self::ORIGINAL_CONTROLLER];
            unset($params[self::ORIGINAL_CONTROLLER]);
        }
        unset($params[self::MODULE_NAMESPACE]);
        foreach (self::FLAGS as $flag) {
            unset($params[$flag]);
        }
        return $params;
    }

    /** The MVC route listener: a 301 response, or null to let the request through. */
    public static function onRoute(MvcEvent $event): ?HttpResponse
    {
        $match = $event->getRouteMatch();
        $router = $event->getRouter();
        $request = $event->getRequest();
        if (!$match instanceof RouteMatch || !$router instanceof RouteStackInterface) {
            return null;
        }
        $target = self::target($request, $match, $router);
        if ($target === null) {
            return null;
        }
        $response = $event->getResponse();
        if (!$response instanceof HttpResponse) {
            $response = new HttpResponse();
        }
        $location = UrlPolicy::publicOrigin() !== null ? UrlPolicy::publicUrl($target) : $target;
        $response->setStatusCode(301);
        $response->getHeaders()->addHeaderLine('Location', $location);
        $response->setContent('');
        $event->setResponse($response);
        return $response;
    }
}
