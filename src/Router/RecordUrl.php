<?php
declare(strict_types=1);

namespace IwacSeo\Router;

/**
 * Reads an item page URL someone hands back to the module (the unAPI id),
 * in every form the routes serve: `/s/<slug>/item/…` and the bare
 * `/<slug>/item/…`, with a numeric id or an IWAC identifier in any case.
 */
final class RecordUrl
{
    private const PATTERN = '~/(?:s/)?([^/?#]+)/item/(\d+|' . IwacIdentifier::ROUTE_CONSTRAINT . ')(?=[/?#]|$)~';

    /**
     * The item id and the site slug an item page URL names, or null when it
     * names no item. An identifier resolves only while identifier URLs are
     * on, as the routes resolve it.
     *
     * @return array{id:int,site:string}|null
     */
    public static function item(string $url): ?array
    {
        $path = parse_url($url, PHP_URL_PATH);
        if (!is_string($path) || preg_match(self::PATTERN, $path, $m) !== 1) {
            return null;
        }
        $site = rawurldecode($m[1]);
        if (ctype_digit($m[2])) {
            return ['id' => (int) $m[2], 'site' => $site];
        }
        $identifier = strtolower($m[2]);
        $id = IwacIdentifier::isValid(IwacIdentifier::ITEMS, $identifier)
            ? PublicUrls::resolver()?->idFor(IwacIdentifier::ITEMS, $identifier)
            : null;
        return $id !== null ? ['id' => $id, 'site' => $site] : null;
    }
}
