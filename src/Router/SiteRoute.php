<?php
declare(strict_types=1);

namespace IwacSeo\Router;

use Laminas\Router\Http\RouteMatch;
use Laminas\Stdlib\RequestInterface as Request;

/**
 * Core's `site` route (`/s/:site-slug`), plus a bare `/<slug>` for the sites
 * listed in `iwac_seo.urls.bare_slugs`.
 *
 * Match liberally: `/s/<slug>` always matches as core's Segment does, and
 * `/<slug>` matches too when the slug is listed. Assemble canonically: a
 * listed slug assembles bare, any other as `/s/<slug>`. A request that used
 * `/s/` for a listed slug is marked {@see self::LEGACY_PREFIX}, which the
 * redirect listener answers with a 301 to the bare form.
 *
 * Only the prefix changes: the defaults (`__NAMESPACE__`, `__SITE__`,
 * controller, action) and every child route, core's and other modules', are
 * the Part route's and stay as configured. With no bare slugs this is core's
 * Segment.
 */
final class SiteRoute extends WrappedSegment
{
    /** Route-match flag: the request reached a bare-slug site through `/s/`. */
    public const LEGACY_PREFIX = '__IWACSEO_LEGACY_PREFIX__';

    private const SLUG = 'site-slug';

    public function match(Request $request, $pathOffset = null, array $options = []): ?RouteMatch
    {
        $match = $this->matchSegment($request, $pathOffset, $options);
        if ($match !== null) {
            if (PublicUrls::isBare((string) $match->getParam(self::SLUG))) {
                $match->setParam(self::LEGACY_PREFIX, true);
            }
            return $match;
        }

        $slugs = PublicUrls::bareSlugs();
        if ($slugs === [] || !method_exists($request, 'getUri')) {
            return null;
        }
        $path = (string) $request->getUri()->getPath();
        $alternatives = implode('|', array_map(static fn (string $slug): string => preg_quote($slug, '#'), $slugs));
        $matched = $pathOffset !== null
            ? preg_match('#\G/(' . $alternatives . ')(?=/|$)#D', $path, $parts, 0, (int) $pathOffset)
            : preg_match('#^/(' . $alternatives . ')$#D', $path, $parts);
        if ($matched !== 1) {
            return null;
        }
        return new RouteMatch(array_merge($this->defaults, [self::SLUG => $parts[1]]), strlen($parts[0]));
    }

    public function assemble(array $params = [], array $options = []): string
    {
        $slug = $params[self::SLUG] ?? $this->defaults[self::SLUG] ?? null;
        if (is_string($slug) && PublicUrls::isBare($slug)) {
            return $this->assembledAs('/' . $slug, [self::SLUG]);
        }
        return $this->assembleSegment($params, $options);
    }
}
