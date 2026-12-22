<?php
declare(strict_types=1);

namespace IwacSeo\Controller\Admin;

use IwacSeo\Controller\Concern\HttpMessages;
use IwacSeo\Form\PageSeoForm;
use IwacSeo\Router\PublicUrls;
use IwacSeo\Service\CitationData;
use IwacSeo\Service\CitationDiagnostics;
use IwacSeo\Service\CitationFormatter;
use IwacSeo\Service\Hreflang;
use IwacSeo\Service\IdentifierLookup;
use IwacSeo\Service\IndexNowKey;
use IwacSeo\Service\PageSeoInput;
use IwacSeo\Service\PageSeoStore;
use IwacSeo\Service\PingRepository;
use IwacSeo\Service\ResourceUrl;
use IwacSeo\Service\SettingsGate;
use IwacSeo\Service\SitemapGenerator;
use IwacSeo\Service\SiteResolver;
use IwacSeo\Service\UrlPolicy;
use Laminas\Form\Form;
use Laminas\Http\Response;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\ViewModel;
use Omeka\Api\Exception\NotFoundException;
use Omeka\Api\Exception\PermissionDeniedException;
use Omeka\Api\Manager as ApiManager;
use Omeka\Api\Representation\SiteRepresentation;
use Omeka\Form\ConfirmForm;

/**
 * Admin → SEO. A status dashboard (what is configured, sitemap URLs + counts,
 * regenerate button) and a table for the manual per-static-page SEO overrides.
 */
class SeoController extends AbstractActionController
{
    use HttpMessages;

    public function __construct(
        private readonly SitemapGenerator $generator,
        private readonly PageSeoStore $pageSeoStore,
        private readonly ApiManager $api,
        private readonly SettingsGate $settings,
        private readonly SiteResolver $siteResolver,
        private readonly Hreflang $hreflang,
        private readonly CitationData $citationData,
        private readonly CitationFormatter $citationFormatter,
        private readonly PingRepository $pingRepository,
        /** @var string[] iwac_seo.citation.page.authors */
        private readonly array $defaultPageAuthors = [],
        private readonly ?IdentifierLookup $identifiers = null,
    ) {
    }

    public function dashboardAction(): ViewModel
    {
        $site = $this->resolveSite();
        $hostUrl = $site ? $this->hostUrl($site) : '';
        $indexNowKey = $this->settings->text('iwac_seo_indexnow_key');
        $preview = $previewItem = null;
        $previewId = max(0, (int) $this->params()->fromQuery('item_id', 0));
        if ($previewId > 0 && $site !== null) {
            try {
                $previewItem = $this->api->read('items', $previewId)->getContent();
                $preview = $this->citationPreview($previewItem, $site);
            } catch (NotFoundException | PermissionDeniedException $error) {
                $this->messenger()->addError(sprintf(
                    $this->translate('No item has the ID %d, or you are not allowed to view it.'), // @translate
                    $previewId
                ));
            }
        }
        $view = new ViewModel([
            'site'           => $site,
            'citationPreview' => $preview,
            'previewId'      => $previewId,
            'previewItem'    => $previewItem,
            'originError'    => UrlPolicy::originError(),
            'queueCounts' => $this->pingRepository->counts(),
            'gscConfigured'  => $this->settings->text('iwac_seo_gsc_verification') !== '',
            'jsonLdEnabled'  => $this->settings->isOn('iwac_seo_jsonld_enabled', true),
            'citationEnabled' => $this->settings->isOn('iwac_seo_citation_meta', true),
            'unapiEnabled'   => $this->settings->isOn('iwac_seo_unapi', true),
            'noindexBrowse'  => $this->settings->isOn('iwac_seo_noindex_browse'),
            'sitemapEnabled' => $this->settings->isOn('iwac_seo_sitemap_enabled', true),
            'noindexSite'    => $this->settings->isOn('iwac_seo_noindex_site'),
            'pingEnabled'    => $this->settings->isOn('iwac_seo_ping_enabled'),
            'indexNowKey'    => $indexNowKey,
            // The /{key}.txt route only matches a hex key; a non-hex key can
            // never be served, so IndexNow verification would fail silently.
            'indexNowKeyValid' => $indexNowKey === '' || IndexNowKey::isValid($indexNowKey),
            'sitemapUrl'     => $hostUrl ? $hostUrl . '/sitemap.xml' : '',
            'robotsUrl'      => $hostUrl ? $hostUrl . '/robots.txt' : '',
            'counts'         => $site ? $this->generator->counts($site->id()) : ['items' => 0, 'itemSets' => 0, 'pages' => 0],
            'hreflangEnabled' => $this->hreflang->isEnabled(),
            'hreflangCoverage' => $this->hreflangCoverage(),
            'identifierUrls' => PublicUrls::identifierUrlsActive(),
            'identifierReport' => $this->identifierReport(),
            'clearForm'      => $this->button('admin/iwac-seo/regenerate', 'Clear the sitemap cache'), // @translate
            'retryForm'      => $this->button('admin/iwac-seo/retry', 'Send the failed URLs again'), // @translate
        ]);
        return $view->setTemplate('iwac-seo/admin/seo/dashboard');
    }

    /**
     * The two ways a public page can be wrong about its translations, so drift
     * surfaces as soon as a page is added, renamed or unpublished.
     *
     * `unpaired` — no `page_pairs` row, so no alternate is emitted. Correct for
     * a page that genuinely has no translation; a gap once one exists.
     *
     * `broken` — a row exists, but the counterpart it names is not a public
     * page, so the alternate points at a 404. Worse for search engines than
     * emitting none, and invisible to a per-site check: the stale row is what
     * marks the page it breaks as covered.
     *
     * Both sites' pages are therefore loaded before either is judged — whether
     * a counterpart resolves is a question about the *other* site.
     *
     * @return array{
     *     unpaired:array<int,array{site:SiteRepresentation,lang:string,pages:\Omeka\Api\Representation\SitePageRepresentation[]}>,
     *     broken:array<int,array{site:SiteRepresentation,page:\Omeka\Api\Representation\SitePageRepresentation,targetSite:string,targetSlug:string}>
     * }
     */
    private function hreflangCoverage(): array
    {
        if (!$this->hreflang->isEnabled()) {
            return ['unpaired' => [], 'broken' => []];
        }

        /** @var array<string,array{site:SiteRepresentation,lang:string,pages:array<string,\Omeka\Api\Representation\SitePageRepresentation>}> */
        $loaded = [];
        foreach ($this->hreflang->sites() as $slug => $lang) {
            $slug = (string) $slug;
            try {
                $sites = $this->api->search('sites', ['slug' => $slug])->getContent();
                $site = $sites[0] ?? null;
                if (!$site instanceof SiteRepresentation) {
                    continue;
                }
                $pages = $this->api->search('site_pages', ['site_id' => $site->id()])->getContent();
            } catch (\Throwable $e) {
                continue;
            }
            $public = [];
            foreach ($pages as $page) {
                if ($page->isPublic()) {
                    $public[(string) $page->slug()] = $page;
                }
            }
            $loaded[$slug] = ['site' => $site, 'lang' => (string) $lang, 'pages' => $public];
        }

        $unpaired = [];
        $broken = [];
        foreach ($loaded as $slug => $info) {
            $missing = [];
            foreach ($info['pages'] as $pageSlug => $page) {
                // Both cast: array keys narrow a numeric slug to int, and
                // strict_types would make that a TypeError, not a coercion.
                $partners = $this->hreflang->partnersFor((string) $slug, (string) $pageSlug);
                if ($partners === []) {
                    $missing[] = $page;
                    continue;
                }
                foreach ($partners as $targetSite => $targetSlug) {
                    // A site whose pages could not be loaded cannot be judged;
                    // reporting its counterparts as broken would be a guess.
                    if (!isset($loaded[$targetSite])) {
                        continue;
                    }
                    if (!isset($loaded[$targetSite]['pages'][$targetSlug])) {
                        $broken[] = [
                            'site'       => $info['site'],
                            'page'       => $page,
                            'targetSite' => (string) $targetSite,
                            'targetSlug' => $targetSlug,
                        ];
                    }
                }
            }
            if ($missing) {
                $unpaired[] = ['site' => $info['site'], 'lang' => $info['lang'], 'pages' => $missing];
            }
        }
        return ['unpaired' => $unpaired, 'broken' => $broken];
    }

    /**
     * The uniqueness guard for identifier URLs: identifiers carried by more
     * than one record (only the lowest id gets the identifier URL; the others
     * stay numeric until renumbered), and how many public records have none.
     * Null when the database cannot be read, so the dashboard still renders.
     *
     * @return array{shared:array<string,list<array{id:int,type:string}>>,missing:array{items:int,item_sets:int}}|null
     */
    private function identifierReport(): ?array
    {
        if ($this->identifiers === null) {
            return null;
        }
        try {
            return [
                'shared'  => $this->identifiers->sharedIdentifiers(),
                'missing' => $this->identifiers->publicWithoutIdentifier(),
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function regenerateAction(): Response
    {
        if ($this->confirmed()) {
            $this->generator->clearCache();
            $this->messenger()->addSuccess('Sitemap cache cleared — it will be rebuilt on the next request.'); // @translate
        }
        return $this->redirect()->toRoute('admin/iwac-seo');
    }

    /** Queue every failed IndexNow URL again, as scripts/drain-indexnow.php --retry-failed does. */
    public function retryAction(): Response
    {
        if ($this->confirmed()) {
            $this->pingRepository->retryFailed();
            $this->messenger()->addSuccess('The failed URLs are queued again: the next IndexNow run sends them.'); // @translate
        }
        return $this->redirect()->toRoute('admin/iwac-seo');
    }

    /**
     * A one-button form posting to $route, with Omeka's CSRF token.
     *
     * @return Form<array<string,mixed>>
     */
    private function button(string $route, string $label): Form
    {
        $form = $this->getForm(ConfirmForm::class);
        $form->get('submit')->setAttribute('value', $label);
        $form->setAttribute('action', $this->url()->fromRoute($route));
        return $form;
    }

    /** Whether this is a dashboard button's POST with a valid token. */
    private function confirmed(): bool
    {
        if (!$this->httpRequest()->isPost()) {
            return false;
        }
        $form = $this->getForm(ConfirmForm::class);
        $form->setData($this->params()->fromPost());
        if (!$form->isValid()) {
            $this->messenger()->addError('This page had been open for too long, so nothing was done. Try again.'); // @translate
            return false;
        }
        return true;
    }

    public function pagesAction(): ViewModel|Response
    {
        // IWAC is bilingual: the same collection is two Omeka sites
        // (afrique_ouest/fr, westafrica/en), each with its own static pages and
        // its own per-site overrides. Let the editor pick which site to edit —
        // POST (the save) carries the site, then ?site_id=, then the default.
        $sites = $this->api->search('sites')->getContent();
        if (!$sites) {
            $this->messenger()->addError('No site found.'); // @translate
            return $this->redirect()->toRoute('admin/iwac-seo');
        }
        $requestedId = (int) ($this->params()->fromPost('site_id')
            ?: $this->params()->fromQuery('site_id', 0));
        $site = $this->siteById($sites, $requestedId) ?? $this->resolveSite() ?? $sites[0];

        $this->pageSeoStore->setSite($site->id());
        $form = $this->getForm(PageSeoForm::class);
        $pages = $this->api->search('site_pages', ['site_id' => $site->id()])->getContent();
        $overrides = $this->pageSeoStore->all();

        if ($this->httpRequest()->isPost()) {
            $titles = [];
            foreach ($pages as $page) {
                $titles[(int) $page->id()] = (string) $page->title();
            }
            $input = PageSeoInput::fromPost($this->params()->fromPost('pages'), array_keys($titles), $overrides);
            $error = $this->savePages($form, $input, $titles);
            if ($error === null) {
                $this->messenger()->addSuccess('Static-page SEO saved.'); // @translate
                return $this->redirect()->toRoute('admin/iwac-seo/pages', [], ['query' => ['site_id' => $site->id()]]);
            }
            // Not saved: show the form again with everything the editor typed,
            // and a fresh token and revision, so that saving again works.
            $this->messenger()->addError($error);
            $overrides = $input->overrides;
        }

        $view = new ViewModel([
            'site'      => $site,
            'sites'     => $sites,
            'pages'     => $pages,
            'overrides' => $overrides,
            'defaultAuthors' => $this->defaultAuthors(),
            'defaultDescription' => $this->settings->text('iwac_seo_default_description'),
            'form'      => $form,
            'revision'  => $this->pageSeoStore->revision(),
        ]);
        return $view->setTemplate('iwac-seo/admin/seo/pages');
    }

    /**
     * Store the submitted overrides, or say why they were not.
     *
     * @param Form<array<string,mixed>> $form
     * @param array<int,string> $titles page id => title
     */
    private function savePages(Form $form, PageSeoInput $input, array $titles): ?string
    {
        $names = static fn (array $ids): string => implode(', ', array_map(
            static fn (int $id): string => $titles[$id] ?? '#' . $id,
            $ids
        ));
        $form->setData($this->params()->fromPost());
        if (!$form->isValid()) {
            return $this->translate('This page had been open for too long, so nothing was saved. Your changes are still below: save them again.'); // @translate
        }
        if ($input->invalidDates !== []) {
            return sprintf(
                $this->translate('Nothing was saved yet. A citation date must be YYYY, YYYY-MM or YYYY-MM-DD: correct it on %s.'), // @translate
                $names(array_keys($input->invalidDates))
            );
        }
        if (!$this->pageSeoStore->save($input->overrides, (string) $this->params()->fromPost('revision', ''))) {
            return sprintf(
                $this->translate('Nothing was saved yet: another editor saved these settings while you were working. Your changes are still below, and saving again replaces theirs. The two differ on: %s.'), // @translate
                $names($input->changedFrom($this->pageSeoStore->all())) ?: '—'
            );
        }
        $this->generator->clearCache();
        return null;
    }

    /**
     * The item cited in each style, as each language site would show it:
     * that site's page URL, abstract and collection name. Null for an
     * authority record, which is not a citable work.
     *
     * @return array{kind:string,missing:string[],styles:array<string,array<string,string>>}|null
     *   kind and missing: msgids; styles: locale => style => formatted HTML
     */
    private function citationPreview(\Omeka\Api\Representation\ItemRepresentation $item, SiteRepresentation $defaultSite): ?array
    {
        $preview = null;
        foreach (['en', 'fr'] as $locale) {
            $slug = array_search($locale, $this->hreflang->sites(), true);
            $record = $this->citationData->build(
                $item,
                ResourceUrl::forSite($item, is_string($slug) ? $slug : $defaultSite->slug()),
                $locale
            );
            if ($record === null) {
                return null;
            }
            $preview ??= ['kind' => CitationDiagnostics::kind($record->kind), 'missing' => CitationDiagnostics::missing($record), 'styles' => []];
            foreach (CitationFormatter::STYLES as $style) {
                $preview['styles'][$locale][$style] = $this->citationFormatter->format($record, $style, $locale);
            }
        }
        return $preview;
    }

    // ─── Helpers ────────────────────────────────────────────────────────────

    /** The configured page-citation authors, as the Authors field shows them. */
    private function defaultAuthors(): string
    {
        return implode("\n", array_filter($this->defaultPageAuthors, 'is_string'));
    }

    /**
     * The site with the given id from an already-loaded list, or null.
     *
     * @param SiteRepresentation[] $sites
     */
    private function siteById(array $sites, int $id): ?SiteRepresentation
    {
        if (!$id) {
            return null;
        }
        foreach ($sites as $site) {
            if ($site->id() === $id) {
                return $site;
            }
        }
        return null;
    }

    private function resolveSite(): ?SiteRepresentation
    {
        return $this->siteResolver->defaultSite();
    }

    private function hostUrl(SiteRepresentation $site): string
    {
        $siteUrl = $this->url()->fromRoute('site', ['site-slug' => $site->slug()], ['force_canonical' => true]);
        return SiteResolver::hostFromUrl(UrlPolicy::publicUrl($siteUrl));
    }
}
