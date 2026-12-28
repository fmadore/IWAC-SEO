# IWAC SEO

Search-engine optimisation and XML sitemap for the **Islam West Africa Collection
(IWAC)** Omeka S instance ([islam.zmo.de](https://islam.zmo.de/s/afrique_ouest/page/accueil)).

The site ships almost no SEO metadata out of the box: pages have a `<title>` but no
description, no Open Graph / Twitter cards, no canonical link, no structured data, no
Google Search Console verification, and there is no `sitemap.xml` or `robots.txt`. This
module fills all of that in — **manually for static pages, automatically for every
resource page** — and adds a sitemap, a robots file, and an optional IndexNow ping.

It is self-contained, with no third-party runtime Composer dependencies or theme edits. Version 1.1 adds a durable IndexNow outbox table. See [operations and migration](OPERATIONS.md) for the server cron and optional Search Console workflow.

> **IWAC is bilingual.** The same collection is published as two Omeka sites —
> `afrique_ouest` (French, the default the host root redirects to) and `westafrica`
> (English). The module resolves the current site at request time, so every signal
> (site title, locale, **self-referential** canonical, breadcrumbs) is emitted in the
> right language, and each page advertises its other-language counterpart via
> `rel="alternate" hreflang`. See [Bilingual SEO](#bilingual-seo-hreflang).

---

## What it does

| Area | Detail |
|---|---|
| **Public URLs** | Item and item-set pages are addressed by their IWAC identifier (`/afrique_ouest/item/iwac-article-0000123`), and the two IWAC sites are served without Omeka's `/s/` prefix. Every old URL answers with one `301` to the new one. Both switchable. See [Public URLs](#public-urls). |
| **Meta tags** | `<title>`, `<meta name="description">`, canonical link on every public page. |
| **Open Graph / Twitter** | `og:title/description/image/type/url/site_name/locale` + `twitter:card/title/description/image/site` so shared links render a rich preview. Every indexable page also carries `robots: max-image-preview:large`, so Google may show its image at full width in Search and Discover rather than as a small thumbnail (dropped on `noindex` pages). |
| **schema.org JSON-LD** | Per-resource structured data typed from the resource **class** (Person, Place, Organization, DefinedTerm, NewsArticle, PublicationIssue, the scholarly reference types, VideoObject …), plus `WebSite` on the home page and `BreadcrumbList` on resource pages. |
| **Citation metadata (Zotero)** | Highwire Press `citation_*` + Dublin Core `DC.*` `<meta>` tags so the **Zotero Connector**, Google Scholar, Mendeley and other reference managers capture each item as a properly-typed reference (newspaper article, magazine issue, journal article, book, chapter, thesis, report, blog post …), written from the same citation record as the "How to cite" panel. |
| **FAIR Signposting** | Item, media and item-set pages point machines at what to cite (`cite-as`), the record's citation downloads and Zotero RDF (`describedby`), its schema.org type, authors, licence, files and collections — as `<link>` elements and as an HTTP `Link` header. See [FAIR Signposting](#fair-signposting). |
| **unAPI (Zotero RDF)** | Primary-source items also advertise a `/unapi` endpoint serving **Zotero RDF**. Zotero prefers unAPI over the meta tags, so it imports a fuller record — the call number (*Cote*) from the `iwac-` identifier, single-field institutional creators, and Sujet + Couverture spatiale as tags. |
| **Page citation tools** | A **"How to cite this page"** page block for static pages (online exhibits): the same panel and downloads (`/cite/page/{id}/{format}`), cited as a web page, with author, title and date set on the static-page screen. See [Static-page citations](#static-page-citations--how-to-cite-this-page). |
| **Item-page citation tools** | A **"How to cite"** resource page block — a formatted **Chicago / APA / MLA** reference (switchable, copy-to-clipboard) plus **BibTeX / RIS / CSL-JSON** downloads at `/cite/{id}/{format}` (cacheable: ETag, Last-Modified, 304) and the Zotero-RDF link for eligible kinds. Placed via the theme's *Configure resource pages* screen; the theme renders the UI (its `common/citation` partial) via the `iwacCitation` view helper, and this module owns the data. Replaces the BulkExport block for single-item exports. |
| **og:image** | The large thumbnail of the item's primary media (the page scan / cover); falls back to a site-wide default share image. With it, `og:image:alt` / `twitter:image:alt` — the picture's own alt text as Omeka resolves it, else the record's title (the default image is described as itself or as the site, never as the record) — and `og:image:width` / `og:image:height` when the file sits in Omeka's local store, read from its header so a card can be laid out before the image loads. |
| **XML sitemap** | `/sitemap.xml` index → `/sitemap-pages.xml` (and `/sitemap-pages-{site}.xml`), `/sitemap-item-sets.xml`, `/sitemap-items-{n}.xml` (5,000 items per file by default). Public resources only, with `<lastmod>`, `<changefreq>`, `<priority>`. Cached. |
| **robots.txt** | `/robots.txt` disallowing `/admin`, the query variants of the search and browse pages (facets, filters, sorts — clean pagination stays crawlable; `iwac_seo.robots`), and pointing crawlers at the sitemap. The staging switch uses page-level `noindex`, which crawlers can fetch. |
| **llms.txt** | `/llms.txt` ([llmstxt.org](https://llmstxt.org/)): a short Markdown guide for AI agents — what the collection is, how to read it (French material, uneven coverage, withheld full text, AI-generated fields), and links to the MCP server, the Omeka API, IIIF, the citation exports and the Hugging Face dataset. The words are instance data (`iwac_seo.llms`); the sitemap link is dropped while the sitemap is off. 404 when unconfigured. |
| **Google Search Console** | Paste the verification snippet in the module config; the `<meta name="google-site-verification">` tag is injected site-wide. |
| **IndexNow ping** | Optionally notifies Bing/Yandex when public content changes (durable, throttled batches and retries). |

Static-page SEO is **set by hand** (a central admin table); resource-page SEO is **derived
automatically** from each item's metadata, with the configurable defaults filling any gaps.

---

## Why dispatch on resource *class*, not template

Both the schema.org typing and the citation typing key off the Omeka **resource class**
(the RDF type), not the data-entry template. IWAC's templates are not 1:1 with classes:

- Template 8 ("Newspaper article") historically held **both** newspaper articles
  (class 36 `bibo:Article`) and Islamic-publication issues (class 60 `bibo:Issue`); the
  latter now also has its own template 21, but class is still the reliable split.
- The bibliographic references share templates across classes (e.g. template 10 covers
  `bibo:Book` and `bibo:EditedBook`).

So the maps in `config/instance.config.php` are keyed by class id. This matches how the
IWAC → Hugging Face pipeline derives its subsets (also by class). See the `iwac-data`
skill (`omeka-structure.md`) for the full class catalogue.

---

## Installation

The module folder **must be named `IwacSeo`** inside Omeka's `modules/` directory (the
folder name has to match the namespace).

Download `IwacSeo-<version>.zip` from the
[latest release](https://github.com/fmadore/IWAC-SEO/releases/latest) and unzip it into
`modules/` — it already unpacks to a correctly named folder and contains only the runtime.
Each release also carries `IwacSeo-<version>.zip.sha256`; with both files in one directory,
`sha256sum -c IwacSeo-<version>.zip.sha256` verifies the download, and
`gh attestation verify IwacSeo-<version>.zip --repo fmadore/IWAC-SEO` that this repository's
release workflow built it. The zip is built only
after the tagged commit has passed the lint, analysis, translation and unit-test checks.
**Do not use GitHub's "Source code" archives:** they unpack to `IWAC-SEO-<version>/`, which
the namespace will not resolve. Cloning works too, provided you name the target directory:

```sh
git clone https://github.com/fmadore/IWAC-SEO.git modules/IwacSeo
```

Then:

1. **Admin → Modules → IWAC SEO → Install.**
2. **Configure** (see below) — at minimum paste your Google Search Console snippet and pick
   a default share image.
3. Visit `/sitemap.xml` and `/robots.txt` to confirm they render.

No web-server changes are needed: nginx's `try_files … /index.php` already routes the
`.xml`/`.txt` endpoints to Omeka because no such static files exist.

There are no third-party dependencies, so `composer install` is **not** required — Omeka
autoloads the `IwacSeo\` namespace from `src/`.

**Requirements:** Omeka S `^4.2.0`, PHP `>= 8.4`.

---

## Configuration

**Modules → IWAC SEO → Configure.** Every field is optional; sensible defaults are applied
on install.

| Setting | Purpose |
|---|---|
| **Google Search Console verification** | Paste the whole `<meta name="google-site-verification" …>` tag (or just the token). Injected on every public page. Then add the property at [search.google.com/search-console](https://search.google.com/search-console) and submit `/sitemap.xml`. |
| **Bing Webmaster verification** | Same, for the `msvalidate.01` tag. |
| **Default meta description** | Used on pages with nothing better: home, browse and search pages, and static pages with neither a description nor text. |
| **Default social share image** | `og:image` fallback (≈1200×630). Used when a page or an item with no media is shared. |
| **Twitter / X @handle** | Emitted as `twitter:site`. |
| **Discourage indexing (whole site)** | Staging switch: every page becomes `noindex,nofollow` while robots.txt permits reading that directive. **Off in production.** |
| **Noindex filtered browse** | Keeps filter/sort URLs out of the index; clean pagination stays indexable and self-canonical. On by default. |
| **Emit schema.org JSON-LD** | Toggle structured data. On by default. |
| **Emit citation meta tags** | Toggle Zotero / Scholar tags. On by default. |
| **Serve unAPI (Zotero RDF)** | Toggle the `/unapi` endpoint + discovery tags for primary sources. On by default; needs the meta tags on for the fallback. |
| **Serve /sitemap.xml & /robots.txt** | Toggle the sitemap/robots endpoints. On by default. |
| **Sitemap cache lifetime** | Seconds before the cached sitemap is rebuilt. Default 86400 (24h). |
| **Ping IndexNow when content changes** | Off by default. See the caveat below. |
| **IndexNow key** | A hex key you choose (`openssl rand -hex 16`); served at `/{key}.txt`. |

### Per-page SEO

**Admin → SEO → Static pages** lists every site page with editable **meta title**, **meta
description**, **share image** (picked with Omeka's asset selector) and **indexing**
(default / index / noindex). A blank
field shows what is used instead: the page's own title, its opening text (the site-wide default
for a page without prose), the default share image. Resource pages are not listed — their SEO is
automatic. The list can be filtered by title, path or a missing description.

Nothing typed is lost when a save fails. An expired form token, a citation date that is not
`YYYY`, `YYYY-MM` or `YYYY-MM-DD`, or another editor's save in the meantime brings the form back
as submitted, naming the pages concerned; saving again then goes through.

Because IWAC publishes the collection as two Omeka sites (`afrique_ouest`/fr and
`westafrica`/en), the screen opens on the default site and a **Site** selector at the top
switches between them — overrides are stored per site, so the English pages
(`home`, `about`, …) are edited on the `westafrica` site and the French ones on
`afrique_ouest`.

The same screen carries each page's **citation** fields — authors, title and date — read by the
"How to cite this page" block; see [Static-page citations](#static-page-citations--how-to-cite-this-page).

### Admin dashboard

**Admin → SEO** shows what is configured, the IndexNow queue (with a **Send the failed URLs
again** button when there are any), the sitemap/robots URLs with public-resource counts, a
**Clear the sitemap cache** button, a **citation preview** for any item ID in both languages, and
a **bilingual (hreflang) coverage** report. The coverage report separates the two ways a page can
be wrong about its translations: **broken alternate links** — a `page_pairs` row naming a
counterpart that is not a public page, so the alternate 404s — and **pages with no pair**, which
simply emit none. Broken is listed first because it is the worse of the two. IndexNow is shown as sending nothing while its key is missing
or cannot match the `/{key}.txt` route (non-hex). Under **IWAC identifiers** it reports whether
identifier URLs are on, how many public items and item sets have no `iwac-` identifier (their
URLs stay numeric), and every identifier carried by more than one record, with a link to each —
only the lowest id is reached at the identifier URL.

---

## How the metadata is produced

The head signals are written into Omeka's request-global head placeholder helpers
(`headTitle`, `headMeta`, `headLink`, `headScript`), which the theme already echoes in
`<head>` — so **no theme template needs to change**.

* **Resource pages** (`view.show.after` on the Item/ItemSet/Media controllers): title from
  `displayTitle()`, description from `bibo:shortDescription` (the AI summary on newspaper
  articles) / `dcterms:abstract` / `dcterms:description` (truncated to ~160 chars),
  canonical from the resource's site URL, `og:image` from the primary media, JSON-LD
  from the resource class, and the [Signposting](#fair-signposting) links.
* **Static pages** (`view.show.after` on the Page controller): the editor's per-page
  overrides, else the page's opening text (`PageExcerpt`), else defaults — the home page takes
  the site-wide default description before its text; `WebSite` JSON-LD on the home page.
* **Browse/search pages** (`view.browse.after`): self-referential canonical and optional
  `noindex` on filtered variants; tracking parameters are removed and pagination remains indexable.
  An item set's own page (`/item-set/{id}`, which Omeka renders as a browse of its items)
  carries the set's own title, description, picture, `Collection` JSON-LD, breadcrumb and
  Signposting, on its clean URL only.
* **Every page** (`view.layout`): site-wide constants (`og:site_name`, `og:locale`,
  `twitter:card`, verification tags) and gap-fills for anything not already set. Resource
  values always win because the resource listeners run before the layout listener. The
  Signposting `Link` header is added here, once the page has said what it is.

Both paths apply one URL policy (`UrlPolicy::canonical()`). On the browse routes this module
owns, page 2 of a listing is a real page in a series, so its canonical is **self-referential**
and `noindex` is what keeps a filtered variant out of the index. A route no phase-1 listener
claimed — the IwacSearch `/search` app, any other module's controller — gets the same
treatment from the layout gap-fill: a self-referential canonical that keeps the query, minus
tracking parameters (`utm_*`, `mtm_*`, `gclid`, `fbclid`, `srsltid` and the other click
identifiers in `UrlPolicy`) and a redundant `page=1`, and
`noindex, follow` on any variant still carrying a query. `og:url` mirrors whichever canonical
was written, so a share never disagrees with it.

> **Turn off Omeka's own JSON-LD embed.** Independently of this module, Omeka S core echoes
> `AbstractResourceRepresentation::embeddedJsonLd()` — the resource's *entire* API
> representation — into the body of every resource show and browse page. On IWAC that is
> 157 KB per item (it includes the OCR text) and 2.2–3.9 MB on an authority record, whose
> `@reverse` lists all ~13,000 items linking to it; Google truncates it and reports
> unparsable structured data. Disable it per site under **Admin → Sites → … → Settings →
> General → "Disable JSON-LD embed"**. The data stays available at `/api/items/{id}`, and
> Zotero import here uses unAPI and the citation meta tags above, not the embed. While this
> module's JSON-LD is on, its configuration form opens with a warning naming every public
> site that still embeds.

### schema.org `@type` map

Driven by `config/instance.config.php → iwac_seo.structured_data.class_types` (overridable via
`config/local.config.php`), keyed by Omeka **resource class** id:

| Resource class | `@type` |
|---|---|
| `foaf:Person` (94) | `Person` (+ `givenName`/`familyName`, `affiliation` = linked Organisation records only) |
| `dcterms:Location` (9) | `Place` (+ `geo` from `curation:coordinates`, `containedInPlace` = first linked Place) |
| `foaf:Organization` (96) | `Organization` (+ `parentOrganization` = linked Organisation records only) |
| `bibo:Event` (54) | `DefinedTerm` ‡ |
| `fabio:AuthorityFile` (244) | `DefinedTerm` (subjects / authority files) |
| `bibo:Article` (36) | `NewsArticle` (newspaper article) |
| `bibo:Issue` (60) | `PublicationIssue` (Islamic-publication issue) |
| `bibo:AudioVisualDocument` (38) | `VideoObject` (+ `duration`, `uploadDate`, `thumbnailUrl`, `embedUrl`/`contentUrl`) |
| `bibo:Document` (49) | `DigitalDocument` |
| `bibo:Image` (58) | `ImageObject` (photographs) |
| `bibo:AcademicArticle` (35) | `ScholarlyArticle` |
| `fabio:BookReview` (178) | `ScholarlyArticle` (+ `about` = the reviewed book) † |
| `bibo:Chapter` (43) | `Chapter` |
| `bibo:Book` (40) / `bibo:EditedBook` (52) | `Book` |
| `bibo:Thesis` (88) | `Thesis` |
| `bibo:Report` (82) | `Report` |
| `bibo:PersonalCommunication` (77) | `CreativeWork` (+ `isPartOf` = the event's URL, when it is a record) |
| `fabio:BlogPost` (305) | `BlogPosting` |

† Book reviews are **not** typed `Review`. Google's review snippet requires
`reviewRating.ratingValue`, and an academic book review awards no score, so a `Review` node
is reported invalid in perpetuity — an error bought for a feature that can never appear. As a
scholarly article *about* a book, the relationship survives in a form that validates; the
Zotero/Highwire side is unaffected and still declares the `review` citation kind.

‡ Events are **not** typed `Event`, for the same reason book reviews are not typed `Review`.
Google's Event feature is for events *"bookable to the general public"* and asks for `offers`,
`performer`, `organizer`, `eventStatus` and a `PostalAddress`. All 243 of IWAC's event records
are `Notice d'autorité` — historical congresses and conferences, none of them attendable — so
they are ineligible by that guideline however complete their metadata, and the type buys 97
errors and some 500 warnings for a rich result that can never appear. `DefinedTerm` is what
the archive calls them and what class 244 already uses; the 115 Wikidata `sameAs` links that
do the entity-resolution work are unaffected.

For the same reason a conference paper's `isPartOf` no longer builds an `Event` node. That
node was out of range twice over: `isPartOf` ranges over **CreativeWork or URL**, and the
event was ineligible anyway. Six of the nineteen papers name a linked event record and keep
the cross-link as its URL; the ten holding only a literal title emit nothing, a name Google
cannot dereference not being worth a range violation.

The `Event` branch itself is kept in `StructuredData` because `class_types` is overridable in
`config/local.config.php` — an installation whose events *are* bookable wants that shape, and
it handles the interval case: a `dcterms:date` may be an ISO 8601 *interval*
(`1979-11-04/1981-01-20`, on 55 of the 243 records), which becomes `startDate` + `endDate`,
with either side that is not a plain ISO date dropped rather than emitted, since a date a
validator cannot read invalidates the node around it.

`thumbnailUrl` is taken only from a picture of the resource itself, never from the site's
default share image, and so is the JSON-LD `image`: on a resource page both carry the record's
own picture or nothing. Only `og:image` falls back to the default, because a share card needs
some picture; a claim that the site logo depicts the record is a different kind of statement. Two
sources qualify, in this order: an asset assigned as the item's own thumbnail (the editor's
explicit choice, and the way to give a video whose file yielded no still one that is actually
of it), then the primary media's derivative. A media *without* derivatives is skipped, because
Omeka answers for it with its generic file-type icon (`video.png`), which is a picture of
nothing in particular.

A video with no description of its own — no `dcterms:description`, `dcterms:abstract`,
`bibo:abstract` or `bibo:shortDescription`, which is 310 of the 1,790 — gets one composed
from the record's own facts, in the page's language, since `description` is required of a
`VideoObject` and Search Console reports every omission as an error:

> Enregistrement vidéo (2 min 49 s) publié par RTB - Radiodiffusion Télévision du Burkina le
> 15 avril 2022, en français. Lieux : Burkina Faso. Collection Islam Afrique de l'Ouest.

That is a catalogue entry, not prose: who made it (`bibo:authorList` / `dcterms:creator`), who
published it, when (to the archive's own precision — a year stays a year), how long it runs,
in what language, where and about what, then the collection. Nothing in it is inferred, which
is the line 1.0.4 drew against summarising the machine transcript. A record that carries any
descriptive text keeps it untouched, and a record with no fact beyond its title gets no
sentence rather than an empty one. `VideoDescription` holds the wording, in the same EN/FR
string-table style as the citation formatter — the module's services run without a
translator.

A video's `uploadDate` is emitted only from an explicit `dcterms:issued` timestamp with a known time zone. Catalogue dates retain their precision in `datePublished`; missing days, times and zones are never invented. Incomplete video metadata remains an editorial task and may prevent rich-result eligibility.

`embedUrl` and `contentUrl` say where the video can be played, and come from disjoint
sources: 1,745 records name a source in `fabio:hasURL` — all but two a YouTube watch page,
which becomes the `/embed/` form — and the 44 digitised from DVD hold the file itself as an
item media, whose original URL is the `contentUrl`. Only a media Omeka serves as `video/*`
qualifies: `contentUrl` must point at content bytes, so a cover image is not a candidate and
neither is a private media. A source URL that resolves to no player (the collection holds one
SoundCloud track and one Wayback capture) yields nothing rather than a link Google cannot
play.

Creative works also carry `author`/`editor`/`contributor` (from `bibo:authorList`,
`dcterms:creator`, `bibo:editorList`, `dcterms:contributor`), `datePublished`, `inLanguage`,
`keywords`, `spatialCoverage`, `isPartOf` (the journal/newspaper/book/event) and `publisher`
when present. Every record carries `sameAs` from its `dcterms:identifier` **URI** values
(Wikidata, GeoNames, VIAF …) — opaque internal ids like `iwac-article-0000001` are skipped.

`inLanguage` lists every language the record is in, as BCP 47 tags. `dcterms:language` links
one of the archive's thirteen language records, which keep the ISO 639-1 code in
`dcterms:alternative` (`fr`, `ha`; Dendi its ISO 639-3 `ddn`); Mooré, Kabyè and Spanish hold no
usable code there and are known by name (`mos`, `kbp`, `es`). A language that resolves to no tag
is left out rather than emitted as its name. The same tag (`LanguageCode`) fills
`citation_language`, `DC.language`, Zotero RDF's `dc:language` and the exports' language — the
form Zotero files in its Language field and citation styles read — with the name as the
fallback there.

`license` is the record's rights statement. IWAC states rights in `dcterms:rights` with the
RightsStatements module's data type, whose URI is the statement itself
(`http://rightsstatements.org/vocab/InC-EDU/1.0/`), and that URI is emitted as it is stored —
on articles, issues, audiovisual records, documents and photographs; references carry none.
`dcterms:license` would outrank it, a well-known Creative Commons label (`CC BY-NC-SA 4.0`)
becomes its canonical URL, and other text is emitted as text. A record that states no rights
is given none. `Licence` resolves it once, so a Signposting `license` link can reuse it.

`isAccessibleForFree: true` is claimed only for a work IWAC actually serves: one whose full
text (`bibo:content`) is public, one with a public file in its own form — a PDF, an audio or
video file, or, for a photograph, the image (a book's public JPEG is its cover, the text
behind it private) — or a video with a player (`embedUrl`). Anything else says nothing, and
never `false`: Google reads `false` as paywall markup and asks for the paywalled part to be
marked, whereas IWAC withholds an in-copyright text without selling it and its record stays
free to read.

---

## Citation metadata (Zotero, Google Scholar, …)

So that the **Zotero Connector** and similar tools capture a resource page as a reference,
each item page also emits embedded bibliographic `<meta>` tags — the two vocabularies
Zotero's *Embedded Metadata* translator reads:

* **Highwire Press** (`citation_title`, repeated `citation_author` / `citation_editor` — see
  [author names](#author-names-in-the-meta-tags) —
  `citation_publication_date`, `citation_journal_title` / `citation_inbook_title`,
  `citation_volume`, `citation_issue`, `citation_firstpage`/`citation_lastpage`,
  `citation_publisher`, `citation_dissertation_institution`,
  `citation_technical_report_institution`, `citation_doi`, `citation_language`,
  `citation_keywords`, `citation_abstract`, `citation_pdf_url`, `citation_public_url`).
* **Dublin Core** (`DC.title`, `DC.creator`, `DC.date`, `DC.publisher`, `DC.type`,
  `DC.language`, `DC.identifier`, `DC.subject`, `DC.description`) — emitted for **every**
  resource, including authority and media pages, as a generic fallback. A media page is not a
  work and carries no Highwire tags, so Scholar is not handed a file's page as a second copy.

A work's tags are written from the `CitationRecord` that `CitationData` builds — the record the
"How to cite" panel formats and the downloads and Zotero RDF serialise — in the page's language
(the abstract on the English site is the English one), so the two cannot disagree about a field.
IWAC's field conventions are baked into that record and the per-kind tags (see
`src/Service/CitationData.php` and `src/Service/CitationMeta.php`):

- the **journal / newspaper / publication title** lives in `dcterms:publisher` (often a
  linked item set), not `dcterms:isPartOf`;
- a **book chapter's book title** lives in `dcterms:alternative`;
- **DOIs** live in `bibo:doi` (a URI value). **ISBN/ISSN** are rarely recorded in IWAC: the
  citation tags do not carry them, but where a record has one the JSON-LD gives a `Book` its
  `isbn` and the BibTeX / RIS / CSL-JSON downloads carry both;
- **Zotero tags** are built from both `dcterms:subject` (*Sujet*) and `dcterms:spatial`
  (*Couverture spatiale*). Both sets are emitted as repeated `DC.subject` — the channel
  Zotero's *Embedded Metadata* translator turns into tags via its RDF backend (it pre-empts
  `citation_keywords`) — and also folded into `citation_keywords` for Google Scholar and as
  a fallback.

The citation kind per class lives in `iwac_seo.citation.class_kinds` and is overridable.
`citation_pdf_url` is emitted only for a **public** PDF media, so restricted bitstreams are
never exposed. Toggle the whole feature with **Emit citation meta tags** in Configure.

### Author names in the meta tags

Zotero's *Embedded Metadata* translator splits a `citation_author` on its comma when it has
one, and on its last space when it has not — so *Jean-Pierre Olivier de Sardan*, sent as written,
is filed under "Sardan". A person whose authority record holds the name in its own fields
(`foaf:lastName` or `foaf:familyName`, with `foaf:firstName` or `foaf:givenName`) is therefore
sent **"Family, Given"** — `Olivier de Sardan, Jean-Pierre` — in `citation_author`,
`citation_editor` and `DC.creator`, a form Google Scholar accepts too.

Every other name goes out **exactly as the archive writes it**: an institution (a creator linked
to an Organisation record) as its one name, a single word, a label already inverted
(`Madore, Frédérick`), and a name known only as a label. A label's split is the module's guess,
and Zotero and Scholar guess on their own rather than take it for fact; linking the name to an
authority record with its name fields is what fixes it. One exception: Zotero reads a *lone*
`citation_author` whose two halves both contain a space (`Olivier de Sardan, Jean Pierre`) as a
comma-separated list of two people, so that one name keeps its label in the Highwire tags.
`Creator::$structured` records which split came from the record; the formatted citations and
the exports use the split either way.

### Newspaper articles & magazine issues — correct Zotero typing

Newspaper articles (class 36) and Islamic-publication issues (class 60) are the bulk of the
archive, but Highwire Press has **no** container tag for a newspaper or magazine — and any
`citation_*` container tag forces Zotero's item type to `journalArticle` (in the Embedded
Metadata translator, the Highwire type wins over `DC.type`). So those kinds instead:

- set **`DC.type`** to a valid Zotero item-type id (`newspaperArticle` / `magazineArticle`),
  which the translator's RDF backend honours **because no Highwire container tag is present**; and
- route the publication name through **`prism.publicationName`** → Zotero's `publicationTitle`.

The same DC.type technique types blog posts (`blogPost`), audiovisual (`videoRecording`) and
scientific communications (`presentation`). The scholarly references (journal article, book,
chapter, thesis, report, review) use the standard Highwire container tags, which type them
precisely on their own.

### unAPI — full-fidelity Zotero import for primary sources

Two things the archive needs simply **cannot** be expressed through the flat `<meta>` tags
that Zotero's *Embedded Metadata* translator reads (verified against `translators/RDF.js`):

- a **call number** (French Zotero: *Cote*) — Zotero only fills `callNumber` from a *typed*
  RDF node (`dcterms:LCC`), never from a meta tag; a bare `dc:identifier` that is not an
  ISBN/ISSN/DOI is dropped; and
- a **single-field institutional creator** — a literal author is always run through Zotero's
  `cleanAuthor()` and split, so `Association Islamique d'Al Mawadda Burkina Faso` becomes
  `… Burkina / Faso`.

So the **primary-source** kinds (newspaper article, periodical issue, document, audiovisual,
photograph) additionally expose [**unAPI**](https://www.zotero.org/support/dev/exposing_metadata):
each page carries `<link rel="unapi-server" href="/unapi">` and `<abbr class="unapi-id">`, and
`/unapi?id={url}&format=rdf_zotero` serves the item as **Zotero RDF**. The `id` is the item's
page URL in any form the routes serve (with or without `/s/`, numeric id or IWAC identifier). Zotero ranks the unAPI
translator (priority 300) **above** Embedded Metadata (400), so the Connector imports the RDF
instead of scraping the meta tags — which lets the module set every field exactly:

- `z:itemType` → the precise item type; `dc:identifier → dcterms:URI` → the item URL;
- **Cote** ← the `iwac-` identifier, as a `dc:subject → dcterms:LCC → rdf:value` node → `callNumber`;
- **institutional creators** ← a `foaf:Person` node with only `foaf:surname` → a single-field
  creator; **persons** stay literal `dcterms:creator` values that Zotero splits into first/last;
- **tags** ← `dcterms:subject` (Sujet) + `dcterms:spatial` (Couverture spatiale) as `dc:subject`;
- `prism:publicationName`, `prism:number`/`prism:volume`, `bib:pages`, `dc:date`, `dc:language`,
  `dcterms:abstract`, `dc:rights`, and the public PDF as an `eprints:document_url` attachment.

The RDF and both format lists are served with an ETag (and the RDF with the item's
Last-Modified) and may be cached for five minutes, answered `304` while a copy is current — the
Connector asks twice per page saved.

The Highwire / DC `<meta>` tags stay on every page — they still feed Google Scholar and are the
fallback if unAPI is unreachable, and they remain the sole path for the bibliographic-reference
kinds (which Highwire already types precisely). `ZoteroRdf` reuses the same
`iwac_seo.citation.class_kinds` map as `CitationMeta`; toggle the endpoint with **Serve unAPI**
in Configure (the `iwac_seo_unapi` setting).

---

## Item-page citation tools — "How to cite" + downloads

The capture above is for reference-manager software. Human readers get a public **"How to cite"**
panel, provided as a **resource page block**: this module registers it (`resource_page_block_layouts`),
so it appears in the theme's **Configure resource pages** screen (Admin → Themes → *your theme* →
Configure resource pages) and an admin controls its region and order. The block delegates to the
theme ([IWAC-theme](https://github.com/fmadore/IWAC-theme)) for the UI (its `common/citation`
partial + styling + JS) while this module owns the citation data, so the resource-class → kind
mapping is never duplicated. The block reads its data through the **`iwacCitation($item)`** view
helper, which returns:

- a formatted **Chicago** (default), **APA** and **MLA** reference — switchable, one-click copy —
  produced by `CitationFormatter`. It is **hand-rolled** (no CSL-processor dependency; the module
  ships no bundled `vendor/`) and **bilingual**: connectives and month names follow the site
  language, so the French site reads *Dans*, *sous la dir. de*, *7 décembre 2018*;
- **downloads** at **`/cite/{item-id}/{format}`** — **BibTeX** (`.bib`), **RIS** (`.ris`) and
  **CSL-JSON** (`.json`), served by `CitationController` as an `attachment` whose filename is the
  `iwac-` accession id. The panel's links carry `?site={slug}`, so a download from the English
  site links the English page and reads in English (abstract, *Islam West Africa Collection*),
  one from the French site in French (*Collection Islam Afrique de l'Ouest*). Each file carries a
  strong ETag over its body, the item's last change as `Last-Modified` and
  `Cache-Control: max-age=300, public`; a conditional GET whose copy is current gets `304`, with
  `If-None-Match` evaluated alone when present (RFC 9110). The ETag is the validator that counts:
  an edit to a linked record (an author, the newspaper) changes the file without changing the
  item's date; and
- the **Zotero RDF** link (the `/unapi` endpoint above) for the Connector-eligible kinds.

This is the single-item replacement for `Daniel-KM/Omeka-s-module-BulkExport`. All three
formatters and serialisers, the Zotero RDF and the citation meta tags read **one** normalized
record from `CitationData`, which holds IWAC's field conventions (container in
`dcterms:publisher`, a chapter's book title in `dcterms:alternative`, NumericDataTypes dates,
person-vs-institution creators). Authority records
(person, place, organisation, event, subject) are **not** citable works — the helper returns
`null` and the panel is hidden. The panel and downloads share the citation kill-switch with the
meta tags (the `iwac_seo_citation_meta` setting).

### Static-page citations — "How to cite this page"

IWAC's online exhibits (*Hajj in Burkina Faso*, …) are ordinary Omeka site pages, and a page records
no author or publication date. The module registers a **"How to cite this page"** page block
(`block_layouts`, name `iwacPageCitation`): **placing it on a page is what makes the page citable**,
and it renders the same theme partial as the item panel, through **`iwacCitation($page)`** (the
helper takes an item or a page). Each language version carries its own block and cites itself — its
own title, its own URL, its language's collection name and date format.

The record is a `webpage` kind (CSL `webpage`, BibTeX `@online`, RIS `ELEC`), built by
`PageCitationData`. Each field has an override in **Admin → SEO → Static pages** (*Citation*
column) and a default:

| Field | Override | Default |
|---|---|---|
| Authors | one per line, `First Last` or `Last, First`; `{Institution}` in braces stays one field | `iwac_seo.citation.page.authors` (Frédérick Madore) |
| Title | *Citation title* | the page title |
| Date | `YYYY`, `YYYY-MM` or `YYYY-MM-DD` (anything else is refused on save) | the day the page was created |
| Website | — | `iwac_seo.citation.archive_names` for the page's language, else the site title |
| Publisher | — | `iwac_seo.citation.page.publisher` (Leibniz-Zentrum Moderner Orient) |

The page's meta description, if set, travels as the exports' abstract. Downloads are served at
**`/cite/page/{page-id}/{format}`** — no `?site=`, because a page belongs to one site — and only for
a public page of a public site that carries the block, so the route never cites a page nobody made
citable. They are cached like the item downloads, dated by the page's own last change (an edit to
the citation fields in the static-page table changes the ETag, not that date). A page has no unAPI
identity, so the panel shows no Zotero RDF link.

---

## FAIR Signposting

Record pages carry [FAIR Signposting](https://signposting.org/FAIR/) (level 1) links, which FAIR
assessors such as F-UJI and repository harvesters read; search engines ignore them. The same set
goes out twice: as `<link>` elements in the head and as an HTTP `Link` header, which is all many
harvesters read. Items, media pages and item-set pages (on their clean URL) are signposted;
static pages are not.

| Relation | Target |
|---|---|
| `cite-as` | The page's canonical URL on the reader's site — RFC 8574's permalink of the page. IWAC has no persistent-identifier service, and a reference's DOI names the publisher's copy (it travels as `citation_doi`), so it is not used. |
| `describedby` | For a citable work: `/cite/{id}/{format}?site={slug}` per format the panel offers (`application/x-bibtex`, `application/x-research-info-systems`, `application/vnd.citationstyles.csl+json`), while the citation tags are on; for the unAPI kinds, `/unapi?id={page}&format=rdf_zotero` (`application/rdf+xml`), while unAPI is on. |
| `type` | The schema.org type the JSON-LD uses (`Collection` for an item set, `MediaObject` for a media page), plus `https://schema.org/AboutPage`. |
| `author` | Each author linked to an authority record: its ORCID iD, else its first authority URI (Wikidata, VIAF … — the JSON-LD's `sameAs`), else its IWAC page. An author known only by name is not linked. |
| `license` | The licence or rights statement's URL ([`Licence`](#schemaorg-type-map)), when it resolves to one. |
| `item` | Each public PDF, image, audio or video file, with its media type (the first ten). |
| `collection` | From an item, its public item sets' pages; from a media page, its item's page. |

Only public values, records and files are linked, and every page URL is on the reader's site.
The `Link` header is joined to any `Link` header another module set, never replacing it — Laminas
replaces a repeated header unless a multi-header class is registered for its name, so the module
registers one. It is capped at 2 KB: nginx answers `502` when a FastCGI response's headers overflow
its 4 KB buffer, so links beyond the cap stay in the head only. A failure to add it is logged.

---

## Public URLs

Two changes to the URLs Omeka prints, decided for IWAC and switchable separately:

| | Omeka's URL | IWAC's URL |
|---|---|---|
| Item | `/s/afrique_ouest/item/12345` | `/afrique_ouest/item/iwac-article-0000123` |
| Item set | `/s/westafrica/item-set/456` | `/westafrica/item-set/iwac-collection-0000012` |
| Media, pages, browse, search, module pages | `/s/westafrica/…` | `/westafrica/…` (numeric ids unchanged) |

**The identifier** is the record's `dcterms:identifier` value matching
`iwac-(article|issue|video|document|image|reference|index)-NNNNNNN` (items) or
`iwac-collection-NNNNNNN` (item sets), seven digits. Index and reference records carry other
identifiers on the same property (Wikidata, ORCID …): the `iwac-` value is chosen, never the
first. Media have none and stay numeric, and so does any record without one, with no redirect.
Only a public value counts (a private one would otherwise appear in a URL), and an identifier
carried by two records belongs to the lower id; the other keeps its numeric URL. The dashboard
lists such duplicates.

**Every old URL keeps working.** `/s/afrique_ouest/item/12345?lr_page=2` answers one `301` (not
two) to `/afrique_ouest/item/iwac-article-0000123?lr_page=2`, the query string carried over
byte for byte. So do a numeric id that has an identifier, an identifier in capitals, and any
path under `/s/<slug>/` of the two sites. Only `GET` and `HEAD` are redirected; a `POST` to an
old URL is served where it lands. Admin, the REST API and the module's own host-root routes are
never redirected. Any other site keeps `/s/<slug>`.

### How it is built: match liberally, assemble canonically, redirect the difference

Omeka and every module build a public link through the router (`$resource->siteUrl()`,
`$this->url('site/…')`, `$resource->link()`, the `hyperlink` helper), so the change lives in the
routes, and nothing that prints a link needed to change:

- `Router\SiteRoute` replaces the type of core's `site` route (core's options, defaults and
  child routes, other modules' children included, are kept). It matches `/s/<slug>` as core
  does, and `/<slug>` for a listed slug; it assembles the bare form for a listed slug, and
  `/s/<slug>` for any other.
- `Router\ResourceIdRoute` (`site/resource-id`, `/:controller/:id[/:action]`) and
  `Router\ItemSetRoute` (`site/item-set`, `/item-set/:item-set-id`, which
  `ItemSetRepresentation::siteUrl()` uses and `/item-set/…` matches) accept a numeric id or an
  identifier in the id position, case-insensitively, and hand core's controllers the numeric
  id. They print the identifier for an item's or an item set's `show` page; media, other
  actions and records without an identifier assemble as core does. An identifier of the wrong
  kind (a collection under `/item/`) or one no record carries is a 404.
- A request reached through a non-canonical form is marked in its route match, and
  `Router\CanonicalRedirect`, on `MvcEvent::EVENT_ROUTE`, answers `301`. A non-canonical id
  (marked only by this module's id routes) is fixed by assembling the matched route, which
  fixes the prefix in the same step. A legacy prefix alone is fixed by cutting the `/s` segment
  out of the request path right after the router's base URL, and nothing else: it can be set
  under any module's child of `site`, and such routes need not survive a match-and-assemble
  round trip (Regex, Wildcard, optional segments, a default action spelled out).
- `Service\IdentifierLookup` reads Omeka's `value` table directly (both directions, no table of
  its own, so a value written outside the API is never stale), memoised per request. A browse
  page prefetches its records' identifiers on `api.search.post`, an item page its linked
  records and item sets on `api.read.post`: two queries for a page of 25–100 links, not one
  per link.
- Routes are built by Laminas's route plugin manager and cannot be handed a service, so
  `Module::onBootstrap()` gives them the policy and the lookup through the static
  `Router\PublicUrls`. Without it (unit tests, a bare router) they behave exactly like core's.
  Background jobs and the IndexNow drain bootstrap the application, so the sitemap and IndexNow
  URLs carry identifiers too.

### Settings: a contract other modules read

Both switches are instance data in `config/instance.config.php`, read from the merged
application config — the one source of truth; the routes keep no copy of their own:

```php
'iwac_seo' => [
    'urls' => [
        'identifier_urls' => true,                         // bool
        'bare_slugs'      => ['afrique_ouest', 'westafrica'], // list of site slugs
    ],
],
```

| Key | Type | Effect |
|---|---|---|
| `iwac_seo.urls.identifier_urls` | bool | Item and item-set pages by IWAC identifier. Absent or `false`: numeric ids, as Omeka. |
| `iwac_seo.urls.bare_slugs` | list of slugs | Sites served at `/<slug>` instead of `/s/<slug>`. Absent or empty: `/s/` for every site, as Omeka. |

With both off the module routes exactly as Omeka does. To override on a server, set the keys in
Omeka's `config/local.config.php`, which is merged last. A boolean replaces; a list is
**appended to** by Laminas's merge, so emptying or replacing `bare_slugs` needs `MergeReplaceKey`:

```php
return [
    'iwac_seo' => ['urls' => [
        'identifier_urls' => false,
        'bare_slugs' => new \Laminas\Stdlib\ArrayUtils\MergeReplaceKey([]),
    ]],
];
```

Other modules (IwacSearch, IwacVisualizations) may read these keys from the merged config
(`$services->get('Config')['iwac_seo']['urls'] ?? []`) as a soft dependency, treating an absent
key as off. They should not need to: a record's canonical URL is
`$resource->siteUrl($siteSlug, true)` and a site's base URL is
`$this->url('site', ['site-slug' => $slug], ['force_canonical' => true])`, both from the router.
Code that builds `'/s/' . $slug` by hand, or parses an id out of a path, does not follow the
switches.

## Bilingual SEO (hreflang)

IWAC is the same collection under two Omeka sites — `afrique_ouest` (fr) and `westafrica`
(en). The module ties them together the way Google expects:

- **Canonicals are self-referential per language.** The French page canonicals to its own
  `…/afrique_ouest/…` URL, the English page to `…/westafrica/…`. It never points one
  language at the other (that would drop a language from the index).
- **`rel="alternate" hreflang`** links every page to its counterpart — with a self link and
  an `x-default` (the French site, matching the host-root redirect) — so Google serves the
  right language and treats the pair as one set instead of duplicate content.
  - **Resources** (items, item sets, media) are shared across both sites under the same
    `o:id` (and IWAC identifier), so the alternate is just the same path under the other site
    slug — fully automatic.
    An item set's page carries them on its clean URL only; its filtered, sorted or later pages
    are variants with their own canonical, and an alternate must name the page's canonical.
  - **Static pages** have different slugs per language (`accueil`/`home`, `a-propos`/`about` …);
    they are mapped by the `iwac_seo.hreflang.page_pairs` table in `config/instance.config.php`.
    A page with no entry simply gets no alternate (never a broken one). Update the table when
    pages are added or renamed.

    The table is **generated, not authored**. The Internationalisation module records each
    page's counterpart and exposes it on the REST API as
    `o-module-internationalisation:related_page`, so that module is the only place a pairing is
    written down; the committed table is a build product, which is what keeps a page render free
    of any lookup. `composer hreflang:fix` regenerates it, and `composer hreflang:check` audits
    it — reporting pairs the module records but the table omits, rows that contradict the module
    (which emit a 404 alternate — worse than emitting none), and rows naming pages that no
    longer exist. Rows are sorted and aligned deterministically, so regenerating an
    already-correct table rewrites nothing.

    Adding or renaming a *page* is what invalidates the table, and nothing in this repository
    changes when that happens — so the `hreflang drift` workflow regenerates it weekly and
    opens a pull request if anything moved (a pull request, not a push: the table drives what
    search engines are told about every page). The same workflow audits, without rewriting, any
    PR that touches the table. It needs the network, so it is deliberately outside
    `composer check`.
- **`og:locale` + `og:locale:alternate`** advertise both languages to social platforms.
- The **item / item-set sitemaps** carry `<xhtml:link rel="alternate" hreflang>` for each
  language, so both versions are discoverable from the single (default-site) `<loc>` entries.

Configure the language map, `x_default` and page pairs under `iwac_seo.hreflang` (override via
`config/local.config.php`); set `enabled => false` to turn it all off.

## Sitemap

* `/sitemap.xml` — sitemap **index** listing the children below.
* `/sitemap-pages.xml` — the home page + all public site pages (driven by the site
  navigation, so menu order and depth set the priority).
* `/sitemap-item-sets.xml` — public item-set browse pages.
* `/sitemap-items-{n}.xml` — public items, defaulting to 5,000 URLs per file.

Item and item-set `<loc>` entries use the identifier URL and the bare site prefix whenever the
routes do (see [Public URLs](#public-urls)); the cache is keyed on both switches, so changing
one rebuilds the files rather than serving the old form.
* `/sitemap-pages-{site-slug}.xml` — other public language sites, including untranslated pages; pages marked `noindex` are excluded.

Each item entry also carries an **`<image:image>`** element (the primary media's large
thumbnail — the page scan or cover) so Google Images can index the scans; disable via
`iwac_seo.sitemap.include_images` in a local config override.

Resource ids + modified timestamps are read with one lean DBAL query per type (public
resources scoped to the site), avoiding representation hydration for each item. Output is
cached under `files/iwac-seo-cache/` and served with `Cache-Control` / `Last-Modified`
headers; the cache is invalidated when an item, item set or page changes, and any cache failure falls
back to live generation.

---

## IndexNow ping

Public content changes enter a durable outbox: a public item, item set or static page created or edited, a record just made private, and a record deleted, so engines recrawl the URL and drop it. Items and item sets are pinged on the default site, a page on its own site. Background jobs send leased batches of up to 200 URLs, grouped by origin, and settle each batch by IndexNow's answer: accepted (2xx) is acknowledged; no answer, 408, 429 or a 5xx retries with backoff; any other refusal (403 key not verified, 422 URLs not of the host) is not resent but counted as failed on the dashboard straight away, since it would fail the same way again. Leases expire after worker failure, and nothing is sent or queued while the key is not 8–128 hexadecimal characters. Schedule the independent five-minute drain so pending work does not depend on another edit. See [operations](OPERATIONS.md) for migration, cron, retries and the optional GitHub Search Console monitor.

Google is **not** pinged: its sitemap-ping endpoint was retired in 2023. Google discovers
content via the robots.txt `Sitemap:` line and Search Console.

---

## Project layout

```
IwacSeo/
├── Module.php                       # listeners, ACL, install/upgrade/uninstall, config form
├── composer.json                    # type omeka-module; PSR-4 IwacSeo\ -> src/ (no runtime deps)
├── config/
│   ├── module.ini
│   ├── module.config.php            # wiring: routes, services, navigation
│   └── instance.config.php          # IWAC data: class maps + page translations
├── src/
│   ├── Controller/
│   │   ├── SitemapController.php     # /sitemap*.xml, /robots.txt, /llms.txt, /{key}.txt
│   │   ├── UnapiController.php       # /unapi -> Zotero RDF
│   │   ├── CitationController.php    # /cite/{id}/{format}, /cite/page/{id}/{format} -> BibTeX/RIS/CSL-JSON
│   │   ├── Admin/SeoController.php   # dashboard + static-page form
│   │   └── Concern/SendsResponses.php  # shared XML/text/file response plumbing, cache validators
│   ├── Form/{ConfigForm,PageSeoForm}.php
│   ├── Job/PingSearchEngines.php
│   ├── Router/                       # public URLs: SiteRoute, ResourceIdRoute, ItemSetRoute (over
│   │                                 #   WrappedSegment, a Laminas Segment), CanonicalRedirect, PublicUrls (policy), RecordUrl, IwacIdentifier
│   ├── View/Helper/Citation.php      # iwacCitation() -> "How to cite" view-model
│   ├── Site/ResourcePageBlockLayout/Citation.php  # "How to cite" resource page block
│   ├── Site/BlockLayout/PageCitation.php          # "How to cite this page" page block
│   └── Service/
│       ├── HeadMetadata.php          # decides every <head> SEO signal
│       ├── PageExcerpt.php           # a static page's opening text, its fallback description
│       ├── HeadWriter.php            # writes them; tracks what the request has set
│       ├── ImageDimensions.php       # share-image pixel size from the local file store
│       ├── StructuredData.php        # schema.org JSON-LD (by resource class)
│       ├── Licence.php               # a record's licence / rights statement, resolved once
│       ├── LanguageCode.php          # BCP 47 tags from the language records
│       ├── CitationKind.php          # the kind vocabulary + export type tables
│       ├── CitationKindMap.php       # resource class id -> kind (one shared map)
│       ├── CitationMeta.php          # Highwire + Dublin Core citation tags, from the record
│       ├── Signposting.php           # FAIR Signposting links + the Link header value
│       ├── HttpCache.php             # ETag / Last-Modified / 304 for the citation documents
│       ├── ZoteroRdf.php             # Zotero RDF (served via unAPI)
│       ├── CitationData.php          # builds a CitationRecord from an item
│       ├── PageCitationData.php      # builds one from a static site page
│       ├── Citation/                 # CitationRecord, Creator, IssuedDate (the record)
│       ├── CitationFormatter.php     # Chicago / APA / MLA text (hand-rolled, bilingual)
│       ├── CitationExport.php        # BibTeX / RIS / CSL-JSON serialisers
│       ├── Concern/ResourceValueReader.php  # shared value-readers (trait)
│       ├── SitemapGenerator.php      # which URLs go in which sitemap
│       ├── Sitemap/                  # SitemapRepository, UrlsetWriter, XmlCache, SitemapDocument
│       ├── PageSeoStore.php          # per-page overrides (site setting)
│       ├── PageSeoInput.php          # the static-page form, read back into overrides
│       ├── ContentChanges.php        # save/delete listeners: IndexNow queue, sitemap cache
│       ├── PingQueue.php             # IndexNow dispatch policy: enabled, throttle, batch size
│       ├── PingRepository.php        # the durable outbox (PingOutboxInterface)
│       ├── Pinger.php                # IndexNow submit
│       ├── PingAnswer.php            # what IndexNow answered: the status, and its explanation for the log
│       ├── PingOutcome.php           # accepted / retry / refused, from that status
│       ├── IndexNowKey.php           # the one definition of a well-formed key
│       ├── IdentifierLookup.php      # IWAC identifier <-> resource id, from the value table
│       ├── RobotsTxt.php             # robots.txt body + Google's longest-match check
│       ├── LlmsTxt.php               # llms.txt body from iwac_seo.llms
│       ├── SettingsGate.php          # typed reads over the iwac_seo_* settings
│       ├── OmekaJsonLdEmbed.php      # public sites still carrying Omeka's own JSON-LD
│       ├── UrlPolicy.php             # canonical/query policy, pinned public origin
│       ├── ResourceUrl.php, ViewLocale.php, MonthNames.php, Text.php  # small shared helpers
│       └── *Factory.php
├── view/iwac-seo/admin/seo/{dashboard,pages}.phtml
├── asset/{css/admin.css,js/admin.js}
├── language/                        # template.pot + fr.po/fr.mo
└── tests/                           # unit + real-Omeka integration suites
```

---

## Verifying a deployment

1. `curl -s https://islam.zmo.de/sitemap.xml | head` → a `<sitemapindex>`; the child sitemaps
   list `<url>` entries with `<lastmod>`, and `/sitemap-items-1.xml` and `/sitemap-items-2.xml`
   list different items.
2. `curl -s https://islam.zmo.de/robots.txt` → `Disallow: /admin/`, the `/s/*/search?`-style query rules and a `Sitemap:` line;
   `curl -s https://islam.zmo.de/llms.txt` → `# Islam West Africa Collection (IWAC)` and absolute links to `/mcp`, `/api/items` and the dataset.
3. View-source an item page (`/s/afrique_ouest/item/2231`): confirm `<title>`, `description`,
   `og:*`, `twitter:*`, `<link rel="canonical">` and an `application/ld+json` block. Validate
   the JSON-LD with the [Rich Results Test](https://search.google.com/test/rich-results).
   `curl -sI https://islam.zmo.de/s/afrique_ouest/item/2231 | grep -i '^link'` shows the
   Signposting header, beginning `rel="cite-as"`.
4. `curl -sI https://islam.zmo.de/cite/2231/ris` shows an `ETag`; repeating it with
   `-H 'If-None-Match: "…"'` answers `304`.
5. Open a reference page (e.g. a journal article) with the **Zotero Connector** and confirm it
   saves as the right item type with authors, date, container and DOI — an author linked to an
   authority record with a multi-word family name keeps it whole; open a newspaper article
   and confirm it saves as a *newspaper article* with the newspaper as the publication.
6. Home page: `og:site_name` and a `WebSite` JSON-LD block; the GSC tag once a token is set.
7. In Search Console: add the property, verify via the meta tag, submit `/sitemap.xml`.

---

## Roadmap

* **COinS** (`<span class="Z3988">`) as a complementary reference-embedding signal, and to
  expose references on list pages.
* Per-URL hreflang in the *pages* sitemap too (static-page alternates are already emitted
  on-page; only the item / item-set sitemaps carry `<xhtml:link>` so far).
* Optional nginx-level caching of `/sitemap*.xml` (the module already emits
  `Cache-Control`/`Last-Modified`; the image-sitemap entries shipped in 0.6.0).

---

## Uninstalling

Drops the `iwac_seo_ping` IndexNow outbox table and removes every `iwac_seo_*` global
setting, the per-site `iwac_seo_pages` overrides and the sitemap cache directory
(`files/iwac-seo-cache/`) — the last by path, so it goes even when the module is uninstalled
while inactive.

---

## Development

No production dependencies; `composer install` pulls the PHPUnit, PHPStan and
PHP_CodeSniffer development tools. Run every local quality gate with:

```sh
composer install
composer check
```

The suite covers the pure logic that regresses most silently — the Chicago/APA/MLA
formatter, the BibTeX/RIS/CSL-JSON serialisers, hreflang resolution and the text
utilities, plus sitemap policy and IWAC's instance-configuration contracts. GitHub Actions
(`.github/workflows/ci.yml`) runs syntax checks and PHPUnit on PHP 8.4 and 8.5, then checks
Composer metadata, translations, PSR-12 and PHPStan at the declared PHP 8.4 floor. A
separate PHP 8.5 job installs Omeka S 4.2.1 and 4.3.0 and exercises `CitationMeta`, `ZoteroRdf`,
`HeadMetadata`, the service/controller managers and public routes against the real Omeka
and Laminas classes. It intentionally does not add framework dependencies to this module
or expand the narrow unit-test shims.

To run that boundary locally, install Omeka separately and point `OMEKA_PATH` at its root:

```sh
OMEKA_PATH=/path/to/omeka-s composer test:integration
```

Omeka's `vendor/autoload.php` is loaded before the module's development vendor, matching
the production ownership of Laminas and PSR classes.
`ROADMAP.md` documents the refactoring plan behind 0.6.0 and what remains deliberately
out of scope.

---

## Licence

[GPL-3.0-or-later](LICENSE). © Frédérick Madore.

---

## Citing

Use the **Cite this repository** button on GitHub, or [`CITATION.cff`](CITATION.cff)
directly — it carries the ORCID and the released version, and GitHub renders it as APA or
BibTeX. Keep its `version` and `date-released` in step with `config/module.ini` when
releasing, and give the release its CHANGELOG section; CI reports any disagreement on every
push, and the release workflow refuses the tag.
