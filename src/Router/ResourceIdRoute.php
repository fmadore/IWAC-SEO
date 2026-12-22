<?php
declare(strict_types=1);

namespace IwacSeo\Router;

/**
 * Core's `site/resource-id` (`/:controller/:id[/:action]`), with identifiers.
 *
 * Controller `item` serves item identifiers (article, issue, video, document,
 * image, reference, index) and controller `item-set` collection identifiers:
 * core's ItemRepresentation::siteUrl() builds item links here, and the theme
 * and core's admin build item-set links here too, beside the `site/item-set`
 * route ItemSetRepresentation::siteUrl() uses. Both print `/item-set/…`. A
 * kind under the other controller does not match. The canonical form is the
 * identifier for the show action (or none); any other action, and every other
 * controller (media), keep the numeric id.
 */
final class ResourceIdRoute extends IdentifierSegment
{
    private const KINDS = [
        'item'     => IwacIdentifier::ITEMS,
        'item-set' => IwacIdentifier::ITEM_SETS,
    ];

    protected function idParam(): string
    {
        return 'id';
    }

    protected function kind(array $params): ?string
    {
        $controller = $params['controller'] ?? null;
        return is_string($controller) ? (self::KINDS[$controller] ?? null) : null;
    }

    protected function canonicalIsIdentifier(array $params): bool
    {
        return $this->action($params) === 'show';
    }
}
