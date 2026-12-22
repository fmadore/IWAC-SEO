<?php
declare(strict_types=1);

namespace IwacSeo\Router;

use Laminas\Router\Http\RouteMatch;
use Laminas\Stdlib\RequestInterface as Request;

/**
 * A core resource route whose id position also takes an IWAC identifier.
 *
 * match() accepts the numeric id as before, and an identifier (any case) in
 * its place, which it resolves to the numeric id: the route match core's
 * controllers read is the one they always read. The match is flagged
 * {@see self::NON_CANONICAL} when the URL it came from is not the one
 * assemble() would build — a numeric id whose record owns an identifier, an
 * identifier not in lowercase, an identifier where the canonical form is
 * numeric (another action) — and the redirect listener answers it with a 301.
 * An identifier that names no record, or a kind the route does not serve,
 * is no match, so routing goes on as core's would and ends in a 404.
 *
 * assemble() writes the identifier wherever the canonical form is the
 * identifier. Every link core and the modules print goes through these routes
 * (siteUrl(), url(), hyperlink), so this one substitution switches them all.
 *
 * With identifier URLs off ({@see PublicUrls::resolver()} null) both behave
 * like core's Segment: an identifier never matches, an id assembles as is.
 */
abstract class IdentifierSegment extends WrappedSegment
{
    /** Route-match flag: the request's id position is not in its canonical form. */
    public const NON_CANONICAL = '__IWACSEO_NONCANONICAL_ID__';

    protected function constraints(array $constraints): array
    {
        $param = $this->idParam();
        $constraints[$param] = '(?:' . ($constraints[$param] ?? '\d+') . ')|' . IwacIdentifier::ROUTE_CONSTRAINT;
        return $constraints;
    }

    /** The route parameter that carries the id. */
    abstract protected function idParam(): string;

    /**
     * The kind of record these parameters address (IwacIdentifier::ITEMS or
     * ITEM_SETS), or null when the route serves no identifier for them.
     *
     * @param array<mixed> $params
     */
    abstract protected function kind(array $params): ?string;

    /**
     * Whether the canonical URL for these parameters carries the identifier
     * (true) or the numeric id (false). Called only when kind() is not null.
     *
     * @param array<mixed> $params
     */
    abstract protected function canonicalIsIdentifier(array $params): bool;

    public function match(Request $request, $pathOffset = null, array $options = []): ?RouteMatch
    {
        $match = $this->matchSegment($request, $pathOffset, $options);
        if ($match === null) {
            return null;
        }
        $param = $this->idParam();
        $value = (string) $match->getParam($param);
        $params = $match->getParams();
        $kind = $this->kind($params);
        $resolver = PublicUrls::resolver();

        if (ctype_digit($value)) {
            if (
                $kind !== null && $resolver !== null && $this->canonicalIsIdentifier($params)
                && $resolver->identifierFor($kind, (int) $value) !== null
            ) {
                $match->setParam(self::NON_CANONICAL, true);
            }
            return $match;
        }

        // An identifier in the id position.
        $identifier = strtolower($value);
        if ($kind === null || $resolver === null || !IwacIdentifier::isValid($kind, $identifier)) {
            return null;
        }
        $id = $resolver->idFor($kind, $identifier);
        if ($id === null) {
            return null;
        }
        $match->setParam($param, (string) $id);
        if (
            $value !== $identifier
            || !$this->canonicalIsIdentifier($params)
            || $resolver->identifierFor($kind, $id) !== $identifier
        ) {
            $match->setParam(self::NON_CANONICAL, true);
        }
        return $match;
    }

    public function assemble(array $params = [], array $options = []): string
    {
        $param = $this->idParam();
        $id = $params[$param] ?? null;
        if ((is_int($id) || (is_string($id) && ctype_digit($id))) && PublicUrls::identifierUrlsActive()) {
            $kind = $this->kind($params);
            if ($kind !== null && $this->canonicalIsIdentifier($params)) {
                $params[$param] = PublicUrls::resourceKey($kind, (int) $id);
            }
        }
        return $this->assembleSegment($params, $options);
    }

    /**
     * The action the parameters name, falling back to the route's default.
     *
     * @param array<mixed> $params
     */
    protected function action(array $params): string
    {
        return (string) ($params['action'] ?? $this->defaults['action'] ?? '');
    }
}
