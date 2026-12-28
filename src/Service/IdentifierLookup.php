<?php
declare(strict_types=1);

namespace IwacSeo\Service;

use Doctrine\DBAL\Connection;
use IwacSeo\Router\IdentifierResolverInterface;
use IwacSeo\Router\IwacIdentifier;

/**
 * Record id ↔ IWAC identifier, read from Omeka's `value` table.
 *
 * No table of its own: identifiers are read where Omeka stores them
 * (dcterms:identifier values starting `iwac-`, checked against the strict
 * patterns), so nothing can go stale when data is written outside the API —
 * a bulk import, a SQL fix, a CSV update. Answers are memoised for the
 * request, misses included, and {@see prefetch()} loads a whole page of
 * records in two queries.
 *
 * An identifier on two records belongs to the lowest resource id; the other
 * record keeps its numeric URL. Only public values count, so a value an
 * editor has hidden never reaches a URL; the record's own visibility is left
 * to core's controller and ACL, which decide whether its page is served.
 */
class IdentifierLookup implements IdentifierResolverInterface
{
    /** IN lists are sent in slices of this size. */
    private const SLICE = 1000;

    private ?int $propertyId = null;
    private bool $propertyResolved = false;

    /** @var array<string,array<int,?string>> type => id => identifier it owns */
    private array $identifiers = [];

    /** @var array<string,array<string,?int>> type => identifier => owning id */
    private array $owners = [];

    public function __construct(private readonly Connection $connection)
    {
    }

    public function identifierFor(string $resourceType, int $id): ?string
    {
        if (!array_key_exists($id, $this->identifiers[$resourceType] ?? [])) {
            $this->prefetch($resourceType, [$id]);
        }
        return $this->identifiers[$resourceType][$id] ?? null;
    }

    public function idFor(string $resourceType, string $identifier): ?int
    {
        if (!IwacIdentifier::isValid($resourceType, $identifier)) {
            return null;
        }
        if (!array_key_exists($identifier, $this->owners[$resourceType] ?? [])) {
            $this->loadOwners($resourceType, [$identifier]);
        }
        return $this->owners[$resourceType][$identifier] ?? null;
    }

    public function prefetch(string $resourceType, array $ids): void
    {
        $entity = IwacIdentifier::ENTITY_CLASSES[$resourceType] ?? null;
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $ids),
            fn (int $id): bool => $id > 0 && !array_key_exists($id, $this->identifiers[$resourceType] ?? [])
        )));
        if ($entity === null || $ids === []) {
            return;
        }
        $property = $this->propertyId();
        foreach ($ids as $id) {
            $this->identifiers[$resourceType][$id] = null;
        }
        if ($property === null) {
            return;
        }

        $candidates = [];
        foreach (array_chunk($ids, self::SLICE) as $slice) {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT v.resource_id, v.value FROM value v
                 JOIN resource r ON r.id = v.resource_id
                 WHERE v.property_id = :p AND v.resource_id IN (:ids) AND r.resource_type = :t
                   AND v.is_public = 1 AND v.value LIKE :prefix
                 ORDER BY v.resource_id, v.id',
                ['p' => $property, 'ids' => $slice, 't' => $entity, 'prefix' => 'iwac-%'],
                ['ids' => Connection::PARAM_INT_ARRAY]
            );
            foreach ($rows as $row) {
                $value = (string) $row['value'];
                $id = (int) $row['resource_id'];
                // The first valid value per record, should one ever carry two.
                if (!isset($candidates[$id]) && IwacIdentifier::isValid($resourceType, $value)) {
                    $candidates[$id] = $value;
                }
            }
        }
        if ($candidates === []) {
            return;
        }
        $this->loadOwners($resourceType, array_values(array_unique($candidates)));
        foreach ($candidates as $id => $identifier) {
            if (($this->owners[$resourceType][$identifier] ?? null) === $id) {
                $this->identifiers[$resourceType][$id] = $identifier;
            }
        }
    }

    /**
     * Prefetch what an item page links to: the item, the records its values
     * point at, and its item sets.
     */
    public function prefetchItemPage(int $itemId): void
    {
        $property = $this->propertyId();
        if ($property === null || $itemId <= 0) {
            return;
        }
        $linked = $this->connection->fetchAllAssociative(
            'SELECT DISTINCT v.value_resource_id AS id, r.resource_type FROM value v
             JOIN resource r ON r.id = v.value_resource_id
             WHERE v.resource_id = :id AND v.value_resource_id IS NOT NULL
             UNION
             SELECT iis.item_set_id AS id, :set AS resource_type FROM item_item_set iis WHERE iis.item_id = :id',
            ['id' => $itemId, 'set' => IwacIdentifier::ENTITY_CLASSES[IwacIdentifier::ITEM_SETS]]
        );
        $byType = [IwacIdentifier::ITEMS => [$itemId], IwacIdentifier::ITEM_SETS => []];
        $types = array_flip(IwacIdentifier::ENTITY_CLASSES);
        foreach ($linked as $row) {
            $type = $types[(string) $row['resource_type']] ?? null;
            if ($type !== null) {
                $byType[$type][] = (int) $row['id'];
            }
        }
        foreach ($byType as $type => $ids) {
            $this->prefetch($type, $ids);
        }
    }

    /** Drop what is memoised for a record, before a URL is built after it was saved. */
    public function forget(string $resourceType, int $id): void
    {
        $identifier = $this->identifiers[$resourceType][$id] ?? null;
        unset($this->identifiers[$resourceType][$id]);
        foreach ($this->owners[$resourceType] ?? [] as $value => $owner) {
            if ($owner === $id || $value === $identifier) {
                unset($this->owners[$resourceType][$value]);
            }
        }
    }

    /**
     * IWAC identifiers carried by more than one record, for the dashboard.
     * Every value counts here, private ones included: a clash is worth
     * fixing before anyone makes the value public.
     *
     * @return array<string,list<array{id:int,type:string}>> identifier => records, lowest id first
     */
    public function sharedIdentifiers(): array
    {
        $property = $this->propertyId();
        if ($property === null) {
            return [];
        }
        // Joined as a derived table, which MySQL builds once. As `v.value IN
        // (SELECT … GROUP BY …)` it ran the grouping again for every
        // identifier: over an hour on IWAC's 34,000.
        $rows = $this->connection->fetchAllAssociative(
            'SELECT v.value, v.resource_id, r.resource_type FROM (
                 SELECT d.value FROM value d
                 WHERE d.property_id = :p AND d.value LIKE :prefix
                 GROUP BY d.value HAVING COUNT(DISTINCT d.resource_id) > 1
             ) s
             JOIN value v ON v.value = s.value AND v.property_id = :p
             JOIN resource r ON r.id = v.resource_id
             ORDER BY v.value, v.resource_id',
            ['p' => $property, 'prefix' => 'iwac-%']
        );
        $types = array_flip(IwacIdentifier::ENTITY_CLASSES);
        $shared = [];
        foreach ($rows as $row) {
            $type = $types[(string) $row['resource_type']] ?? null;
            $value = (string) $row['value'];
            if ($type === null || IwacIdentifier::typeOf($value) === null) {
                continue;
            }
            $shared[$value][(int) $row['resource_id']] = ['id' => (int) $row['resource_id'], 'type' => $type];
        }
        return array_filter(
            array_map(static fn (array $records): array => array_values($records), $shared),
            static fn (array $records): bool => count($records) > 1
        );
    }

    /**
     * Public items and item sets with no `iwac-` identifier: their URLs stay
     * numeric until one is assigned.
     *
     * @return array{items:int,item_sets:int}
     */
    public function publicWithoutIdentifier(): array
    {
        $counts = [IwacIdentifier::ITEMS => 0, IwacIdentifier::ITEM_SETS => 0];
        $property = $this->propertyId();
        $rows = $this->connection->fetchAllAssociative(
            'SELECT r.resource_type, COUNT(*) AS n FROM resource r
             WHERE r.is_public = 1 AND r.resource_type IN (:types)
               AND NOT EXISTS (
                   SELECT 1 FROM value v
                   WHERE v.resource_id = r.id AND v.property_id = :p AND v.is_public = 1 AND v.value LIKE :prefix
               )
             GROUP BY r.resource_type',
            ['types' => array_values(IwacIdentifier::ENTITY_CLASSES), 'p' => $property ?? 0, 'prefix' => 'iwac-%'],
            ['types' => Connection::PARAM_STR_ARRAY]
        );
        $types = array_flip(IwacIdentifier::ENTITY_CLASSES);
        foreach ($rows as $row) {
            $type = $types[(string) $row['resource_type']] ?? null;
            if ($type !== null) {
                $counts[$type] = (int) $row['n'];
            }
        }
        return ['items' => $counts[IwacIdentifier::ITEMS], 'item_sets' => $counts[IwacIdentifier::ITEM_SETS]];
    }

    /**
     * Who owns each identifier: the lowest resource id carrying it publicly.
     *
     * @param list<string> $identifiers
     */
    private function loadOwners(string $resourceType, array $identifiers): void
    {
        $entity = IwacIdentifier::ENTITY_CLASSES[$resourceType] ?? null;
        $identifiers = array_values(array_filter(
            $identifiers,
            fn (string $value): bool => !array_key_exists($value, $this->owners[$resourceType] ?? [])
        ));
        if ($entity === null || $identifiers === []) {
            return;
        }
        foreach ($identifiers as $identifier) {
            $this->owners[$resourceType][$identifier] = null;
        }
        $property = $this->propertyId();
        if ($property === null) {
            return;
        }
        foreach (array_chunk($identifiers, self::SLICE) as $slice) {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT v.value, MIN(v.resource_id) AS id FROM value v
                 JOIN resource r ON r.id = v.resource_id
                 WHERE v.property_id = :p AND v.value IN (:values) AND r.resource_type = :t AND v.is_public = 1
                 GROUP BY v.value',
                ['p' => $property, 'values' => $slice, 't' => $entity],
                ['values' => Connection::PARAM_STR_ARRAY]
            );
            foreach ($rows as $row) {
                $value = (string) $row['value'];
                // The column's collation is case-insensitive: keep the row
                // only for the exact (lowercase) identifier asked for.
                if (in_array($value, $slice, true)) {
                    $this->owners[$resourceType][$value] = (int) $row['id'];
                }
            }
        }
    }

    /** The id of dcterms:identifier, looked up once. */
    private function propertyId(): ?int
    {
        if (!$this->propertyResolved) {
            $this->propertyResolved = true;
            $id = $this->connection->fetchOne(
                'SELECT p.id FROM property p JOIN vocabulary v ON v.id = p.vocabulary_id
                 WHERE v.namespace_uri = :ns AND p.local_name = :name',
                ['ns' => 'http://purl.org/dc/terms/', 'name' => 'identifier']
            );
            $this->propertyId = $id !== false && $id !== null ? (int) $id : null;
        }
        return $this->propertyId;
    }
}
