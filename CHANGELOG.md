# Changelog

All notable changes to the IWAC SEO module. Versions follow
[semantic versioning](https://semver.org/); dates are ISO 8601.

## 1.10.1 — 2026-12-28

### Fixed

- **Admin → SEO did not load.** The report on identifiers carried by more than one record ran its grouping again for every identifier, over an hour on MySQL, so the page ended in a timeout while the query went on running in the database. The grouping now runs once, and the report takes about a second.

### Improved

- The warning logged when IndexNow refuses a submission now gives the reason IndexNow sent with its answer, up to 500 characters and without the key. It used to name the status alone.

## 1.10.0 — 2026-12-28

From the December 2026 review. Checked against Omeka S 4.2.1 and 4.3.0. **After installing**, open Admin → SEO, clear the sitemap cache, resubmit `/sitemap.xml` in Search Console and Bing, and use "Send the failed URLs again" if the IndexNow queue lists failures.

### Fixed

- **Most of the collection was missing from the sitemaps.** `/sitemap-items-2.xml` and every later file served the items of the first, `/sitemap-pages-westafrica.xml` listed the French pages, and the IndexNow key file `/{key}.txt` always answered 404, so no ping could be verified. Laminas read the routes' `:chunk.xml` as a parameter of that whole name, and the controller got none. A test now matches every URL the module serves.
- An item set's own page (`/item-set/{identifier}`) had the site's default description and "Item sets" as its share title. It now carries the set's own title, description, picture and JSON-LD (`Collection`).
- A static page without a description takes its opening text, as the admin form always said, before the site-wide default. The home page takes the site-wide default first.
- Canonical links renamed the search app's parameters (`f.country` became `f_country`, which nothing reads) and dropped all but the last of a repeated one. They now also leave out the current click identifiers (`gbraid`, `srsltid`, `ttclid`, `mc_cid`, `mtm_*` …), and robots.txt lets crawlers fetch a record link shared with one.
- The home URL in breadcrumbs, llms.txt and the sitemap of a site without a home page ended in a slash, which answers 404 on the clean URLs.
- Citations: "F.S. Madore" gives the initials F. S., not F.; an article with no journal, or a chapter with no book title, no longer leaves a stray comma or "In".
- JSON-LD: two authors who share a name but link to two records stay two; coordinates outside the possible range are left out; a video description no longer gives the first date of an interval as the date.
- Changing a record's identifier or a page's slug queues the old URL for IndexNow with the new one, so engines see the old one has moved.
- Admin → SEO → Static pages kept nothing when a save failed. After an expired session, an unreadable citation date or another editor's save, the form now comes back with what was typed, says what went wrong and on which page, and can be saved again.

### Improved

- An item's breadcrumb passes through its item set.
- Static pages are edited as one card per page, in place of a table whose fields overlapped below about 1500 px. Each field has a label, a blank field shows what is used instead, the description counts its characters, and the list can be filtered.
- The dashboard no longer shows IndexNow as "On" while it cannot send. Its buttons say what they do, failed IndexNow URLs can be queued again with one click, and the citation preview keeps the ID and explains when a record has no citation.
- The settings are grouped in six sections. The module's own text now meets the WCAG AA contrast ratio.
- Tested on Omeka S 4.3: Laminas marks its `Segment` route final there, so the public-URL routes wrap it instead of extending it. CI runs the integration suite on both 4.2.1 and 4.3.0.
- The scheduled live check reads every sitemap file and compares them: a URL in two files, an empty file, or fewer items than the collection has now fails it.

## 1.9.1 — 2026-12-16

- **Fix: record and site links were empty on the clean URLs** (1.9.0). Modules that bootstrap before IWAC SEO (Internationalisation) ask `Omeka\Status` whether the request is a site request; Status routes the request itself to answer, and memoizes the answer. The bare slugs were configured only in IWAC SEO's own `onBootstrap`, so at that moment `/<slug>/…` matched no site route, `isSiteRequest()` stayed `false` for the whole request, and every `url()` on the page came back `null`: empty item, item-set and value links, an empty Mirador block, and a 500 on every public page with IWAC-theme 2.44/2.45 (`rtrim()` on `null` in its web-app manifest). `Module::init()` now configures the public URLs at bootstrap priority 10000, ahead of every module's `onBootstrap`.

## 1.9.0 — 2026-12-16

- **Public URLs by IWAC identifier, without `/s/`** ([#8](https://github.com/fmadore/IWAC-SEO/issues/8)). Item pages are served at `/afrique_ouest/item/iwac-article-0000123` instead of `/s/afrique_ouest/item/12345`, item-set pages at `/westafrica/item-set/iwac-collection-0000012`, and every other page of the two IWAC sites without the `/s/` prefix. The identifier is the record's public `dcterms:identifier` value of the `iwac-` form (never a Wikidata or ORCID id on the same property); media and records without one keep their numeric URL. Every old URL answers one `301` to the new one, query string kept (`GET`/`HEAD` only; admin, API and the module's own routes untouched). The change is in the routes, so every link Omeka, the theme and other modules print follows, and so do the canonical link, `og:url`, hreflang, the citation tags, Signposting `cite-as`, the unAPI id, the sitemaps, IndexNow and the paths in robots.txt and llms.txt. Both changes switch off separately in `config/local.config.php` (`iwac_seo.urls.identifier_urls`, `iwac_seo.urls.bare_slugs`); with both off the module routes as Omeka does. Read the launch checklist in OPERATIONS.md before installing: the web server configuration must not match on `/s/`. The upgrade pings nothing; search engines learn the new URLs from the sitemap and the redirects.
- The SEO dashboard reports IWAC identifiers carried by more than one record, with links (only the lowest id is reached at the identifier URL), and the number of public items and item sets without one.
- unAPI accepts an item page URL in any form the site serves: with or without `/s/`, by numeric id or by identifier.
- The Search Console and live-SEO sentinels use the new URLs, and the live check derives each sentinel's language versions from either form.

## 1.8.0 — 2026-12-14

- `/llms.txt`, a short guide for AI agents that land on the site ([llmstxt.org](https://llmstxt.org/)). It says what the collection covers and how to read it: most material is in French, coverage is uneven, part of the full text is withheld, some fields are AI-generated. It also links the machine interfaces an agent would otherwise not find: the MCP server, the Omeka API, the IIIF manifests, the citation exports, the Hugging Face dataset and the sitemap. The text lives in `config/instance.config.php` (`iwac_seo.llms`), and the sitemap link disappears while the sitemap is switched off.

## 1.7.2 — 2026-12-06

From the December 2026 repository audit.

- The sitemaps now answer a crawler's revalidation with `304 Not Modified` while the document is unchanged. They already sent `Last-Modified`, but every `If-Modified-Since` got the whole document again, item chunks included; they now also carry an `ETag`. `Cache-Control` still follows the sitemap cache lifetime setting.
- Control characters and invalid UTF-8 in imported metadata are removed before anything is written. One such byte in a title or abstract made the Zotero RDF served through unAPI unreadable, or dropped the item page's whole JSON-LD block without a trace. A JSON-LD block that still cannot be encoded is now logged.
- The BibTeX download keeps a page designator with a hyphen ("A-12") as one page, braced so biblatex prints it as written, as the "How to cite" panel does. It used to become `A--12`, the range A–12. Two plain numbers in one field ("3-4") are still a range.
- A page range whose pages carry a hyphen of their own is joined with an en dash in the CSL-JSON download and the Zotero RDF (`A-12–A-14`, not `A-12-A-14`), and the CSL-JSON item now also gives the first page alone (`page-first`).
- A Google or Bing verification tag pasted with single quotes (`content='…'`) is now read; only double quotes were recognised, and the token was dropped.
- The IndexNow key file is served with a five-minute `Cache-Control`, so a cache cannot go on serving an old key after a rotation.
- An image URL with an encoded NUL byte no longer causes a server error while the share-card size is read.
- A failed dispatch of the search-engine ping job is logged instead of being ignored.
- Two event listeners that never fire under Omeka S 4.2 were removed: the item-set show page (the public site has none; `/item-set/{id}` is an item browse) and the Index controller's show page (it redirects to the home page, which is a Page).
- New tests cover the ACL rules (anonymous access to the sitemap, unAPI and citation endpoints; editors and above on the admin SEO screens) and the sitemap's conditional requests.

## 1.7.1 — 2026-12-01

From the December 2026 audit.

- Authority records no longer publish their category as a relationship in their JSON-LD. IWAC files a person, organisation or place under its category ("Imam", "Journaliste", "Organisation islamique", "Pays", "Mosquée") through the same `dcterms:isPartOf` it uses for a parent organisation or a containing place, and every one of those links was emitted: "Imam" as a person's `affiliation`, "Organisation islamique" as an organisation's `parentOrganization`, "Pays" as a country's `containedInPlace`. A person's `affiliation` and an organisation's `parentOrganization` now name only linked Organisation records, and a place's `containedInPlace` is its first linked Place, so a mosque filed as `['Mosquée', 'Burkina Faso']` is now contained in Burkina Faso rather than in "Mosquée".
- Image, PDF, audio, video and file links (`og:image`, `twitter:image`, JSON-LD `image`/`thumbnailUrl`/`contentUrl`, `citation_pdf_url`, Zotero's PDF attachment, Signposting `item`) and the dashboard's sitemap and robots links use the pinned public origin (`IWAC_SEO_PUBLIC_ORIGIN`) when Omeka built them from the host the request reached. Files on another host (a CDN or remote store) are left as they are.
- The Zotero RDF splits an author into surname and given name only when the authority record holds them (`foaf:lastName` / `foaf:firstName`); any other name is sent whole for Zotero to split, as the citation meta tags already did. Before, "Jean-Pierre Olivier de Sardan" reached Zotero as surname "Sardan".
- Dioula (`dyu`), the thirteenth language record, is recognised by name as well as by code.
- The hreflang-drift workflow passes its `base_url` input to the script as an environment variable instead of writing it into the shell script.

## 1.7.0 — 2026-11-30

From the end-of-November 2026 audit.

- A page citation's BibTeX key and CSL-JSON `id` are now `iwac-page-{id}` (`iwac-page-80`), and its download is named after them. They used to be the page's slug, which the French and English versions of an exhibit can share, so a bibliography holding both, as for *Intégrisme en Côte d'Ivoire*, had one key twice. BibTeX files downloaded before this change keep the old key.
- The Zotero RDF served through unAPI reads in the language of the site named in the item URL, as the BibTeX, RIS and CSL-JSON downloads already did. Before, both sites served the same record, with whichever abstract came first (the French one on item 2231) and the English collection name.
- The large-image preview hint no longer overwrites a robots tag that the theme or another module wrote first. Their directives are kept (`noindex` still wins over `index`), and the hint is left out when they keep the page out of the index or set their own image-preview size.
- The citation panel's download and Zotero RDF links use the pinned public origin (`IWAC_SEO_PUBLIC_ORIGIN`) instead of the host the request reached, as the head's discovery links already did. With unAPI switched off, the panel no longer offers a Zotero RDF link to an endpoint that answers 404.
- The live SEO monitor checks that each sentinel links its French and English versions at the expected URLs. Before, it only checked reciprocity between links a page already had, so a page that lost every `hreflang` passed.

## 1.6.3 — 2026-11-24

The collection's name in italics on a cited page.

- A page citation ("How to cite this page", as on the timeline exhibits) now sets the collection's name in italics in Chicago and APA, as MLA already did and as the exhibits' own citations set it: *Islam West Africa Collection* / *Collection Islam Afrique de l'Ouest*. Item citations are unchanged.

## 1.6.2 — 2026-11-21

Quotation marks inside a quoted title.

- Chicago and MLA no longer open a title that has guillemets on two quotation marks (“« Bras ballants » …”). On the French site the title goes in guillemets with English quotes inside, and the period follows the closing guillemet: « “Bras ballants” contre “bras croisés” : … ». On the English site it goes in double quotes with single quotes inside, and the period comes inside them: “Le temps du ‘jihad.’” APA sets these titles without quotation marks, so its titles are unchanged.

## 1.6.1 — 2026-11-21

Static analysis against Omeka itself. No change to what the module serves.

- PHPStan now analyses the module against Omeka S 4.2.1 itself instead of stand-in stubs, with the blanket ignores and the whole baseline gone. A small extension types the Omeka view helpers and controller plugins the module calls by name from the real helper classes. Fixing what it found: the module's controllers read their request and response as HTTP messages through one checked accessor; the raw-response actions are no longer named `indexAction()`, which Laminas types as returning a view model; a page-citation block checks that the block's page is a page (Omeka documents it as returning the site); and the unit tests' settings and job dispatcher are now doubles that extend the real Omeka classes.

## 1.6.0 — 2026-11-21

From the November 2026 audit of the four IWAC repositories.

- Fix an HTTP 500 on any page whose query string has a numeric key (`?0=1`): the canonical URL policy lower-cased the key, which `parse_str()` had turned into an integer. Browse pages and every route without its own canonical were affected.
- The module's French catalogue is now loaded: Omeka reads a module's `language/*.mo` only when the module registers it, and this one never did, so its admin screens stayed in English on a French admin. The compiled catalogue no longer declares a two-form plural rule, which clashed with core's three-form French rule and would have made Laminas refuse the merge on every French request.
- Item-set pages carry their `hreflang` alternates (on the clean URL), as the item-set sitemap already did; the two used to disagree.
- A video's `duration` is emitted only when `dcterms:extent` is an ISO 8601 time duration (`PT2M49S`), the check audio already used; any value starting with "P" ("Pages: 12", "PAL") used to pass.
- A periodical or containing place is read from the first *public* value, so a private first value no longer hides a public second one.
- A URI value with an empty label falls back to its URI, as one with no label did.
- A video's composed description drops an impossible day (`2022-02-30`) instead of reading it out.
- The README and the `StructuredData` docblock now say what the code does: on a resource page the JSON-LD `image`, like `thumbnailUrl`, is the record's own picture or nothing; only `og:image` falls back to the site's default share image.
- Uninstalling the module while it is inactive (which Omeka allows) now removes `files/iwac-seo-cache/`: the cache is deleted by path, as the generator service is not registered then. A failure is logged instead of silently ignored.
- An IndexNow network or TLS failure is logged by the drain job as an error. The Pinger used to swallow it and report "not sent", so the job's logging never ran.
- The citation blocks render nothing under a theme without a `common/citation` partial, instead of throwing. The module still relies on the theme for the panel and its script.
- A 304 from the citation downloads carries `Access-Control-Allow-Origin` like the 200 it stands for.
- A fresh cached sitemap is served without taking the rebuild lock, so crawlers reading the same document are no longer queued behind one another. A miss still rebuilds under the lock, and a reader that waits more than five seconds for someone else's rebuild now gets the previous copy instead of a 503.
- A cached item chunk past the first is served before its bound is checked, so it no longer costs a `COUNT(*)` on every request.
- `robots.txt` also disallows filtered or sorted item-set pages (`/s/*/item-set/*?`, clean `?page=` still allowed), any query on a record page (`/s/*/item/*?`, such as the theme's `?lr_page=` pager) and IwacSearch's `/discovery/health`.
- Housekeeping: a `SECURITY.md`; unused code removed (`ResourceValueReader::pageRange()`, `UrlsetWriter::now()`, `Hreflang::coveredSlugs()`, `SitemapGenerator::destroyCache()` and two unused dashboard strings); README, OPERATIONS and CLAUDE.md corrected where they contradicted the code (where the class maps live, the layout gap-fill's canonical, ISBN output, what uninstall removes, the CI jobs); `check-hreflang-pairs.php` no longer calls the deprecated `curl_close()`.
- CI: every action is pinned by commit SHA; Dependabot waits five days before proposing a release; the integration job runs on the Omeka S 4.2.1 release zip, checked against its SHA-256, instead of a tag checkout plus `composer install`; and the version check (`module.ini`, `CITATION.cff`, newest CHANGELOG release) runs on every push, not only at tag time. Releases carry a build-provenance attestation, signed in a job of its own.

## 1.5.0 — 2026-11-17

Found by checking the live citations of every item type on both sites.

- An Islamic-periodical issue titled after its periodical ("*Islam Info #721*") no longer repeats it: the citation begins with the periodical and number, and keeps the issue's theme when the title has one ("*Cohabitation pacifique : le remède de l'islam*").
- Videos and audio recordings carry their full release date in Chicago and MLA, as they already did in APA.
- Chicago and MLA describe the medium without brackets ("Photograph.", "Online video."); brackets after the title stay APA's.
- The English site renders YouTube's stored medium, "Vidéo sur le web", as "Online video".
- MLA presentations read "Event, date, place. Presentation.", with the host in the event's place when no event is recorded. They used to print a stray year and the host before the event.
- MLA theses end with the degree ("Thèse de doctorat."), as Chicago and APA already showed it.
- MLA writes "edited by Alice Degorce et al." without a comma. The French site elides "sous la dir. d'Alice" before a vowel.
- When the sole author is an organisation that also published the work (an International Crisis Group report), APA omits the publisher and MLA the author, so it is named once. Chicago still lists it in both places, as CMOS allows.

## 1.4.3 — 2026-11-17

- Fix the punctuation of a journal or periodical issue that has a number but no volume (*Cahiers d'études africaines*, for example). APA now reads "*Journal* (264), 879–895", without the comma before the parenthesis. Chicago now reads "*Journal*, no. 264 (2026)", with the comma it was missing before "no.". Citations with a volume are unchanged.

## 1.4.2 — 2026-11-15

- The Albani Zaria sermons page is paired across the two sites in the hreflang alternates (`sermons-albani-zaria` ↔ `albani-zaria-sermons`), so search engines link its French and English versions.

## 1.4.1 — 2026-10-29

- Fix a PHP 8.5 deprecation on every record page whose author, publisher or other linked record has no resource class: the JSON-LD looked that record's type up under a null array key. The output is unchanged.

## 1.4.0 — 2026-10-29

- Fix IndexNow never queueing a URL. The `api.*.post` events carry the Doctrine entity, which has no `siteUrl()` (Omeka turns the response into a representation only after they run), so every save was skipped. The URL is now built from the adapter's representation.
- A deleted record is pinged at the URL it had before the deletion: by `api.delete.post` Doctrine has cleared its id, so it is read at `api.delete.pre` and queued once the delete succeeds.
- An update that makes a record private is pinged too, so engines recrawl and drop it; its earlier visibility is noted at `api.hydrate.pre`.
- A static page is pinged on its own site, and not at all when that site is private, instead of at a default-site URL that does not exist.
- A failure to queue is logged with the URL and the exception, not only its message.
- IndexNow answers are told apart. An accepted batch is acknowledged as before, and a transient failure (no response, 408, 429, 5xx) still backs off and retries; any other refusal (403 key not verified, 422 URLs not of the host) is no longer resent four more times but counted as failed on the dashboard at once, with a warning in the job log naming the status and the key location. `scripts/drain-indexnow.php --retry-failed` re-queues those URLs once the cause is fixed. A 3xx, previously taken as success, is now a refusal.
- Nothing is queued or sent while the IndexNow key is malformed: the configuration form, the dashboard, the queue and the job now share one key definition (8–128 hexadecimal characters, the shape `/{key}.txt` serves).
- The dashboard's IndexNow line reads "failed (refused, or out of retries)" rather than "exhausted retries".
- The release workflow tests the tag before building it: strict Composer validation, the translation-template check, PSR-12, PHPStan and PHPUnit on PHP 8.4, as CI does. It no longer builds a zip from a commit whose checks fail, which is how 1.0.3 shipped before CI went red.
- Releases carry a SHA-256 checksum, `IwacSeo-<version>.zip.sha256`, beside the zip; the release notes say how to check it.
- The configuration form warns when this module's JSON-LD is on and a public site still carries Omeka's own JSON-LD embed — the 2–4 MB block on authority records whose truncation Search Console reported in 1.0.1 — and names each such site, so a new site or a reset setting no longer reintroduces it unnoticed. The fix is still Omeka's per-site **Disable JSON-LD embed** box.
- Share cards describe their picture: `og:image:alt` and `twitter:image:alt` carry the image's own alt text (the asset's, or the media's as Omeka resolves it, `media_alt_text_property` included), else the record's title; the site's default share graphic is described by its alt text or as the site, never as the record. `og:image:width` and `og:image:height` follow when the image is a file in Omeka's local store (read from its header, never fetched), so a preview can be laid out before the image loads.
- Every indexable public page asks for `max-image-preview:large`, so Google may show its scan or cover at full width in Search and Discover rather than as a thumbnail. The hint shares the robots meta with the page's directive (`index, follow, max-image-preview:large`) and is dropped wherever the page is `noindex` — a static-page override, a filtered listing, or the staging switch.
- Creative works state their licence in the JSON-LD: `license` is the record's RightsStatements.org statement, emitted as the URI `dcterms:rights` stores (`http://rightsstatements.org/vocab/InC-EDU/1.0/` …), with `dcterms:license`, a well-known Creative Commons label or free text handled as in DRE-SEO. Private values and records that state no rights get none.
- `isAccessibleForFree: true` marks a work IWAC serves — public full text, a public PDF, audio or video file, a photograph's image, or a video player — and is otherwise left out, never set to `false`, which Google reads as paywall markup. A book's or report's public cover image does not count.
- Languages are BCP 47 tags everywhere a tag is expected. `inLanguage` lists every language a record is in (it named only the first), read from the code the language record keeps in `dcterms:alternative`, else from the archive's French and English language names; Mooré, Kabyè, Dendi, Spanish, Italian, Slovene and Ewe reached `inLanguage` as their French names before (`Mooré`), and now as `mos`, `kbp`, `ddn`, `es`, `it`, `sl` and `ee`. A language with neither code nor known name is left out of the JSON-LD. `citation_language`, `DC.language`, Zotero RDF's `dc:language` and the CSL-JSON/RIS/BibTeX language take the same tag, falling back to the name; BibTeX gains `langid` for Italian, Spanish and Slovene.
- FAIR Signposting: item, media and item-set pages carry `<link>` elements and an HTTP `Link` header naming what to cite (`cite-as`, the page's canonical URL on the reader's site, never a DOI), the record's citation downloads and Zotero RDF (`describedby`, with their media types, while those endpoints are on), its schema.org type and `AboutPage` (`type`), its linked authors by ORCID iD, else authority URI, else IWAC page (`author`), its licence URL (`license`), its public PDF, image, audio and video files (`item`) and its item sets, or a media page's item (`collection`). Only public values, records and files are linked. The header joins any `Link` header another module set rather than replacing it, and is capped at 2 KB so the response headers stay inside nginx's FastCGI buffer; the head carries the full set.
- The citation downloads (`/cite/{id}/{format}`, `/cite/page/{id}/{format}`), unAPI's Zotero RDF and its format lists carry a strong `ETag`, the record's last change as `Last-Modified` (a page's own, for a page citation) and `Cache-Control: max-age=300, public`, and answer a conditional GET whose copy is current with `304`; `If-None-Match` is evaluated alone when present. The citation downloads also send `Access-Control-Allow-Origin: *`, so a script on another site (a reference tool, a reading list) can read them, as DRE-SEO's already allow.
- `citation_author`, `citation_editor` and `DC.creator` send "Family, Given" for a person whose authority record holds the names in its own fields, so Zotero files *Olivier de Sardan, Jean-Pierre* under "Olivier de Sardan" rather than "Sardan". A name known only as a label is sent exactly as written, inverted or not, so the module's guess at a split is never published as fact; institutions and single-word names are unchanged. A lone author whose two halves both contain a space keeps its label, which Zotero would otherwise read as two people. The citation record's creator arrays gain a `structured` key saying which split came from the record (additive for the theme).
- The citation meta tags are written from the same citation record as the "How to cite" panel, the downloads and the Zotero RDF, so they cannot disagree about a field. Two consequences: `citation_abstract` and `DC.description` give the abstract in the page's language, as the panel does, rather than the first one stored; and a media page, which is not a work, carries the Dublin Core tags only.

## 1.3.0 — 2026-10-26

- Requires PHP 8.4 or later (was 8.2). The live server runs 8.5; CI now tests 8.4 and 8.5, and lints and analyses at the 8.4 floor.
- Development dependencies move to PHPUnit 13 and PHPStan 2.3.2. The Omeka lifecycle integration test's helper is renamed, because PHPUnit 13 declares a final `TestCase::runLifecycle()`.

## 1.2.1 — 2026-10-23

- Install and upgrade load the module's classes through a PSR-4 loader scoped to `IwacSeo\`, instead of a hand-kept `require_once` list that a new dependency could fall off.

If an upgrade fails with `Interface "IwacSeo\Service\PingOutboxInterface" not found`, PHP is still running a previous release's `Module.php` (typically from OPcache with timestamp validation off): replace the whole module folder with this release, restart PHP, and retry **Upgrade**. Keep the module installed.

## 1.2.0 — 2026-10-23

- Cite static site pages: a new **"How to cite this page"** page block makes an online exhibit citable — Chicago / APA / MLA as a web page, BibTeX (`@online`) / RIS (`ELEC`) / CSL-JSON (`webpage`) at `/cite/page/{id}/{format}`, each language version citing its own title, URL and collection name. Authors, title and date are new *Citation* fields in Admin → SEO → Static pages, defaulting to `iwac_seo.citation.page.authors`, the page title and the page's creation day. The panel's "How to cite this page" heading needs IWAC-theme 2.29.0.
- Fix formatted citations: APA no longer runs a volume-less issue into its periodical (`*Al Mawadda*(48–49)`), French APA dates read `(2018, 7 décembre)`, date intervals read as dates in every style (`May–August 2009`) instead of raw ISO, MLA abbreviates months and puts the issue number before the date, and page ranges take an en dash.
- Fix exports: biblatex `@misc` keeps the publisher and a source-only URL, `@periodical` names the periodical as `title` and the issue as `issuetitle`, talks are `@unpublished` so `eventtitle`/`venue` print, known languages emit `langid`, and newspaper/magazine articles carry `entrysubtype`. RIS adds `CN` and `DB` and CSL-JSON `archive_location`, so every download files the accession as Zotero's call number.
- Emit `citation_publication_date` in Google Scholar's documented `2010/5/12` form; an interval cites its start.
- Invalidate the sitemap and queue IndexNow pings for item-set changes. Accept unAPI ids on `IWAC_SEO_PUBLIC_ORIGIN` behind a Host-rewriting proxy. The IndexNow cron script refuses non-CLI execution and no longer records an empty job when nothing is due.
- Correct stale configuration help text (no Dataset markup is emitted; bulk changes are batched, not skipped) and prune obsolete French entries. Keep the audit record and Search Console manifest out of the release zip.
- Disallow the query variants of the IwacSearch pages and of Omeka's browse routes in `robots.txt` (`iwac_seo.robots`), following Google's faceted-navigation guidance; landing pages, clean pagination and sitemap URLs stay crawlable.
- Citations are bilingual by the reader's site: the collection is *Collection Islam Afrique de l'Ouest* on the French site (`iwac_seo.citation.archive_names`), and `/cite/{id}/{format}?site={slug}` downloads link the reader's site and read in its language.
- A malformed `IWAC_SEO_PUBLIC_ORIGIN` no longer turns every public page into an error: it is logged and ignored, shown on the dashboard, and stops the IndexNow cron script. Media and site edits refresh the sitemap cache.
- Internal: the settings-backed IndexNow queue path is removed behind a `PingOutboxInterface`; `ZoteroRdf` serialises from the shared `CitationRecord`; month names live in one table; dashboard citation previews are built per language by the controller, with translated field labels; the Google auth action in the Search Console workflow is pinned to a commit.

See [REVIEW-2026-09.md](REVIEW-2026-09.md) for the review behind these fixes and the recommendations not yet acted on.

## 1.1.1 — 2026-09-10

- Fix installation and upgrades failing with `Class "IwacSeo\Service\PingRepository" not found`. Load the lifecycle dependencies explicitly because Omeka has not registered an inactive module's service autoloader.
- Add isolated installation and upgrade regression tests, including legacy pending-URL migration and repeated execution.

If the 1.1.0 upgrade failed, replace the module files with this release and retry **Upgrade**. Keep the module installed; do not uninstall it or remove its settings.

## 1.1.0 — 2026-09-10

- Preserve citation date intervals, combined issues, explicit thesis types, event details, original URLs, media kinds, editions and archive identifiers. Share public raw-value and locale selection; retain structured authority names.
- Correct whole-issue and audio typing, APA medium/degree placement, issue-without-volume rendering, long author lists and unsafe-link handling. Add bilingual admin citation previews and catalogue-gap diagnostics.
- Stop manufacturing upload timestamps. Use resource thumbnails, stable JSON-LD identities, language codes and corporate author types; remove obsolete SearchAction markup.
- Use one tracking/filter/pagination policy, with an optional trusted public origin. Keep staging noindex readable by crawlers. Include other-language static-page sitemaps and exclude noindex pages.
- Publish sitemap caches atomically, prevent invalidated builds from populating the cache, bound rebuild waits and stale fallback, propagate generation failures as 503, and enforce sitemap size limits. Default to 5,000-item chunks.
- Add a versioned, leased IndexNow database outbox with retries and an independent cron entry point. Newer edits survive older acknowledgements. Upgrade migrates the former pending-URL setting.
- Reject concurrent stale admin saves, validate page ownership and robots values, and label editor controls for assistive technology.
- Add an opt-in read-only Search Console GitHub workflow with short-lived OIDC credentials, bilingual sentinels, persisted observations, repeated-finding confirmation and summary/artifact reports. Offline tests require no Google credentials.

See [OPERATIONS.md](OPERATIONS.md) for upgrade, cron and Google/GitHub configuration. Earlier changelog entries describe historical behaviour; the date-padding and bulk-discard policies are superseded by this release.

## 1.0.5 — 2026-09-08

### Fixed

- **A video with no description of its own gets one composed from its
  record.** `description` is required of a `VideoObject`, and 310 of the
  1,790 videos hold no `dcterms:description`, `dcterms:abstract`,
  `bibo:abstract` or `bibo:shortDescription` — Search Console had flagged 199
  of them as *"missing field description"* and was adding more with every
  crawl, since the number only tracks how many it has visited. 1.0.4 declined
  to fill the field from the timecoded machine transcript, and still does.
  What it now emits instead is the record's own facts read out as one
  catalogue sentence in the page's language:

  > Enregistrement vidéo (2 min 49 s) publié par RTB - Radiodiffusion
  > Télévision du Burkina le 15 avril 2022, en français. Lieux : Burkina Faso.
  > Collection Islam Afrique de l'Ouest.

  Who made it, who published it, when (to the archive's own precision — a
  year stays "en 2022", not an invented day), how long it runs, in what
  language, where and about what, then the collection. Nothing is inferred.
  A record with any descriptive text keeps it verbatim, and one with no fact
  beyond its title gets no sentence rather than an empty one.
  `VideoDescription::compose()` was run against all 310 undescribed live
  records: every one yields a sentence, 142–238 characters long. Wording
  lives in an EN/FR string table like `CitationFormatter`'s, because the
  module's services have no translator; `StructuredData::forResource()`
  takes the page locale as a new trailing argument for it.

- **Omeka's generic file icon is no longer offered as a video's
  `thumbnailUrl`.** `MediaRepresentation::thumbnailUrl()` never returns
  null: a media whose file yielded no derivative — one of the DVD-digitised
  mp4s, item 15883 — is answered with `application/asset/thumbnails/video.png`,
  which 1.0.2's "only the item's own media" rule then published as a still
  from the video. It is a picture of nothing in particular, so a media
  without derivatives now yields no thumbnail (and `image` falls back to the
  site's share graphic, as it does for any resource without one). An asset
  assigned as the item's own thumbnail is honoured first, ahead of the primary
  media: it is the editor's explicit choice, and the one way to give such a
  record a thumbnail that is actually of it.

### Search Console, for the record

Of the six reports exported on 2026-09-08, three need no code: *Events*
"missing location" (4 URLs) and "missing startDate" (5) were last crawled in
June–July, before 1.0.3 retyped every event record `DefinedTerm`; *Videos*
"missing thumbnailUrl" (840) was crawled 17–22 August, before 1.0.2 added the
field, and has been falling since the 1 September recrawl. All three are a
"validate fix" away. "Missing uploadDate" (24) is the 30 DVD records with no
date in any property — a metadata gap, listed in 1.0.2. The 1,625 "server
error (5xx)" URLs are Bulk Export's retired `/s/{site}/resource/{id}.csv`
downloads: the module is uninstalled and Omeka 404s them, but the nginx rule
that once protected them still answered crawlers with `429` and
`Retry-After: 3600`, which is how a 404 shows up as a 5xx. That rule now
returns `410 Gone` (IWAC-docker), which is what makes a crawler drop a URL.

## 1.0.4 — 2026-09-03

### Fixed

- **`uploadDate` is now a date-time with a time zone.** Search Console rejected
  every video the module has published — 1,242 URLs crawled so far — twice over
  for the same value: *"incorrect date-time value"* (an error) and *"missing
  time zone"* (a warning). A NumericDataTypes timestamp is a date, and
  `uploadDate` is validated as a date-time, so `2021-08-21` becomes
  `2021-08-21T00:00:00+00:00`. UTC because the offset is a formality: the
  archive does not record what time of day a video went up, so any wall-clock
  time it names is invented, and UTC invents the least. The six records held to
  the year or the month are completed to the first of the period — `uploadDate`
  is required, and `datePublished` beside it still carries the precision the
  archive actually has. `Text::uploadDate()` runs the whole archive without a
  single unusable value.

- **Videos now say where they can be played.** Neither `contentUrl` nor
  `embedUrl` was ever emitted, which Search Console reports against every video
  page — 1,263 URLs so far, and the largest of the five outstanding issues. The
  two sources are disjoint and between them cover 1,789 of the 1,790 records:
  1,745 name their source in `fabio:hasURL`, all but two a YouTube watch page
  that becomes the `/embed/` player URL; the 44 digitised from DVD hold the
  video itself as an item media, whose file URL is the `contentUrl`. Only a
  media Omeka serves as `video/*` counts — `contentUrl` must point at content
  bytes, so a cover image is not a candidate and neither is a private media —
  and a source that resolves to no player (the collection's one SoundCloud
  track, one Wayback capture) yields nothing rather than a link Google cannot
  play.

Two issues in the same report are **not** code defects and are left alone. 30
records carry no date in any property, so there is no `uploadDate` to normalise;
310 carry no description, abstract or short description, and the only other text
they hold is a timecoded machine transcript — thin auto-generated boilerplate is
what the guidelines warn against, so the module does not invent one. Both are
metadata gaps to fill in Omeka.

### Changed

- **The string extractor emits portable references and skips `.integration`.**
  `#:` paths were written with the OS's own separator, so `composer i18n:check`
  could never pass on Windows: the template differed on every line without a
  single string having changed. They are now always forward slashes. The
  extractor also walked `.integration/` — the gitignored Omeka S checkout that
  CI's integration job creates and that a local integration run needs — and
  swept several thousand of Omeka's own strings into the module's template.

## 1.0.3 — 2026-09-01

### Changed

- **Event authority records are typed `DefinedTerm`, not `Event`.** Search
  Console reported eight further issues against them — `endDate`, `offers`,
  `eventStatus`, `performer` and `organizer` missing on 104 items each,
  `location.address` on 97, `description` on 95, `image` on 6. Only the address
  is an error; the rest are warnings. But the decisive line is Google's
  eligibility rule, not the field list: the feature is for events *"bookable to
  the general public"*, and *"events that require a membership, or invitation
  prior to purchasing the ticket or attending the event are ineligible"*.

  All 243 of these records carry `dcterms:type: "Notice d'autorité"`. They are
  historical congresses and conferences — a 1997 OJEMAO congress, a 2000–2001
  conference of Muslim intellectuals in Burkina Faso — that nobody can book,
  attend or buy a ticket for. They are ineligible by the guideline however
  complete their metadata becomes, so the type could only ever cost 97 errors
  and some 500 warnings in exchange for a rich result that cannot appear.

  This is the test 1.0.2 applied to `Review` — not "is this record complete?"
  but "can this type ever be satisfied?" — and events fail it for a stronger
  reason: not missing data, but a feature meant for something else. What they
  are is what the archive already calls them and what class 244 (subject
  authority files) already uses. `name`, `description`, `url` and the 115
  Wikidata `sameAs` links that do the actual entity-resolution work are
  untouched.

- **A conference paper's `isPartOf` is now the event's URL, or nothing.** The
  `Event` node 1.0.2 completed here was out of range twice over: schema.org's
  `isPartOf` ranges over **CreativeWork or URL**, so an `Event` never belonged
  in it, and the event was ineligible besides. Six of the nineteen papers name
  a linked event record and keep the cross-link as its URL; the ten holding
  only a literal title now emit nothing, a name Google cannot dereference not
  being worth a range violation.

  1.0.2 completing that node was what would have exposed those nineteen pages
  to the Event validator in the first place, so this closes a door that release
  had opened.

`StructuredData`'s `Event` branch is kept, including the interval handling
added in 1.0.2: `class_types` is overridable in `config/local.config.php`, and
an installation whose events genuinely are bookable wants that shape.
`Text::dateRange()` and its tests stay for the same reason.

Swept across all 262 records of both classes: **no `Event` node is emitted
anywhere.**

## 1.0.2 — 2026-09-01

### Fixed

Six rich-result errors in Search Console, all of them in this module's own
JSON-LD, covering **1,091 flagged URLs**. Verified by running `StructuredData`
against the live archive record behind every one of them.

- **`thumbnailUrl` was missing from all 1,790 videos** (989 flagged so far, and
  climbing daily — it is the largest of the six). `image` was being emitted and
  is not a substitute: schema.org requires `thumbnailUrl` on a `VideoObject`.
  It is now taken from the item's own media and **only** from there. `image`
  may honestly fall back to the site's default share graphic, because a share
  card needs some picture; `thumbnailUrl` may not, because it asserts that the
  picture depicts the video. `HeadMetadata::resourceImage()` therefore splits
  into `resourceThumbnail()` (own media, or null) plus that fallback at the one
  call site that wants it. 1,788 of 1,790 videos now carry one.

- **An `Event`'s `startDate` was rejected as "not ISO 8601" whenever the record
  held an interval.** 55 of the 243 event records do — `2000/2001`,
  `1979-11-04/1981-01-20` — which schema.org expresses as `startDate` +
  `endDate`, not as one value. `Text::dateRange()` splits them, and drops
  either side that is not a plain ISO date instead of passing it through: a
  date a validator cannot read invalidates the node around it, so none is
  better than one. Only one such URL had been flagged; the other 54 were
  waiting to be crawled.

- **A conference paper's `isPartOf` event had neither `startDate` nor
  `location`.** A validator reads a nested node as a full `Event`, not as a
  reference to one, so it wants an Event's required fields — and the paper
  knows both: its `dcterms:date` is when the event happened and its
  `dcterms:provenance` is where (Berlin, for a talk at the ZMO Open Day). This
  was most of the "missing startDate" and "missing location" reports, which
  named communication records that contain no `Event` of their own.

- **Book reviews are no longer typed `Review`.** Google's review snippet
  requires `reviewRating.ratingValue`, and an academic book review awards no
  score — so `Review` could only ever be reported invalid, and supplying the
  missing `itemReviewed` would have traded "missing itemReviewed" for "missing
  reviewRating" on the same 12 URLs. `fabio:BookReview` (class 178) now maps to
  `ScholarlyArticle`, which is what a book review in a journal is, with the
  reviewed book in `schema:about` from `bibo:reviewOf` — present on all 19
  review records. The citation side is untouched: the Zotero/Highwire kind
  stays `review`, since Zotero has an item type for it and Google does not.

Net: **1,051 of the 1,091 flagged URLs** now satisfy every required property.

### Known data gaps

The remaining 40 are missing metadata in the archive, not markup this module
can generate, so they are listed rather than papered over. Filling any of them
makes the record valid on the next crawl with no code change:

| gap | items |
|---|---|
| Event with no `dcterms:date` (13) | 126, 147, 199, 200, 203, 204, 206, 15616, 23519, 23536, 23585, 23651, 67433 |
| Event with no `dcterms:spatial` (2) | 186, 15773 |
| Audiovisual with no date at all (23) | 15852–15893, a single accession of DVD recordings |
| Audiovisual with no media, so no thumbnail (2) | 78275, 78278 |

`Event` and `VideoObject` are kept on these records even so — 230 of 243 events
and 1,760 of 1,790 videos do satisfy the requirements, so the types earn their
place. That is the same test `Review` failed and the reason it was dropped: not
"is this record complete?" but "can this type ever be satisfied?".

## 1.0.1 — 2026-08-31

### Fixed
- **The layout gap-fill made every query permutation its own canonical page.**
  `applyGlobals()` filled a missing canonical with `serverUrl(true)` — the URL
  *including* its query string — for any route no phase-1 listener claimed.
  `/s/{site}/search` is IwacSearch's controller, so that is exactly what
  happened there: each facet combination emitted a self-referential canonical
  declaring itself a distinct page worth indexing, and, because `applyBrowse()`
  never ran, none of them carried the `noindex, follow` that the browse routes
  pair with a self-canonical. Search Console has 1,306 URLs from that crawl
  space in its structured-data report, all of them variants of one page.

  Unclaimed routes now canonicalise to the query-less URL and mark a
  query-carrying variant `noindex, follow`. The browse listener keeps its
  self-referential canonical — page 2 of a listing is a real page in a series
  and must not collapse onto page 1 — so the two rules now sit side by side,
  each with the reason it differs from the other. `og:url`, previously re-derived
  from `serverUrl(true)`, now mirrors whatever canonical was written, so a share
  of a filtered page can no longer claim an identity the canonical disowns.

  The query test moved to `Text::withoutQuery()`, which both call sites share.

### Not a code change, but the release this belongs with

The Search Console report that prompted this release had a second, larger cause
with no code in it. Every public resource page also carried a
`<script type="application/ld+json">` in the page body holding Omeka's full API
representation of the resource (`@context: /api-context`). Omeka S core puts it
there — `application/Module.php` attaches
`AbstractResourceRepresentation::embeddedJsonLd()` to `view.show.after` and
`view.browse.after` on the Item/ItemSet/Media controllers, "for the purpose of
machine-readable metadata discovery".

At IWAC's scale that block is 157 KB on an ordinary item (it carries the whole
OCR text), 25 blocks / 507 KB on a browse page, and **2.2–3.9 MB on an authority
record**, where the representation's `@reverse` enumerates all ~13,000 items
that link to it. Google truncates it, and the cut landing at a different byte
offset per `?page=N` is exactly why one URL family produces four different
"unparsable structured data" messages in Search Console (48 × missing `}`,
4 × missing `:`, 2 × missing `,` or `}`, 1 × missing `,` or `]`).
validator.schema.org, which has no size cap, parses the same page cleanly:
13,398 objects, zero errors, one `UNKNOWN_JSONLD_CONTEXT` warning.

Core gates it on one per-site checkbox — **Admin → Sites → … → Settings →
General → "Disable JSON-LD embed"** (`disable_jsonld_embed`) — **ticked on both
`afrique_ouest` and `westafrica` on 2026-08-31**. Nothing on the site consumed
the embed (no theme or module JS reads `ld+json`), the same data is still served
at `/api/items/{id}`, and Zotero import here goes through unAPI and the citation
meta tags this module emits. Measured on the live site immediately after:

| page | before | after |
|---|---|---|
| `item/67396` (authority record) | 2,313,338 B | 103,622 B |
| `item/10563` (publication issue) | 362,588 B | 205,100 B |
| `/item` (browse, 25 results) | 564,994 B | 57,258 B |

What remains on a resource page is this module's own JSON-LD — the schema.org
`@type` for the resource class plus a `BreadcrumbList`, ~350 and ~500 bytes in
`<head>` — which is the only structured data Google could ever have used for a
rich result anyway.

## 1.0.0 — 2026-08-26

First stable release. The module has run islam.zmo.de's SEO, citation and
sitemap layer since 0.1.0; 1.0.0 records that its settings,
its `iwac_seo.*` configuration keys and its public routes (`/sitemap.xml`,
`/robots.txt`, `/unapi`, the citation endpoints) are now a compatibility
promise rather than a moving target. Changing any of them incompatibly needs a
major bump from here on. Nothing else about the module changes at 1.0.0 beyond
what is listed below.

### Fixed
- **Two pages emitted no `hreflang` alternates and a third advertised one that
  404s.** `audiovisuel` / `audiovisual` (Vidéos et enregistrements / Video and
  recordings) had no row in `page_pairs`, so neither side linked to the other;
  and the row for `press-language` named a French page `language-presse` that
  does not exist — the live slug is `langue-presse` — so the English page
  advertised an alternate that leads nowhere while the French one advertised
  nothing. Regenerated from the Internationalisation module, which had all
  three pairings recorded correctly: the table was wrong, not the site.

  Worth noting for how the table is maintained: 0.10.0 verified all 37 pairs
  against that module on 24 August, and this drift was present two days later.
  A generated table with a weekly job behind it is the right shape for
  something that goes stale on a timescale like that.

- **The coverage report marked as covered the one page it should have flagged
  loudest.** `hreflangGaps()` asked only whether a page's slug appeared
  somewhere in `page_pairs`, so a row naming a counterpart that no longer
  exists counted as coverage — the stale row concealed the page it broke.
  `press-language` was therefore absent from the dashboard's list precisely
  because it had a row, while the two genuinely unpaired pages were reported.

  The report now distinguishes the two failures and lists the worse one first:
  **broken alternate links** (paired with something that is not a public page,
  so the alternate 404s — worse for search engines than emitting none) and
  **pages with no pair** (which correctly emit nothing). Deciding this needs
  both sites' pages in hand, since whether a counterpart resolves is a question
  about the *other* site, so the dashboard now loads them before judging
  either. `Hreflang::partnersFor()` exposes what to check; `Hreflang` itself
  stays pure config, with no lookup added to any page render.

## 0.10.0 — 2026-08-24

### Fixed
- **`hreflang` alternates were missing on 20 pages and broken on one.** The
  `page_pairs` table had drifted from the site: `collection-overview`,
  `explore`, `browse`, `references`, `secularism`, the six country pages and
  every visualisation page had no entry, so they emitted no cross-language
  alternate at all. Worse, `sentiment-analysis` was mapped to a French
  `sentiment-analysis` page that does not exist — the real slug is
  `analyse-sentiment` — so that page advertised an alternate that 404s, which
  is worse for SEO than advertising none. All 37 page pairs on both sites are
  now covered and verified against the Internationalisation module's own
  mapping.

### Removed
- **16 dead `page_pairs` rows.** `news`/`nouvelles`, `map-browse`/`carte`,
  `article`, `book`/`livre`, `iwac-chatbot`, `sub-collections`,
  `submit-a-reference`, `digital-humanities-ai`, `iwac-keyword-explorer`,
  `spatial-network-visualisation` and the six `visualisations-XX` country
  pages named pages that no longer exist on either site. They were inert —
  `pairFor()` only matches slugs that actually render — but they made the
  table half fiction, which is how the wrong `sentiment-analysis` row stayed
  hidden in it.

### Added
- **`page_pairs` is now generated rather than hand-maintained.** The
  Internationalisation module already records each page's counterpart and the
  REST API exposes it as `o-module-internationalisation:related_page`, so that
  module is the only place a pairing is authored and the committed table is a
  build product. `composer hreflang:fix` regenerates it;
  `composer hreflang:check` audits it and fails on three kinds of drift —
  pairs the module records that the table omits, rows that contradict it, and
  rows naming pages that no longer exist. Output is sorted and aligned
  deterministically, so regenerating an already-correct table rewrites
  nothing.

  `Hreflang` itself deliberately does not read the module at request time: it
  stays pure config, with no API or database access on a page render. Making
  the table a generated file gets the single source of truth without paying
  for a lookup on every page.

- **The `hreflang drift` workflow keeps it current by itself.** Adding or
  renaming a page invalidates the table, and nothing in this repository
  changes when that happens, so a push-triggered job would never fire when the
  damage is done. The workflow regenerates the table weekly and opens a pull
  request if anything moved — a pull request rather than a push to main,
  because the table drives what search engines are told about every page, and
  onto one fixed branch so a weekly cron cannot accumulate a pull request per
  Monday for the same drift. It also audits, without rewriting, any PR that
  touches the table. Since the module is developed without PHP available, the
  regeneration has to happen in CI to be useful at all. Kept out of
  `composer check` and `ci.yml` so a live-site dependency can never fail an
  unrelated code PR.

## 0.9.0 — 2026-08-05

### Added
- **Real Omeka/Laminas integration coverage.** A dedicated PHP 8.5 CI job
  installs Omeka S 4.2.1, loads the application vendor before the module's
  development vendor, and exercises `CitationMeta`, `ZoteroRdf`, `HeadMetadata`,
  service/controller manager wiring and public-route matching against the real
  framework classes. The fast unit suite still uses its deliberately narrow
  shims; no Laminas or PSR package is added to the module.

- **The licence is now actually distributed.** `composer.json` and the README
  had declared GPL-3.0-or-later since the beginning, but no `LICENSE` file was
  ever committed, so GitHub reported the repository as unlicensed and no copy
  carried its terms. Adds the full GPL-3.0 text.
- **`CITATION.cff`.** Citation File Format 1.2.0 metadata with ORCID and
  affiliation, so GitHub renders a "Cite this repository" button and emits APA
  and BibTeX. Fitting for a module whose subject is citation metadata.
- **Releases ship an installable zip.** `.github/workflows/release.yml` builds
  `IwacSeo-<version>.zip` with `git archive --prefix=IwacSeo/` on a `v*` tag,
  which both honours the export-ignore rules and gives the top-level folder the
  name the namespace requires — GitHub's own source archives name it after the
  repository and are therefore not installable. The job cross-checks the tag
  against `config/module.ini` and `CITATION.cff`, asserts that no development
  file leaked into the zip, draws release notes from this changelog, and can be
  run manually to rehearse the packaging without publishing anything.

### Fixed
- **Development files no longer leak into distributed archives.** `CLAUDE.md`
  and `phpunit.integration.xml.dist` were both missing from the export-ignore
  list — the latter because it was added after the list was last reviewed —
  and appeared in the output of `git archive` and `composer archive`.
- **Open Graph metadata now works with Omeka's HTML5 doctype.** Laminas View
  2.x rejects `HeadMeta::setProperty()` unless the doctype is RDFa, while Omeka
  configures HTML5 and Open Graph requires `property="…"`. `HeadWriter` now
  retains the public helper path where supported and uses the helper's public
  container as the compatibility path, including repeated locale alternates.

## 0.8.0 — 2026-07-31

### Changed
- **Sitemap policy now depends on a narrow repository contract.**
  `SitemapRepositoryInterface` keeps Doctrine behind the production adapter and
  lets the generator be tested in memory: child-chunk selection, homepage/menu/
  unlisted-page ordering, URL encoding, image URLs and reciprocal hreflang links
  now have direct regression coverage.
- **CI metadata and dependency downloads are hardened.** Composer metadata is
  validated strictly, its download cache is shared across jobs with
  `actions/cache@v5`, workflow permissions are read-only, superseded runs are
  cancelled and both jobs have explicit timeouts. The test matrix remains PHP
  8.2–8.5, covering both the declared floor and the production runtime.
- **CI runs the whole of `composer check`.** A second `quality` job adds the
  PSR-12 check, PHPStan (level 6) and the translation-template freshness gate,
  which were declared in 0.7.0 but enforced nowhere — a green build previously
  covered only `php -l` and PHPUnit. Its steps run independently of each other's
  failures, so one push reports every category at once. `actions/checkout` moved
  v4 → v7 (Node runtime; the v7 fork-PR restriction applies to
  `pull_request_target`/`workflow_run`, neither of which this workflow uses).
- **PHP 8.5 added to the test matrix.** It is what islam.zmo.de runs, so the
  deployed version was the one version never tested. The matrix now spans the
  declared floor (8.2) to production (8.5).
- **`phpstan.neon.dist` rewritten for PHPStan 2.x.** The configuration had never
  been executed and did not work: its ignore patterns matched 1.x message
  wording, so five of six matched nothing and — with `reportUnmatchedIgnoredErrors`
  defaulting to true — became errors in their own right. Ignores are now keyed by
  error identifier, and `tests/Stub/omeka-laminas.stub` declares the seven Omeka
  and Laminas supertypes the module extends, because "extends unknown class" is
  the one error PHPStan refuses to let `ignoreErrors` suppress; without it those
  files would have had to leave analysis entirely via `excludePaths`.
- **PHP_CodeSniffer bumped to `^4.0`** (4.0.1), which needed no ruleset changes
  and found nothing to fix — 75 files, zero errors. 4.0 removes the JS/CSS and
  MySource standards, splits `PSR12.Files.FileHeader.SpacingAfterBlock` into
  several error codes, and drops the old array-property and
  `@codingStandardsIgnore` syntaxes; this ruleset uses none of them, and its two
  exclusions name whole sniffs rather than error codes, so the split passed
  straight through.
- **PSR-12 conformance.** `PSR12.Files.FileHeader` is excluded, with a rationale:
  every file opens `<?php` / `declare(strict_types=1);` / docblock, where the
  standard wants the docblock first, and the house order is uniform across ~80
  files. `PSR1.Classes.ClassDeclaration.MultipleClasses` is excluded for
  `tests/Shim/omeka.php`, which declares its stand-ins in one file on purpose.
  The remaining 13 findings are fixed: two multi-line conditions reflowed, a
  wrapped call joined, a stray blank line after a class brace removed, and two
  `foreach ([…] as $x)` literals hoisted to named arrays.

### Fixed
- **JSON-LD no longer changes escaping for the shared `HeadScript` helper.** The
  `noescape` exception is attached only to each `application/ld+json` entry;
  scripts appended later by the theme retain Laminas's normal escaping.
- **The translation template no longer goes stale when a string merely moves.**
  `#:` references now carry the file path alone; with line numbers, deleting one
  blank line in `SeoController.php` shifted six references and failed
  `composer i18n:check` without a single msgid changing. Since the module is
  developed without PHP, regenerating is not a local one-liner, so a gate that
  fired on layout rather than content cost a CI round trip each time. It now
  fails when the set of translatable strings actually changes.
- **`CitationFormatter::creators()` documented the wrong parameter type** —
  `@param array<string,mixed> $record` against a native `CitationRecord`, left
  behind when 0.7.0 gave the record a type.
- **`StructuredData::links()` had an unparseable `@return`.** The `@type` key in
  the array shape needs quoting; unquoted, the whole docblock was discarded, so
  the method's return type was untyped as well.
- **`View\Helper\Citation` injected `CitationExport` and never read it.** The
  helper only ever touches `CitationExport::FORMATS` statically. Dropped from the
  constructor and the factory.

### Added
- IWAC configuration-contract tests: the schema.org and citation class maps
  must stay aligned across all 19 known resource classes (including all nine
  reference classes), hreflang page pairs must be complete and unique, sitemap
  chunks must respect the 50,000-URL protocol limit, and runtime Composer
  dependencies may not duplicate Omeka's Laminas/PSR packages.
- `phpstan-baseline.neon`, recording the 59 findings that predate analysis being
  enforced — 56 missing array value types, plus three deliberate calls: a return
  type that could be tightened only by also removing a caller's guard, a
  defensive `??` that is unreachable only because two const tables agree, and an
  unresolvable template type that follows from an untyped array. Level 6 applies
  in full to new and changed code; the baseline is a ledger to shrink.
- `CLAUDE.md`, recording the constraints that are not visible from the tree —
  no PHP or Composer in the development environment, the class-id dispatch rule,
  the `module.config.php` / `instance.config.php` split, and the head-metadata
  write ordering.

## 0.7.0 — 2026-07-25

A structural refactoring release: no new features, no change to what any page,
sitemap or export produces. It follows the second full-codebase review (see
`ROADMAP.md`), which targeted implicit contracts, classes carrying several
concerns, and the citation vocabulary spread across seven const tables.

### Added
- **French translation.** `language/fr.po`/`fr.mo`, plus a regenerated
  `template.pot` — the previous template covered 30 of ~80 translatable
  strings, and no catalogue shipped at all. Two dependency-free scripts under
  `.github/scripts/` extract and compile them (`composer i18n`).
- **`Module::upgrade()`.** Defaults introduced after a site's first install
  (`iwac_seo_sitemap_ttl`, `iwac_seo_noindex_browse`) previously never reached
  that site. The hook applies any that are still unset, and never overwrites an
  administrator's value.
- `.editorconfig`, a PSR-12 `phpcs.xml.dist` and a `phpstan.neon.dist`, runnable
  via `composer lint` / `composer analyse`.

### Changed
- **Citation kinds are a `CitationKind` enum.** The CSL, BibTeX, RIS, Zotero
  item-type, part-of-work and authority-record tables were facets of one closed
  vocabulary spread over five classes, with `ENTITY_KINDS` copied verbatim in
  two. A single `CitationKindMap` service replaces the raw array + default
  threaded through four factories — which had already drifted, `ZoteroRdf`
  falling back to `null` where the others fell back to `'item'`. A `class_kinds`
  typo now degrades to the default instead of producing a kind nothing handles.
- **The citation record is a `CitationRecord`** (with `Creator` and
  `IssuedDate`), replacing an `array<string,mixed>` whose twenty-key shape was
  documented in five docblocks and enforced nowhere. The array form remains at
  the one boundary that needs it: `toArray()` is what the view helper hands the
  theme, so **the theme contract is unchanged**.
- **`SitemapGenerator` split** into `SitemapRepository` (the DBAL queries),
  `UrlsetWriter` (the XML) and `XmlCache` (the TTL cache), leaving policy. Builds
  return a `SitemapDocument` carrying its own generation time, replacing the
  `lastModified()` side channel the controller read off the shared service.
- **`HeadWriter` extracted from `HeadMetadata`**, isolating the module's one
  piece of request-scoped mutable state (the applied-signal set spanning the
  action and layout render passes) with a documented lifetime.
- **`PingQueue` extracted from `Module`**, which carried ~65 lines of IndexNow
  policy in the bootstrap class and had to expose its flood cap publicly so the
  job could agree with it.
- **`SettingsGate` replaces the `SettingsReader` trait**, which read an
  undeclared property and so could not be used from a factory — the reason the
  citation view helper's factory carried a hand-synced copy of the truthiness
  rule.
- Instance data (class maps, page translations) moves to
  `config/instance.config.php`; `module.config.php` is wiring only.
- Sitemap cache keys are namespaced by site id, so changing `default_site` no
  longer serves the previous site's XML until the TTL expires.

### Fixed
- A bulk import ran a cache glob-and-unlink cycle **per saved item**; cache
  clearing is now debounced per request.
- `changefreq` and `priority` were interpolated into the sitemap unescaped.
  Config-sourced, so not exposure — but a config edit could have emitted
  unparseable XML.
- `PageSeoStore` re-read and re-decoded the whole page-override map on every
  call; `Hreflang` linear-scanned 33 page pairs on every page render.
- Release tarballs shipped `tests/`, `.github/` and `phpunit.xml.dist`.

### Internal
- Removed: an unused `$locale` parameter, a form action set in both controller
  and view, unreachable null branches, and `method_exists()` guards on
  already-typed representations.
- Deduplicated: the `lang`-helper workaround (twice), guarded `siteUrl()`
  (seven times), the resource-class-to-id dance (eight times), the page-range
  rule (twice), and the controllers' response plumbing (three times).
- Tests: 47 → 103, now covering the sitemap XML writer and cache, the settings
  gate, the ping queue, the kind vocabulary and creator-name splitting. A
  bootstrap with guarded Omeka shims makes those reachable at all. CI validates
  `composer.json`, caches downloads, and fails when the translation template is
  out of date.

## 0.6.0 — 2026-07-12

A refactoring & hardening release (see `ROADMAP.md` for the full plan).

### Added
- **Image sitemap**: the items sitemap now carries an `<image:image>` entry per
  item (the primary media's large thumbnail) for Google Images. Config-gated
  via `iwac_seo.sitemap.include_images`.
- **hreflang coverage report** on the admin dashboard: public static pages
  missing from the `page_pairs` map are listed, so drift is caught the moment
  a page is added or renamed.
- **IndexNow on removal**: deleting an item/page now also pings IndexNow so
  engines recrawl and drop the URL.
- **Asset picker** for the share-image column of the static-page SEO table
  (Omeka's own `common/asset-form`), replacing the raw asset-ID input.
- **HTTP caching** on sitemap responses: `Cache-Control: public, max-age=<ttl>`
  and `Last-Modified` from the server-side cache file.
- **Test suite + CI**: PHPUnit coverage for the citation formatter/exports,
  hreflang resolution and text utilities; GitHub Actions runs syntax checks
  and the suite on PHP 8.2–8.4.

### Changed
- The sitemap cache is invalidated when an item or page changes, so new
  content appears on the next crawl instead of after the TTL.
- `og:locale` is emitted in `language_TERRITORY` form (previously a bare
  site locale like `fr` could slip through).
- The IndexNow key is validated against the `/{key}.txt` route constraint in
  the config form, and the dashboard warns when a stored key can never be
  served.
- The ping throttle window is only stamped after a successful job dispatch.
- Dashboard counts use `COUNT(*)` queries; `sitemap-items-1.xml` no longer
  pays a bound-checking count query.
- Internal consolidation: one `SiteResolver` service (default-site lookup +
  host URL), one `SettingsReader` trait, and a widened `ResourceValueReader`
  trait replace ~10 duplicated private helpers across services/controllers.
- Uninstall now removes the sitemap cache directory.

### Removed
- Dead code: `PageSeoStore::set()`, `CitationFormatter::publisherYear()`'s
  unused parameter, the vestigial per-page `jsonld` override, the unused
  `ext-dom` requirement.

## 0.5.1 — 2026-06

- Show editors in citations; fix Zotero book typing.

## 0.5.0 — 2026-06

- Register the "How to cite" resource page block; fix FR date/locale in
  citations.

## 0.4.0 — 2026-05

- Item-page citation data + BibTeX/RIS/CSL-JSON exports at `/cite/{id}/{format}`.

## 0.3.0 — 2026-05

- unAPI endpoint serving Zotero RDF for primary sources; Sujet + Couverture
  spatiale as Zotero tags.

## 0.2.x — 2026-04

- Adaptation of the module from DRE-SEO into IWAC SEO.
- Bilingual hreflang alternates, `og:locale:alternate`, sitemap `xhtml:link`
  alternates; site selector for static-page SEO; photograph pages typed as
  Zotero artwork.

## 0.1.0

- Initial module (DRE SEO): meta tags, Open Graph/Twitter cards, canonical
  links, schema.org JSON-LD, citation meta tags, XML sitemap, robots.txt,
  Search Console verification, IndexNow ping.
