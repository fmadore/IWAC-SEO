<?php
declare(strict_types=1);

namespace IwacSeo\Router;

/**
 * The shape of an IWAC accession number (the `iwac-` value of a record's
 * `dcterms:identifier`), and which kind of resource each shape names.
 *
 * Index and reference records carry other identifiers on the same property
 * (Wikidata, ORCID, OpenAlex…), so a value counts only when it matches these
 * patterns exactly; the first identifier of a record is never assumed to be
 * its accession number.
 */
final class IwacIdentifier
{
    /** API resource names: the two kinds of record with an accession number. */
    public const ITEMS = 'items';
    public const ITEM_SETS = 'item_sets';

    /** Omeka's resource_type column for each kind. */
    public const ENTITY_CLASSES = [
        self::ITEMS     => 'Omeka\Entity\Item',
        self::ITEM_SETS => 'Omeka\Entity\ItemSet',
    ];

    public const ITEM_PATTERN = 'iwac-(?:article|issue|video|document|image|reference|index)-[0-9]{7}';
    public const ITEM_SET_PATTERN = 'iwac-collection-[0-9]{7}';

    /**
     * What a route accepts in an id position besides digits: loose on purpose
     * (any letters, any case), so a mistyped kind or an uppercase identifier
     * reaches the route's own check — which answers no match, or a redirect to
     * the lowercase form — instead of falling through to another route.
     */
    public const ROUTE_CONSTRAINT = '(?i:iwac-[a-z]+-[0-9]{7})';

    /** The kind of record a (lowercase) identifier names, or null if it is not one. */
    public static function typeOf(string $identifier): ?string
    {
        if (preg_match('/^' . self::ITEM_PATTERN . '$/D', $identifier) === 1) {
            return self::ITEMS;
        }
        if (preg_match('/^' . self::ITEM_SET_PATTERN . '$/D', $identifier) === 1) {
            return self::ITEM_SETS;
        }
        return null;
    }

    public static function isValid(string $type, string $identifier): bool
    {
        return self::typeOf($identifier) === $type;
    }
}
