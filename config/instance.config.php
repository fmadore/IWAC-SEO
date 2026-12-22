<?php
declare(strict_types=1);

/**
 * IWAC instance data.
 *
 * What this particular archive's resource-class ids *mean* — the schema.org
 * @type per class, the citation kind per class, and the static-page slug
 * translations between the French and English sites. Separated from
 * module.config.php, which is now purely framework wiring (services, routes,
 * controllers, forms), so that:
 *
 *   • adding a page translation or reclassifying a resource class is an edit to
 *     data, not to plumbing;
 *   • another Omeka instance can adopt the module by replacing this one file.
 *
 * Every key is overridable, key by key, from config/local.config.php.
 */

namespace IwacSeo;

return [
    'iwac_seo' => [
        // Public URLs. Other modules read these two keys from the merged
        // config to know what the routes print (README, "Public URLs"); they
        // are the routes' only source, so an override here or in Omeka's
        // config/local.config.php switches the routes and the readers alike.
        'urls' => [
            // Item and item-set pages at /item/iwac-article-0000123 and
            // /item-set/iwac-collection-0000012 instead of the Omeka id; the
            // numeric URL answers 301. Media, and records without an `iwac-`
            // identifier, keep their numeric URL.
            'identifier_urls' => true,
            // Sites served at /<slug>/… instead of /s/<slug>/…; /s/<slug>/…
            // answers 301. A list: to empty it from local.config.php, which
            // merges lists by appending, write
            // 'bare_slugs' => new \Laminas\Stdlib\ArrayUtils\MergeReplaceKey([]).
            'bare_slugs' => ['afrique_ouest', 'westafrica'],
        ],
        'sitemap' => [
            'item_chunk_size' => 5000,
            // Emit an <image:image> entry (the item's primary-media large
            // thumbnail) per item for Google Images.
            'include_images'  => true,
            'priority' => [
                'home'    => '1.0',
                'section' => '0.8', // item sets (collections) + top-level menu pages
                'item'    => '0.6',
                'page'    => '0.5',
                'browse'  => '0.4',
            ],
            'changefreq' => [
                'home'   => 'daily',
                'item'   => 'monthly',
                'page'   => 'monthly',
                'browse' => 'weekly',
            ],
        ],
        'robots' => [
            // Crawl control for query variants, which the pages themselves
            // already mark noindex. Google recommends disallowing filter URLs
            // that need not be indexed: a noindex has to be crawled to be read.
            // Records are reached through the sitemap instead. `*` matches any
            // characters; the longest matching rule wins.
            'disallow' => [
                // IwacSearch facets, queries and tabs (?q=, ?f.<field>=). The
                // landing pages stay crawlable; results are rendered server-side
                // and the client queries Typesense directly, so nothing the
                // landing page needs to render is blocked.
                '/search?',
                '/search/everything?',
                '/s/*/search?',
                '/s/*/search/everything?',
                '/s/*/recherche?',
                '/s/*/recherche/tout?',
                '/discovery/token', // IwacSearch's scoped-key endpoint
                '/discovery/health', // IwacSearch's JSON health check
                // Omeka browse filters and sorts — among them the
                // ?property[…] link every metadata value carries on every page.
                '/s/*/item?',
                '/s/*/item-set?',
                '/s/*/media?',
                // An item set's page filtered by IwacSearch (?b0.…=) or sorted.
                '/s/*/item-set/*?',
                // Any query on a record page — the theme's linked-resources
                // pager and filter (?lr_page=, ?lr_q=, ?lr_sort=) among them.
                // Every such variant canonicalises to the record itself.
                '/s/*/item/*?',
            ],
            'allow' => [
                // Clean pagination stays crawlable, as it stays indexable.
                '/s/*/item?page=',
                '/s/*/item-set?page=',
                '/s/*/media?page=',
                '/s/*/item-set/*?page=',
                // A record shared with a campaign or click id: blocked, the
                // link would count for nothing; crawled, it canonicalises.
                '/s/*/item/*?utm_',
                '/s/*/item/*?fbclid=',
                '/s/*/item/*?srsltid=',
            ],
        ],
        // /llms.txt (llmstxt.org): what an AI agent on the site should know
        // and where the machine interfaces are. English, as the format
        // expects; the notes say the material itself is mostly French. A url
        // starting with `/` is made absolute on the public host; a link with
        // `'requires' => 'sitemap'` is dropped while the sitemap is off. The
        // MCP server's own discovery documents are nginx's (IWAC-docker:
        // /.well-known/ard.json → /mcp/server-card); this file only points.
        'llms' => [
            'title'   => 'Islam West Africa Collection (IWAC)',
            'summary' => 'An open-access digital collection at the Leibniz-Zentrum Moderner Orient (ZMO), Berlin, '
                . 'on Islam and Muslims in Benin, Burkina Faso, Côte d’Ivoire, Niger, Nigeria and Togo: '
                . 'newspaper articles, Islamic publications, documents, audiovisual recordings, photographs, '
                . 'academic references, and an index of persons, organisations, places, events and subjects.',
            'notes' => [
                'Prefer the MCP server or the APIs below to scraping the HTML pages.',
                'Most material is in French: search in French (Tabaski, Korité, Maouloud, confrérie, charia). '
                    . 'The site has an English and a French interface over the same records.',
                'Coverage is uneven by country, period and language. Counts describe what the collection holds, '
                    . 'not how common something was; absence from the collection is not evidence of absence.',
                'Full text is withheld for part of the collection for copyright reasons and is not served by any '
                    . 'public endpoint; metadata and summaries remain searchable.',
                'Summaries, sentiment scores and some entity links are AI-generated (record pages label the '
                    . 'summaries). Treat them as annotations, not as statements of the sources.',
                'Cite a record by the canonical URL of its page, the one its <link rel="canonical"> names; '
                    . 'ready-made citations are listed below.',
            ],
            'sections' => [
                'Machine access' => [
                    [
                        'title' => 'MCP server',
                        'url'   => '/mcp',
                        'notes' => 'public, read-only, no authentication (streamable HTTP): keyword and semantic '
                            . 'search, full records, distributions over time, place and topic',
                    ],
                    [
                        'title' => 'MCP server card',
                        'url'   => '/mcp/server-card',
                        'notes' => 'name, version and supported protocol versions',
                    ],
                    [
                        'title' => 'Hugging Face dataset',
                        'url'   => 'https://huggingface.co/datasets/fmadore/islam-west-africa-collection',
                        'notes' => 'the public collection as Parquet, one subset per kind of material',
                    ],
                    [
                        'title' => 'Omeka S REST API',
                        'url'   => '/api/items?fulltext_search=Tabaski',
                        'notes' => 'read-only JSON-LD for anonymous clients: /api/items/{id}, /api/item_sets, '
                            . '/api/media; Omeka S query parameters apply',
                    ],
                    [
                        'title' => 'IIIF Presentation 3 manifests',
                        'url'   => '/iiif/3/2231/manifest',
                        'notes' => 'one per item at /iiif/3/{id}/manifest (version 2 at /iiif/2/{id}/manifest)',
                    ],
                    [
                        'title' => 'Citation exports',
                        'url'   => '/cite/2231/csljson',
                        'notes' => 'any item as /cite/{id}/csljson, /cite/{id}/bibtex or /cite/{id}/ris; '
                            . 'Zotero also reads the unAPI endpoint at /unapi',
                    ],
                ],
                'Website' => [
                    [
                        'title' => 'English site',
                        'url'   => '/s/westafrica',
                    ],
                    [
                        'title' => 'French site',
                        'url'   => '/s/afrique_ouest',
                    ],
                    [
                        'title' => 'Search',
                        'url'   => '/s/westafrica/search',
                        'notes' => 'full-text and faceted search (French: /s/afrique_ouest/recherche)',
                    ],
                    [
                        'title'    => 'Sitemap',
                        'url'      => '/sitemap.xml',
                        'notes'    => 'every public record and page',
                        'requires' => 'sitemap',
                    ],
                ],
                'Optional' => [
                    [
                        'title' => 'IWAC vocabulary',
                        'url'   => '/ontology/iwac',
                        'notes' => 'the collection’s own RDF terms, in Turtle',
                    ],
                    [
                        'title' => 'MCP server source code',
                        'url'   => 'https://github.com/fmadore/iwac-mcp-server',
                    ],
                ],
            ],
        ],
        'structured_data' => [
            // schema.org @type per Omeka **resource class** id. IWAC dispatches
            // on class, not template: template 8 historically held both newspaper
            // articles (class 36) and Islamic-publication issues (class 60), and
            // the references share templates across classes. See the iwac-data
            // skill (omeka-structure.md) for the class catalogue.
            'default_type' => 'CreativeWork',
            'class_types'  => [
                // Authority / index entities
                94  => 'Person',          // foaf:Person          — Personnes
                9   => 'Place',           // dcterms:Location     — Lieux
                96  => 'Organization',    // foaf:Organization    — Organisations
                // bibo:Event — Événements. Not 'Event': all 243 of these records
                // are "Notice d'autorité", and Google's Event feature is for
                // events "bookable to the general public", requiring offers,
                // performer, organizer and a PostalAddress. A 1997 congress is
                // ineligible by that guideline however complete its metadata,
                // so the type buys 97 errors and ~500 warnings for a rich
                // result that can never appear. DefinedTerm is what the archive
                // itself calls them, and what class 244 already uses.
                54  => 'DefinedTerm',
                244 => 'DefinedTerm',     // fabio:AuthorityFile  — Sujets / Notices d'autorité
                // Primary sources
                36  => 'NewsArticle',     // bibo:Article         — newspaper article
                60  => 'PublicationIssue',// bibo:Issue           — Islamic publication issue
                38  => 'VideoObject',     // bibo:AudioVisualDocument
                49  => 'DigitalDocument', // bibo:Document
                58  => 'ImageObject',     // bibo:Image           — photographs (public since IwacSearch 3.3.0)
                // Bibliographic references
                35  => 'ScholarlyArticle',// bibo:AcademicArticle — Article de revue
                // fabio:BookReview — Compte rendu. Not 'Review': Google's review
                // snippet requires a reviewRating an academic review never has.
                // The reviewed book is emitted as schema:about instead.
                178 => 'ScholarlyArticle',
                43  => 'Chapter',         // bibo:Chapter         — Chapitre
                40  => 'Book',            // bibo:Book            — Livre
                52  => 'Book',            // bibo:EditedBook      — Ouvrage collectif
                88  => 'Thesis',          // bibo:Thesis          — Thèse
                82  => 'Report',          // bibo:Report          — Rapport
                77  => 'CreativeWork',    // bibo:PersonalCommunication — Communication
                305 => 'BlogPosting',     // fabio:BlogPost       — Article de blog
            ],
        ],
        'citation' => [
            // Highwire Press / Dublin Core citation kind per Omeka **resource
            // class** id. Entity kinds (person/place/organization/event/subject)
            // emit Dublin Core only; the rest emit kind-specific citation_* tags
            // so the Zotero Connector and Google Scholar capture a typed
            // reference. The newspaper/magazine kinds force the Zotero item type
            // through DC.type + prism.publicationName (see CitationMeta).
            'default_kind' => 'item',
            'class_kinds'  => [
                // Authority / index entities → Dublin Core only
                94  => 'person',
                9   => 'place',
                96  => 'organization',
                54  => 'event',
                244 => 'subject',
                // Primary sources
                36  => 'newspaper',   // newspaper article
                60  => 'periodical-issue', // Complete issue, not a magazine article.
                38  => 'av',          // audiovisual document
                49  => 'document',
                58  => 'photo',       // fieldwork photograph → Zotero artwork
                // Bibliographic references
                35  => 'article',     // journal article (container in dcterms:publisher)
                178 => 'review',      // book review (container in dcterms:publisher)
                43  => 'chapter',     // book chapter (book title in dcterms:alternative)
                40  => 'book',
                52  => 'book',        // edited book
                88  => 'thesis',      // institution in dcterms:publisher
                82  => 'report',      // institution in dcterms:publisher
                77  => 'communication',
                305 => 'post',        // blog post
            ],
            // Item-page "How to cite" panel — the theme renders the UI via the
            // `iwacCitation` view helper; downloads are served by CitationController.
            // Chicago (notes–bibliography) leads for the history / area-studies
            // audience; APA + MLA are switchable. Formats mirror CitationExport.
            // The holding collection as a citation names it, in the language of
            // the site the citation is read on (the archive's own two titles).
            'archive_names' => [
                'fr' => "Collection Islam Afrique de l'Ouest",
                'en' => 'Islam West Africa Collection',
            ],
            // Static site pages (online exhibits) cited as web pages, through
            // the "How to cite this page" block. Omeka pages record no author,
            // so these are the defaults the static-page SEO table overrides
            // per page; see PageCitationData. Authors take the Authors field's
            // syntax: "First Last", "Last, First", or {Institution}.
            'page' => [
                'authors'   => ['Frédérick Madore'],
                'publisher' => [
                    'fr' => 'Leibniz-Zentrum Moderner Orient',
                    'en' => 'Leibniz-Zentrum Moderner Orient',
                ],
            ],
            'default_style' => 'chicago',
            'styles'        => ['chicago' => 'Chicago', 'apa' => 'APA', 'mla' => 'MLA'],
            'formats'       => ['bibtex', 'ris', 'csljson'],
        ],
        'hreflang' => [
            // Bilingual cross-language alternates. IWAC publishes the same
            // collection as two Omeka sites; each public page declares the other
            // language version via <link rel="alternate" hreflang> (and the items
            // sitemap via <xhtml:link>). Canonicals stay self-referential per
            // language — this only adds the reciprocal alternate links.
            'enabled'   => true,
            // Site slug => hreflang language code (BCP-47), in declaration order.
            'sites'     => [
                'afrique_ouest' => 'fr', // Collection Islam Afrique de l'Ouest (CIAO)
                'westafrica'    => 'en', // Islam West Africa Collection (IWAC)
            ],
            // Which site is the hreflang x-default (the host root redirects here).
            'x_default' => 'afrique_ouest',
            // Static-page slug translations across the two sites. Resources
            // (items / item sets / media) need NO entry — they share an o:id, so
            // an alternate is just the same path under the other site slug. Only
            // static pages, whose slugs differ per language, are listed here.
            // A page with no entry gets no page-level alternate (safe: no broken
            // hreflang). Update this when site pages are added or renamed.
            //
            // This mirrors the Internationalisation module's page mapping, which
            // is the source of truth — the module records each page's counterpart
            // and the REST API exposes it as
            // `o-module-internationalisation:related_page`. A copy drifts, so
            // `composer hreflang:check` fails when the two disagree; see the
            // `hreflang drift` workflow.
            'page_pairs' => [
                ['afrique_ouest' => 'a-propos',                        'westafrica' => 'about'],
                ['afrique_ouest' => 'acces-ia',                        'westafrica' => 'ai-access'],
                ['afrique_ouest' => 'accueil',                         'westafrica' => 'home'],
                ['afrique_ouest' => 'analyse-sentiment',               'westafrica' => 'sentiment-analysis'],
                ['afrique_ouest' => 'audiovisuel',                     'westafrica' => 'audiovisual'],
                ['afrique_ouest' => 'benin',                           'westafrica' => 'benin'],
                ['afrique_ouest' => 'burkina-faso',                    'westafrica' => 'burkina-faso'],
                ['afrique_ouest' => 'communications',                  'westafrica' => 'presentations'],
                ['afrique_ouest' => 'comparaison',                     'westafrica' => 'comparison'],
                ['afrique_ouest' => 'cote-d-ivoire',                   'westafrica' => 'cote-d-ivoire'],
                ['afrique_ouest' => 'droits-d-auteur',                 'westafrica' => 'copyrights_data_reuse'],
                ['afrique_ouest' => 'enrichissement-metadonnees-IA',   'westafrica' => 'ai-metadata-enrichment'],
                ['afrique_ouest' => 'explorateur-d-entites',           'westafrica' => 'entity-index-explorer'],
                ['afrique_ouest' => 'exploration-spatiale',            'westafrica' => 'spatial-exploration'],
                ['afrique_ouest' => 'expositions',                     'westafrica' => 'exhibits'],
                ['afrique_ouest' => 'hadj-bf',                         'westafrica' => 'hajj-bf'],
                ['afrique_ouest' => 'index',                           'westafrica' => 'index'],
                ['afrique_ouest' => 'integrisme-cote-d-ivoire',        'westafrica' => 'integrisme-cote-d-ivoire'],
                ['afrique_ouest' => 'journaux',                        'westafrica' => 'why_newspapers'],
                ['afrique_ouest' => 'laicite',                         'westafrica' => 'secularism'],
                ['afrique_ouest' => 'langue-presse',                   'westafrica' => 'press-language'],
                ['afrique_ouest' => 'langues',                         'westafrica' => 'languages'],
                ['afrique_ouest' => 'militantisme-islamique-etudiant', 'westafrica' => 'student-activism-bf'],
                ['afrique_ouest' => 'mots-dans-le-temps',              'westafrica' => 'words-over-time'],
                ['afrique_ouest' => 'mots-distinctifs',                'westafrica' => 'distinctive-words'],
                ['afrique_ouest' => 'niger',                           'westafrica' => 'niger'],
                ['afrique_ouest' => 'nigeria',                         'westafrica' => 'nigeria'],
                ['afrique_ouest' => 'parcourir',                       'westafrica' => 'browse'],
                ['afrique_ouest' => 'periodiques-islamiques',          'westafrica' => 'islamic-publications'],
                ['afrique_ouest' => 'prix-et-mentions',                'westafrica' => 'award-and-mentions'],
                ['afrique_ouest' => 'references',                      'westafrica' => 'references'],
                ['afrique_ouest' => 'references_visualisations',       'westafrica' => 'references_visualisations'],
                ['afrique_ouest' => 'reseaux-entites',                 'westafrica' => 'entity-networks'],
                ['afrique_ouest' => 'roc',                             'westafrica' => 'ocr'],
                ['afrique_ouest' => 'sermons-albani-zaria',            'westafrica' => 'albani-zaria-sermons'],
                ['afrique_ouest' => 'togo',                            'westafrica' => 'togo'],
                ['afrique_ouest' => 'topic-modelling',                 'westafrica' => 'topic-modelling'],
                ['afrique_ouest' => 'visualisations',                  'westafrica' => 'explore'],
                ['afrique_ouest' => 'vue-d-ensemble',                  'westafrica' => 'collection-overview'],
            ],
        ],
    ],
];
