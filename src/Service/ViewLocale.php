<?php
declare(strict_types=1);

namespace IwacSeo\Service;

use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Representation\SiteRepresentation;
use Omeka\Settings\SiteSettings;

/**
 * Resolves the language of the page being rendered.
 *
 * `lang` and `siteSetting` are view *helpers*, invoked through PhpRenderer's
 * __call() — so `method_exists($view, 'lang')` is ALWAYS false and a naive
 * guard silently forces English. That bug shipped twice (og:locale pinned to
 * en_US on the French site; citation dates reading "May 13, 2025" while the
 * surrounding chrome was French), so the workaround lives here once: resolve
 * the helper through the plugin manager, never through method_exists().
 *
 * Preference order: the active translator locale (which matches the translated
 * chrome), then the site's configured locale, then English.
 */
final class ViewLocale
{
    /** The page language as a BCP-47-ish code ("fr", "en-GB"); never empty. */
    public static function resolve(PhpRenderer $view): string
    {
        try {
            $helpers = $view->getHelperPluginManager();
            if ($helpers->has('lang')) {
                $lang = trim((string) $view->lang());
                if ($lang !== '') {
                    return $lang;
                }
            }
            if ($helpers->has('siteSetting')) {
                $lang = trim((string) ($view->siteSetting('locale') ?? ''));
                if ($lang !== '') {
                    return $lang;
                }
            }
        } catch (\Throwable $e) {
            // fall through to the default
        }
        return 'en';
    }

    /**
     * The page language narrowed to a locale {@see CitationFormatter} knows.
     * IWAC is strictly EN/FR, so anything not French formats in English.
     */
    public static function forCitation(PhpRenderer $view): string
    {
        return self::narrow(self::resolve($view));
    }

    /**
     * A site's own locale setting, else the installation's, narrowed for
     * citations — what that site's translator uses, so a file fetched outside
     * any page (a download, the unAPI RDF) reads in the language of the page
     * it came from.
     */
    public static function forSite(SiteSettings $siteSettings, SettingsGate $settings, SiteRepresentation $site): string
    {
        $locale = $siteSettings->get('locale', null, $site->id());
        if (!is_string($locale) || $locale === '') {
            $locale = $settings->text('locale');
        }
        return self::narrow($locale);
    }

    /** Any locale ("fr", "fr_FR", "en-GB") narrowed to French or English. */
    public static function narrow(string $locale): string
    {
        return str_starts_with(strtolower($locale), 'fr') ? 'fr' : 'en';
    }
}
