<?php
declare(strict_types=1);

namespace IwacSeo\Service;

use IwacSeo\Service\Citation\Creator;
use Omeka\Api\Representation\ItemRepresentation;

/**
 * Serialises an IWAC item to **Zotero RDF**, served from the unAPI endpoint
 * (see {@see \IwacSeo\Controller\UnapiController}).
 *
 * Why a second format alongside the Highwire / Dublin Core <meta> tags that
 * {@see CitationMeta} emits: Zotero's *Embedded Metadata* translator — which
 * reads those meta tags — cannot express two things the archive needs.
 *   • A **call number** (French Zotero: *Cote*): Zotero only fills `callNumber`
 *     from a *typed* RDF node (dcterms:LCC), never from a flat meta tag; a plain
 *     dc:identifier that is not an ISBN/ISSN/DOI is dropped entirely.
 *   • A **single-field institutional creator**: a literal author is always run
 *     through cleanAuthor() and split into first/last name — so "Association
 *     Islamique d'Al Mawadda Burkina Faso" becomes "… Burkina / Faso".
 *
 * unAPI outranks Embedded Metadata in Zotero (translator priority 300 vs 400),
 * so for the primary-source kinds the item page advertises this endpoint and the
 * Connector imports the RDF instead of scraping the meta tags — giving exact
 * control over every field. The meta tags stay in place for Google Scholar and
 * as a fallback (and still serve every other kind).
 *
 * The RDF mirrors what Zotero's own RDF *import* translator reads (verified
 * against translators/RDF.js):
 *   • `z:itemType`            → the exact Zotero item type (overrides all else);
 *   • `dcterms:creator`       → authors. A literal value is split (persons); a
 *     `foaf:Person` node carrying only `foaf:surname` imports as a single-field
 *     creator (institutions). Linking through `dcterms:creator` also makes
 *     RDF.js' getNodes() skip the creator node, so it never becomes a stray item.
 *   • literal `dc:subject`    → tags (Sujet + Couverture spatiale);
 *   • `dc:subject → dcterms:LCC → rdf:value` → `callNumber` (the iwac- id);
 *   • `prism:publicationName` → publicationTitle; `prism:volume`, `prism:number`
 *     (issue), `bib:pages`, `dc:publisher`, `dc:date`, `dc:language`,
 *     `dcterms:abstract`, `dc:rights` map to the obvious fields;
 *   • `dc:identifier → dcterms:URI → rdf:value` → the item URL;
 *   • `eprints:document_url`  → a "Full Text PDF" attachment (public PDF only).
 */
class ZoteroRdf
{
    /** Namespaces, exactly as RDF.js expects them. */
    private const NS = [
        'rdf'     => 'http://www.w3.org/1999/02/22-rdf-syntax-ns#',
        'z'       => 'http://www.zotero.org/namespaces/export#',
        'dc'      => 'http://purl.org/dc/elements/1.1/',
        'dcterms' => 'http://purl.org/dc/terms/',
        'bib'     => 'http://purl.org/net/biblio#',
        'foaf'    => 'http://xmlns.com/foaf/0.1/',
        'prism'   => 'http://prismstandard.org/namespaces/1.2/basic/',
        'eprints' => 'http://purl.org/eprint/terms/',
    ];

    /** Citation kinds that get a unAPI / Zotero-RDF record. */
    private const ELIGIBLE_KINDS = [
        CitationKind::Newspaper,
        CitationKind::Magazine,
        CitationKind::PeriodicalIssue,
        CitationKind::Av,
        CitationKind::Audio,
        CitationKind::Document,
        CitationKind::Photo,
    ];

    public function __construct(
        private readonly CitationKindMap $kinds,
        private readonly CitationData $citationData,
    ) {
    }

    /** Whether an item of this resource class is served via unAPI. */
    public function isEligible(?int $classId): bool
    {
        return in_array($this->kinds->forClassId($classId), self::ELIGIBLE_KINDS, true);
    }

    /**
     * The biblio-ontology class wrapping the record (rdf:type). A sane fallback
     * for readers that ignore z:itemType, which otherwise wins.
     */
    private function bibType(CitationKind $kind): string
    {
        return match ($kind) {
            CitationKind::Newspaper, CitationKind::Magazine => 'Article',
            CitationKind::Photo => 'Image',
            default => 'Document',
        };
    }

    /**
     * Render the item as a Zotero-RDF document, or null for an ineligible kind.
     * $canonical is the item's public page URL (also the unAPI id); $locale is
     * that page's language, which picks the abstract and the archive name.
     */
    public function render(ItemRepresentation $item, string $canonical, ?string $locale = null): ?string
    {
        $kind = $this->kinds->forResource($item);
        if (!in_array($kind, self::ELIGIBLE_KINDS, true)) {
            return null;
        }

        $bibType = $this->bibType($kind);
        // The same normalised record the downloads and the formatted styles
        // read, so the three paths cannot disagree about a field.
        $record = $this->citationData->build($item, $canonical, $locale);
        if ($record === null) {
            return null;
        }
        $props = [];

        $props[] = $this->el('z:itemType', $kind->zoteroItemType());
        $props[] = $this->el('dc:title', $record->title);

        foreach ($record->authors as $author) {
            $props[] = $this->creator($author);
        }

        $props[] = $this->el('dc:date', $record->issued->iso() ?? $record->issued->literal);
        $props[] = $this->el('dc:language', $record->language);

        // Only the periodical kinds carry a container (publication) + issue/pages.
        if (in_array($kind, [CitationKind::Newspaper, CitationKind::Magazine, CitationKind::PeriodicalIssue], true)) {
            $props[] = $this->el('prism:publicationName', $record->container);
            $props[] = $this->el('prism:volume', $record->volume);
            $props[] = $this->el('prism:number', $record->issue);
            $props[] = $this->el('bib:pages', $record->pageRange());
        }
        $props[] = $this->el('dc:publisher', $record->publisher);
        foreach ($record->editors as $editor) {
            $props[] = $this->el('bib:editors', $editor->literal);
        }

        $props[] = $this->el('dcterms:abstract', $record->abstract);
        $props[] = $this->el('dc:rights', MetadataValue::select($item, ['dcterms:rights']));

        // Tags: Sujet (dcterms:subject) + Couverture spatiale (dcterms:spatial).
        foreach ($record->keywords as $tag) {
            $props[] = $this->el('dc:subject', $tag);
        }

        // Cote / call number: the iwac- accession number, via a dcterms:LCC node.
        $cote = $record->accession;
        if ($cote !== null) {
            $props[] = sprintf(
                '<dc:subject><dcterms:LCC><rdf:value>%s</rdf:value></dcterms:LCC></dc:subject>',
                $this->esc($cote)
            );
        }

        // The item's own URL.
        $props[] = sprintf(
            '<dc:identifier><dcterms:URI><rdf:value>%s</rdf:value></dcterms:URI></dc:identifier>',
            $this->esc($canonical)
        );

        // Public full-text PDF → a "Full Text PDF" attachment.
        $pdf = MetadataValue::pdfUrl($item);
        if ($pdf !== null) {
            $props[] = $this->el('eprints:document_url', $pdf);
        }

        $props = array_values(array_filter($props, static fn ($p) => $p !== null && $p !== ''));

        $xmlns = '';
        foreach (self::NS as $prefix => $uri) {
            $xmlns .= sprintf("\n         xmlns:%s=\"%s\"", $prefix, $uri);
        }

        return sprintf(
            "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            . "<rdf:RDF%s>\n"
            . "  <bib:%s rdf:about=\"%s\">\n    %s\n  </bib:%s>\n"
            . "</rdf:RDF>\n",
            $xmlns,
            $bibType,
            $this->esc($canonical),
            implode("\n    ", $props),
            $bibType
        );
    }

    // ─── Creators ────────────────────────────────────────────────────────────

    /**
     * One author as Zotero's RDF import reads it. An institution (a creator
     * linked to an Organisation record) is a foaf:Person with only a surname,
     * which Zotero keeps as one field; a structured name is split as recorded;
     * anything else is a literal that Zotero splits itself, exactly as the
     * citation_author / DC.creator meta path does.
     */
    private function creator(Creator $creator): string
    {
        if ($creator->isInstitution) {
            return sprintf(
                '<dcterms:creator><foaf:Person><foaf:surname>%s</foaf:surname></foaf:Person></dcterms:creator>',
                $this->esc($creator->literal)
            );
        }
        if ($creator->structured && $creator->family !== null && $creator->given !== null) {
            return '<dcterms:creator><foaf:Person>'
                . $this->el('foaf:surname', $creator->family)
                . $this->el('foaf:givenName', $creator->given)
                . '</foaf:Person></dcterms:creator>';
        }
        return (string) $this->el('dcterms:creator', $creator->literal);
    }

    // ─── Field readers ───────────────────────────────────────────────────────
    // Everything but the rights statement and the PDF comes from the
    // CitationRecord; those two are read through MetadataValue.

    // ─── XML helpers ─────────────────────────────────────────────────────────

    private function el(string $qname, ?string $content): ?string
    {
        if ($content === null || $content === '') {
            return null;
        }
        return sprintf('<%s>%s</%s>', $qname, $this->esc($content), $qname);
    }

    private function esc(string $text): string
    {
        return htmlspecialchars(Text::clean($text), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
