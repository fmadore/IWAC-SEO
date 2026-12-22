<?php
declare(strict_types=1);

namespace IwacSeo\Router;

/**
 * Core's `site/item-set` (`/item-set/:item-set-id`, the item browse of one
 * set), with collection identifiers. It is what ItemSetRepresentation::siteUrl()
 * assembles, and what `/item-set/123` actually matches: it is declared after
 * `site/resource-id` among the site's children, and Laminas tries children of
 * equal priority last-declared first.
 */
final class ItemSetRoute extends IdentifierSegment
{
    protected function idParam(): string
    {
        return 'item-set-id';
    }

    protected function kind(array $params): string
    {
        return IwacIdentifier::ITEM_SETS;
    }

    protected function canonicalIsIdentifier(array $params): bool
    {
        return true;
    }
}
