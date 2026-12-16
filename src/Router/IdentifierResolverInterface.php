<?php
declare(strict_types=1);

namespace IwacSeo\Router;

/**
 * Both directions between a record's Omeka id and its IWAC identifier.
 *
 * `$resourceType` is {@see IwacIdentifier::ITEMS} or {@see IwacIdentifier::ITEM_SETS}.
 * An identifier carried by more than one record belongs to the lowest
 * resource id; the others answer null from identifierFor(), so their URL stays
 * numeric and no two records can share one.
 */
interface IdentifierResolverInterface
{
    /** The record's own IWAC identifier, or null when it has none it owns. */
    public function identifierFor(string $resourceType, int $id): ?string;

    /** The id of the record that owns $identifier, or null. $identifier must be lowercase. */
    public function idFor(string $resourceType, string $identifier): ?int;

    /**
     * Look up many records at once, so a browse page of 25–100 links costs a
     * query or two rather than one per link.
     *
     * @param int[] $ids
     */
    public function prefetch(string $resourceType, array $ids): void;
}
