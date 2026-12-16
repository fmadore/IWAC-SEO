<?php
declare(strict_types=1);

namespace IwacSeo\Service;

/**
 * The robots.txt body: the module's fixed exclusions plus the instance's
 * crawl-control rules from `iwac_seo.robots`.
 *
 * The instance rules exist for query variants. Google's guidance on faceted
 * navigation is to disallow filter URLs that need not be indexed rather than
 * rely on noindex, because a noindex can only be read by crawling the page —
 * it spends the crawl budget it was meant to save. The pages themselves keep
 * their noindex for any crawler that ignores robots.txt, and the records they
 * list are reached through the sitemap.
 *
 * Rules are written in core's form, starting `/s/` + `*` + `/`. For each site
 * served without the prefix (`iwac_seo.urls.bare_slugs`) such a rule is
 * repeated as `/<slug>/…`, so the bare paths are covered as the prefixed ones
 * are. The prefixed rules stay: they still cover any site that keeps the
 * prefix, and a legacy URL they block is only a query variant that redirects.
 *
 * {@see allows()} answers "may a crawler fetch this path?" with Google's
 * precedence, so tests can prove that landing pages, pagination and every
 * sitemap URL stay crawlable under whatever the configuration says.
 */
final class RobotsTxt
{
    /** Never useful to a crawler, whatever the instance. */
    private const CORE_DISALLOW = ['/admin/', '/login', '/logout', '/maintenance'];

    /** @var string[] */
    private readonly array $disallow;

    /** @var string[] */
    private readonly array $allow;

    /**
     * @param array<mixed> $disallow path patterns (`*` = any characters, `$` = end)
     * @param array<mixed> $allow    exceptions to $disallow, e.g. clean pagination
     * @param list<string> $bareSlugs sites served at /<slug>/ rather than /s/<slug>/
     */
    public function __construct(array $disallow = [], array $allow = [], array $bareSlugs = [])
    {
        $this->disallow = array_values(array_unique(array_merge(
            self::CORE_DISALLOW,
            self::withBarePaths(self::clean($disallow), $bareSlugs)
        )));
        $this->allow = self::withBarePaths(self::clean($allow), $bareSlugs);
    }

    /**
     * Each pattern under any site's `/s/` prefix, followed by its `/<slug>/…`
     * twin per bare slug.
     *
     * @param string[] $patterns
     * @param list<string> $bareSlugs
     * @return string[]
     */
    private static function withBarePaths(array $patterns, array $bareSlugs): array
    {
        $out = [];
        foreach ($patterns as $pattern) {
            $out[$pattern] = $pattern;
            if (!str_starts_with($pattern, '/s/*/')) {
                continue;
            }
            foreach ($bareSlugs as $slug) {
                if (is_string($slug) && preg_match('/^[a-zA-Z0-9_-]+$/D', $slug) === 1) {
                    $bare = '/' . $slug . substr($pattern, 4);
                    $out[$bare] = $bare;
                }
            }
        }
        return array_values($out);
    }

    public function render(?string $sitemapUrl): string
    {
        // Allow lines first: Google and Bing pick the longest match wherever
        // it sits, but first-match parsers still exist.
        $lines = ['User-agent: *'];
        foreach ($this->allow as $path) {
            $lines[] = 'Allow: ' . $path;
        }
        foreach ($this->disallow as $path) {
            $lines[] = 'Disallow: ' . $path;
        }
        if ($sitemapUrl !== null && $sitemapUrl !== '') {
            $lines[] = '';
            $lines[] = 'Sitemap: ' . $sitemapUrl;
        }
        return implode("\n", $lines) . "\n";
    }

    /**
     * Whether a crawler may fetch $path (path plus query), by Google's rule:
     * the longest matching pattern wins, and Allow wins a tie.
     */
    public function allows(string $path): bool
    {
        $allow = self::longestMatch($this->allow, $path);
        $disallow = self::longestMatch($this->disallow, $path);
        return $disallow === -1 || $allow >= $disallow;
    }

    /** @param string[] $patterns */
    private static function longestMatch(array $patterns, string $path): int
    {
        $longest = -1;
        foreach ($patterns as $pattern) {
            $anchored = str_ends_with($pattern, '$');
            $regex = '#^' . str_replace('\*', '.*', preg_quote(rtrim($pattern, '$'), '#')) . ($anchored ? '$' : '') . '#';
            if (preg_match($regex, $path) === 1) {
                $longest = max($longest, strlen($pattern));
            }
        }
        return $longest;
    }

    /**
     * Rooted path patterns only, one per line: a stray newline in config must
     * not be able to open a directive of its own.
     *
     * @param array<mixed> $paths
     * @return string[]
     */
    private static function clean(array $paths): array
    {
        $out = [];
        foreach ($paths as $path) {
            if (!is_string($path)) {
                continue;
            }
            $path = trim($path);
            if ($path !== '' && $path[0] === '/' && !preg_match('/[\s#]/', $path)) {
                $out[$path] = $path;
            }
        }
        return array_values($out);
    }
}
