<?php
declare(strict_types=1);

namespace IwacSeo\Service;

/** One policy for tracking parameters, pagination and filter variants. */
final class UrlPolicy
{
    private const ORIGIN_ENV = 'IWAC_SEO_PUBLIC_ORIGIN';

    /** @var array<string,?string> validated origin per raw environment value */
    private static array $origins = [];

    /**
     * Click identifiers that networks, mailers and analytics append to a link.
     * They change nothing on the page, so its canonical leaves them out.
     */
    private const TRACKING = [
        'gclid', 'gclsrc', 'dclid', 'gbraid', 'wbraid', 'gad_source', 'gad_campaignid', 'srsltid', // Google
        'fbclid', 'igsh', 'igshid', 'msclkid', 'twclid', 'ttclid', 'li_fat_id', 'yclid', 'ysclid',
        'mc_cid', 'mc_eid', 'mkt_tok', '_hsenc', '_hsmi', // Mailchimp, Marketo, HubSpot
        '_ga', '_gl',
    ];

    /** Families of them: Google Analytics, Matomo (new and old names). */
    private const TRACKING_PREFIXES = ['utm_', 'mtm_', 'pk_'];

    /** $url without its fragment, tracking parameters and `page=1`; the rest sorted by name. */
    public static function canonical(string $url): string
    {
        $url = explode('#', $url, 2)[0];
        $query = parse_url($url, PHP_URL_QUERY);
        if (!is_string($query)) {
            return $url;
        }
        $kept = array_filter(
            self::pairs($query),
            static fn (array $pair): bool => !self::isTracking($pair[0]) && $pair !== ['page', '1']
        );
        // Stable, so a repeated name keeps its values in order.
        usort($kept, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $query = implode('&', array_map(
            static fn (array $pair): string => rawurlencode($pair[0]) . '=' . rawurlencode($pair[1]),
            $kept
        ));
        return Text::withoutQuery($url) . ($query !== '' ? '?' . $query : '');
    }

    /** Whether the page is a filtered or sorted variant: anything but a page number is. */
    public static function isFiltered(string $url): bool
    {
        foreach (self::pairs((string) parse_url(self::canonical($url), PHP_URL_QUERY)) as [$name, $value]) {
            if ($name !== 'page' || !ctype_digit($value)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The query's parameters as the URL names them. Not parse_str(), which
     * renames them to be PHP variables (IwacSearch's `f.country` came back as
     * `f_country`, a parameter nothing reads) and drops all but the last of a
     * repeated name.
     *
     * @return list<array{string,string}> decoded [name, value] pairs, in order
     */
    private static function pairs(string $query): array
    {
        $pairs = [];
        foreach (explode('&', $query) as $part) {
            $pair = explode('=', $part, 2);
            $name = urldecode($pair[0]);
            if ($name !== '') {
                $pairs[] = [$name, urldecode($pair[1] ?? '')];
            }
        }
        return $pairs;
    }

    private static function isTracking(string $name): bool
    {
        $name = strtolower($name);
        if (in_array($name, self::TRACKING, true)) {
            return true;
        }
        foreach (self::TRACKING_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether $url names this deployment: the host the request arrived on, or
     * the pinned public origin's host. Behind a proxy that rewrites Host the
     * two differ, and the page's own canonical carries the public one.
     */
    public static function isOwnHost(string $url, ?string $requestHost): bool
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return false;
        }
        foreach ([$requestHost, parse_url((string) self::publicOrigin(), PHP_URL_HOST)] as $own) {
            if (is_string($own) && strcasecmp($host, $own) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * The pinned public origin ("https://islam.zmo.de"), or null when none is
     * set or the one set is not an HTTP(S) origin without a path.
     *
     * Validated once per value. A malformed value is logged and ignored rather
     * than thrown: this runs inside every page render, where an exception would
     * take the whole public site down over an SEO setting. The dashboard and
     * the cron script report it instead ({@see originError()}).
     */
    public static function publicOrigin(): ?string
    {
        $raw = (string) getenv(self::ORIGIN_ENV);
        if (!array_key_exists($raw, self::$origins)) {
            $origin = rtrim(trim($raw), '/');
            $valid = $origin !== '' && MetadataValue::url($origin) !== null
                && SiteResolver::hostFromUrl($origin) === $origin;
            if ($origin !== '' && !$valid) {
                error_log('IwacSeo: ignoring ' . self::ORIGIN_ENV . ', which must be an HTTP(S) origin without a path.');
            }
            self::$origins[$raw] = $valid ? $origin : null;
        }
        return self::$origins[$raw];
    }

    /** Why the configured public origin is being ignored, or null when it is usable or unset. */
    public static function originError(): ?string
    {
        return trim((string) getenv(self::ORIGIN_ENV)) !== '' && self::publicOrigin() === null
            ? self::ORIGIN_ENV . ' must be an HTTP(S) origin without a path, such as https://islam.zmo.de.'
            : null;
    }

    /** Pin the deployment's public origin independently of request Host headers. */
    public static function publicUrl(string $url): string
    {
        $origin = self::publicOrigin();
        if ($origin === null) {
            return $url;
        }
        $parts = parse_url($url);
        return $origin . ($parts['path'] ?? '/')
            . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    /**
     * Pin a URL Omeka built for a file, media or asset. With no
     * file_store.local.base_uri, Omeka's LocalFactory builds those from the
     * request's own scheme and Host, so behind a proxy they name the backend.
     * A root-relative URL, or one on the host the request arrived on, moves to
     * the public origin. So does one already on the public host, for its
     * scheme: Omeka S 4.3 builds them from its own "server URL" setting, which
     * an upgrade behind a TLS proxy can record as http. Any other host (a CDN,
     * a remote file store) is kept.
     */
    public static function publicFileUrl(string $url): string
    {
        if ($url === '' || self::publicOrigin() === null) {
            return $url;
        }
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            return self::publicUrl($url);
        }
        return self::isOwnHost($url, self::requestHost()) ? self::publicUrl($url) : $url;
    }

    /** The host the request arrived on, as Laminas's ServerUrl reads it; null outside a web request. */
    private static function requestHost(): ?string
    {
        $raw = $_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? null;
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $host = parse_url('http://' . $raw, PHP_URL_HOST);
        return is_string($host) && $host !== '' ? $host : null;
    }
}
