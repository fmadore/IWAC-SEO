<?php
declare(strict_types=1);

namespace IwacSeo\Form;

use IwacSeo\Service\IndexNowKey;
use Laminas\Form\Element;
use Laminas\Form\Form;
use Omeka\Form\Element\Asset;

/**
 * Module configuration form (Modules → IWAC SEO → Configure).
 *
 * Rendered inside Omeka's own module-config <form> (which supplies the CSRF
 * token), so this only contributes fields. Every field is optional: with
 * nothing filled in, the module still emits sensible defaults (site title,
 * Open Graph from the site), a sitemap, and robots.txt — it just has no
 * verification token, no custom description and no share image.
 *
 * The settings keys here are the module's whole persistent surface; they are
 * created on configure and dropped on uninstall (see Module::SETTINGS).
 *
 * @extends Form<array<string,mixed>>
 */
class ConfigForm extends Form
{
    public function init(): void
    {
        // Omeka's own grouping option: headings in the form, flat names in the
        // POST. formCollectionElementGroups() renders it.
        $this->setOption('element_groups', [
            'verification' => 'Search-engine verification', // @translate
            'defaults'     => 'Defaults for pages with nothing of their own', // @translate
            'indexing'     => 'Indexing', // @translate
            'metadata'     => 'Metadata on record pages', // @translate
            'sitemap'      => 'Sitemap', // @translate
            'indexnow'     => 'IndexNow', // @translate
        ]);

        $this->add([
            'name'    => 'iwac_seo_gsc_verification',
            'type'    => Element\Text::class,
            'options' => [
                'element_group' => 'verification',
                'label' => 'Google Search Console verification', // @translate
                'info'  => 'Paste the HTML-tag snippet Google gives you (the whole <meta name="google-site-verification" …> tag) or just the token. It is injected into the <head> of every public page so Google can verify ownership. Then add the site at search.google.com/search-console and submit /sitemap.xml.', // @translate
            ],
            'attributes' => [
                'id'          => 'iwac_seo_gsc_verification',
                'placeholder' => '<meta name="google-site-verification" content="…" />',
            ],
        ]);

        $this->add([
            'name'    => 'iwac_seo_bing_verification',
            'type'    => Element\Text::class,
            'options' => [
                'element_group' => 'verification',
                'label' => 'Bing Webmaster verification', // @translate
                'info'  => 'Optional. Paste the <meta name="msvalidate.01" …> tag or its token from Bing Webmaster Tools.', // @translate
            ],
            'attributes' => ['id' => 'iwac_seo_bing_verification'],
        ]);

        $this->add([
            'name'    => 'iwac_seo_default_description',
            'type'    => Element\Textarea::class,
            'options' => [
                'element_group' => 'defaults',
                'label' => 'Default meta description', // @translate
                'info'  => 'Used on pages with nothing better: the home page, browse and search pages, and static pages with neither a description nor text of their own. Record pages take theirs from the metadata. Aim for 150–160 characters.', // @translate
            ],
            'attributes' => ['id' => 'iwac_seo_default_description', 'rows' => 3],
        ]);

        $this->add([
            'name'    => 'iwac_seo_default_share_image',
            'type'    => Asset::class,
            'options' => [
                'element_group' => 'defaults',
                'label' => 'Default social share image', // @translate
                'info'  => 'The og:image / Twitter card image used when a page (or an item with no media) is shared. A landscape image around 1200×630 works best.', // @translate
            ],
            'attributes' => ['id' => 'iwac_seo_default_share_image'],
        ]);

        $this->add([
            'name'    => 'iwac_seo_twitter_site',
            'type'    => Element\Text::class,
            'options' => [
                'element_group' => 'defaults',
                'label' => 'Twitter / X @handle', // @translate
                'info'  => 'Optional. The site account, e.g. @ZMO_Berlin — emitted as twitter:site.', // @translate
            ],
            'attributes' => ['id' => 'iwac_seo_twitter_site', 'placeholder' => '@handle'],
        ]);

        $this->add([
            'name'    => 'iwac_seo_noindex_site',
            'type'    => Element\Checkbox::class,
            'options' => [
                'element_group' => 'indexing',
                'label' => 'Discourage search engines from indexing the whole site', // @translate
                'info'  => 'Staging switch. Every page gets noindex, nofollow; crawlers can fetch that directive. Use authentication for private staging. Turn OFF in production.', // @translate
            ],
            'attributes' => ['id' => 'iwac_seo_noindex_site'],
        ]);

        $this->add([
            'name'    => 'iwac_seo_noindex_browse',
            'type'    => Element\Checkbox::class,
            'options' => [
                'element_group' => 'indexing',
                'label' => 'Noindex filtered browse pages', // @translate
                'info'  => 'Keeps search, filter and sort variants out of the index. Clean pagination remains indexable and tracking parameters are removed from canonical URLs.', // @translate
            ],
            'attributes' => ['id' => 'iwac_seo_noindex_browse'],
        ]);

        $this->add([
            'name'    => 'iwac_seo_jsonld_enabled',
            'type'    => Element\Checkbox::class,
            'options' => [
                'element_group' => 'metadata',
                'label' => 'Emit schema.org JSON-LD', // @translate
                'info'  => 'Adds schema.org structured data (Person, Place, Organization, NewsArticle, VideoObject, scholarly types …) to resource pages, so search engines can tell what each record is. Recommended.', // @translate
            ],
            'attributes' => ['id' => 'iwac_seo_jsonld_enabled'],
        ]);

        $this->add([
            'name'    => 'iwac_seo_citation_meta',
            'type'    => Element\Checkbox::class,
            'options' => [
                'element_group' => 'metadata',
                'label' => 'Emit citation meta tags (Zotero / Google Scholar)', // @translate
                'info'  => 'Adds Highwire Press (citation_*) and Dublin Core (DC.*) <meta> tags to resource pages so the Zotero Connector, Google Scholar and reference managers capture each item as a proper reference. Recommended.', // @translate
            ],
            'attributes' => ['id' => 'iwac_seo_citation_meta'],
        ]);

        $this->add([
            'name'    => 'iwac_seo_unapi',
            'type'    => Element\Checkbox::class,
            'options' => [
                'element_group' => 'metadata',
                'label' => 'Serve unAPI (Zotero RDF) for primary sources', // @translate
                'info'  => 'Adds a /unapi endpoint and discovery tags to newspaper articles, periodical issues, documents, audiovisual items and photographs. Zotero prefers unAPI over the meta tags, so it imports a richer record — the call number (Cote) from the iwac- identifier, single-field institutional creators, and Sujet + Couverture spatiale as tags. Needs “Emit citation meta tags” for the fallback. Recommended.', // @translate
            ],
            'attributes' => ['id' => 'iwac_seo_unapi'],
        ]);

        $this->add([
            'name'    => 'iwac_seo_sitemap_enabled',
            'type'    => Element\Checkbox::class,
            'options' => [
                'element_group' => 'sitemap',
                'label' => 'Serve /sitemap.xml and /robots.txt', // @translate
                'info'  => 'Generates a sitemap index plus per-type child sitemaps for all public resources, and a robots.txt that points at it.', // @translate
            ],
            'attributes' => ['id' => 'iwac_seo_sitemap_enabled'],
        ]);

        $this->add([
            'name'    => 'iwac_seo_sitemap_ttl',
            'type'    => Element\Number::class,
            'options' => [
                'element_group' => 'sitemap',
                'label' => 'Sitemap cache lifetime (seconds)', // @translate
                'info'  => 'How long a generated sitemap is cached before it is rebuilt on the next request. Default 86400 (24h). “Clear the sitemap cache” on the SEO page rebuilds it sooner.', // @translate
            ],
            'attributes' => ['id' => 'iwac_seo_sitemap_ttl', 'min' => 0, 'step' => 1, 'placeholder' => '86400'],
        ]);

        $this->add([
            'name'    => 'iwac_seo_ping_enabled',
            'type'    => Element\Checkbox::class,
            'options' => [
                'element_group' => 'indexnow',
                'label' => 'Ping IndexNow when content changes', // @translate
                'info'  => 'Notifies Bing/Yandex (and other IndexNow engines) when a public item, item set or page is added or edited, so it is crawled sooner. Changes are queued and sent in throttled batches, bulk imports included; schedule scripts/drain-indexnow.php (see OPERATIONS.md). Google is not pinged (its ping endpoint was retired — Google uses robots.txt + Search Console instead).', // @translate
            ],
            'attributes' => ['id' => 'iwac_seo_ping_enabled'],
        ]);

        $this->add([
            'name'    => 'iwac_seo_indexnow_key',
            'type'    => Element\Text::class,
            'options' => [
                'element_group' => 'indexnow',
                'label' => 'IndexNow key', // @translate
                'info'  => 'A 8–128 character hex key you choose. The module serves it at /{key}.txt so IndexNow can verify ownership. Generate one with: openssl rand -hex 16.', // @translate
            ],
            'attributes' => ['id' => 'iwac_seo_indexnow_key'],
        ]);

        // Everything is optional — the module degrades to sensible defaults.
        // Derived from the elements themselves so a new field cannot be
        // forgotten here.
        $inputFilter = $this->getInputFilter();
        foreach ($this->getElements() as $element) {
            $inputFilter->add(['name' => $element->getName(), 'required' => false]);
        }

        // The IndexNow key must match the /{key}.txt route constraint — a
        // non-hex key would save fine but the key file would 404 and IndexNow
        // verification would fail silently.
        $inputFilter->add([
            'name'       => 'iwac_seo_indexnow_key',
            'required'   => false,
            'validators' => [
                [
                    'name'    => 'Regex',
                    'options' => [
                        'pattern'  => IndexNowKey::regex(),
                        'messages' => [
                            \Laminas\Validator\Regex::NOT_MATCH => 'The IndexNow key must be 8–128 hexadecimal characters (0-9, a-f). Generate one with: openssl rand -hex 16.', // @translate
                        ],
                    ],
                ],
            ],
        ]);
    }
}
