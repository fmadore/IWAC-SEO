<?php
declare(strict_types=1);

namespace IwacSeo\Test\Double;

use IwacSeo\Router\IdentifierResolverInterface;

/**
 * Identifiers over an array, with the lookup's ownership rule (an identifier
 * on two records belongs to the lowest id), counting the calls a database
 * lookup would turn into queries.
 */
final class InMemoryIdentifierResolver implements IdentifierResolverInterface
{
    /** @var list<array{string,array<int>}> every prefetch() call: [type, ids] */
    public array $prefetches = [];

    /** @param array<string,array<int,string>> $identifiers type => id => identifier */
    public function __construct(private array $identifiers = [])
    {
    }

    public function identifierFor(string $resourceType, int $id): ?string
    {
        $identifier = $this->identifiers[$resourceType][$id] ?? null;
        return $identifier !== null && $this->idFor($resourceType, $identifier) === $id ? $identifier : null;
    }

    public function idFor(string $resourceType, string $identifier): ?int
    {
        $owners = array_keys($this->identifiers[$resourceType] ?? [], $identifier, true);
        return $owners === [] ? null : min($owners);
    }

    public function prefetch(string $resourceType, array $ids): void
    {
        $this->prefetches[] = [$resourceType, $ids];
    }
}
