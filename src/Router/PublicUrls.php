<?php
declare(strict_types=1);

namespace IwacSeo\Router;

/**
 * The public URL policy the routes apply: which sites drop the `/s/` prefix,
 * and whether item and item-set pages are addressed by IWAC identifier.
 *
 * Static because Laminas builds routes through the route plugin manager,
 * which hands a route its options and nothing else: no service can be
 * injected into one. The module sets the policy in onBootstrap from the
 * merged config (`iwac_seo.urls`), which every web request, Omeka job and
 * module CLI script runs, since they all go through Application::init().
 * Unconfigured — a unit test, a script that builds a router by hand — the
 * policy is empty and the routes behave exactly like core's.
 *
 * `iwac_seo.urls` is the only source: nothing copies it into route options,
 * so what this class reports is what the routes do.
 */
final class PublicUrls
{
    /** @var list<string> */
    private static array $bareSlugs = [];

    private static bool $identifierUrls = false;

    private static ?IdentifierResolverInterface $resolver = null;

    /** @param list<string> $bareSlugs */
    public static function configure(array $bareSlugs, bool $identifierUrls, ?IdentifierResolverInterface $resolver): void
    {
        self::$bareSlugs = self::cleanSlugs($bareSlugs);
        self::$identifierUrls = $identifierUrls;
        self::$resolver = $resolver;
    }

    /** @param array<mixed> $config the merged application config */
    public static function configureFromConfig(array $config, ?IdentifierResolverInterface $resolver): void
    {
        $settings = self::settings($config);
        self::configure($settings['bare_slugs'], $settings['identifier_urls'], $resolver);
    }

    /** Back to core's behaviour. */
    public static function reset(): void
    {
        self::configure([], false, null);
    }

    /**
     * The `iwac_seo.urls` block of a merged config, normalised. Absent keys
     * mean off: a config without the block behaves like core.
     *
     * @param array<mixed> $config
     * @return array{bare_slugs:list<string>,identifier_urls:bool}
     */
    public static function settings(array $config): array
    {
        $urls = $config['iwac_seo']['urls'] ?? [];
        $urls = is_array($urls) ? $urls : [];
        $slugs = $urls['bare_slugs'] ?? [];
        return [
            'bare_slugs'      => self::cleanSlugs(is_array($slugs) ? $slugs : []),
            'identifier_urls' => (bool) ($urls['identifier_urls'] ?? false),
        ];
    }

    /** @return list<string> */
    public static function bareSlugs(): array
    {
        return self::$bareSlugs;
    }

    public static function isBare(string $slug): bool
    {
        return in_array($slug, self::$bareSlugs, true);
    }

    /** The resolver when identifier URLs are on, else null. */
    public static function resolver(): ?IdentifierResolverInterface
    {
        return self::$identifierUrls ? self::$resolver : null;
    }

    public static function identifierUrlsActive(): bool
    {
        return self::resolver() !== null;
    }

    /**
     * What a record's URL carries in its id position: its identifier when
     * identifier URLs are on and it owns one, else its numeric id. The one
     * rule the routes assemble by and the sitemap writes paths by.
     */
    public static function resourceKey(string $resourceType, int $id): string
    {
        return self::resolver()?->identifierFor($resourceType, $id) ?? (string) $id;
    }

    /** @param int[] $ids */
    public static function prefetch(string $resourceType, array $ids): void
    {
        if ($ids !== []) {
            self::resolver()?->prefetch($resourceType, $ids);
        }
    }

    /** Changes whenever the policy changes, for caches of built URLs. */
    public static function fingerprint(): string
    {
        return implode(',', self::$bareSlugs) . '|' . (self::identifierUrlsActive() ? 'id' : 'num');
    }

    /**
     * Rewrite every root-relative `/s/<slug>` in $text to `/<slug>` for each
     * slug in $bareSlugs — for configured paths and prose (robots rules, the
     * llms.txt guide) written in core's form, so they stay right under either
     * setting. Only a `/s/` at the start of a path is touched.
     *
     * @param list<string> $bareSlugs
     */
    public static function withoutLegacyPrefix(string $text, array $bareSlugs): string
    {
        $slugs = self::cleanSlugs($bareSlugs);
        if ($slugs === []) {
            return $text;
        }
        $alternatives = implode('|', array_map(static fn (string $slug): string => preg_quote($slug, '#'), $slugs));
        return (string) preg_replace('#(?<![\w/.:-])/s/(' . $alternatives . ')(?=[/?\#]|$|[\s)])#m', '/$1', $text);
    }

    /**
     * @param array<mixed> $slugs
     * @return list<string>
     */
    private static function cleanSlugs(array $slugs): array
    {
        $out = [];
        foreach ($slugs as $slug) {
            if (is_string($slug) && preg_match('/^[a-zA-Z0-9_-]+$/D', $slug) === 1) {
                $out[$slug] = $slug;
            }
        }
        return array_values($out);
    }
}
