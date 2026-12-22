<?php
declare(strict_types=1);

namespace IwacSeo\Router;

use Laminas\Router\Exception\InvalidArgumentException;
use Laminas\Router\Http\RouteInterface;
use Laminas\Router\Http\RouteMatch;
use Laminas\Router\Http\Segment;
use Laminas\Stdlib\ArrayUtils;
use Laminas\Stdlib\RequestInterface as Request;

/**
 * A core Segment route with this module's behaviour around it.
 *
 * It holds the Segment instead of extending it: Laminas marks the class
 * `@final` from laminas-router 3.19 (Omeka S 4.3) and closes it in 4.0. The
 * route is configured, created by the route plugin manager and nested under a
 * Part route exactly as a Segment is.
 *
 * It implements the older of Laminas's two names for the HTTP route
 * interface, which 4.2's laminas-router has and 4.3's still accepts.
 */
abstract class WrappedSegment implements RouteInterface
{
    /** Set and read by Laminas's route stacks, as on its own route classes. */
    public ?int $priority = null;

    protected readonly Segment $segment;

    /** @var array<string,mixed> */
    protected readonly array $defaults;

    /**
     * What the last assemble() consumed, when it was not the Segment's doing.
     *
     * @var list<string>|null
     */
    private ?array $assembled = null;

    /**
     * @param array<string,string> $constraints
     * @param array<string,mixed> $defaults
     */
    final public function __construct(string $route, array $constraints = [], array $defaults = [])
    {
        $this->defaults = $defaults;
        $this->segment = new Segment($route, $this->constraints($constraints), $defaults);
    }

    /** @param iterable<string,mixed> $options */
    public static function factory($options = []): static
    {
        $options = is_array($options) ? $options : ArrayUtils::iteratorToArray($options);
        if (!isset($options['route'])) {
            throw new InvalidArgumentException('Missing "route" in options array');
        }
        return new static($options['route'], $options['constraints'] ?? [], $options['defaults'] ?? []);
    }

    /**
     * $pathOffset is an int under a Part route, null for a route matched alone.
     *
     * @param int|null $pathOffset
     * @param array<mixed> $options
     */
    abstract public function match(Request $request, $pathOffset = null, array $options = []): ?RouteMatch;

    /**
     * @param array<mixed> $params
     * @param array<mixed> $options
     */
    abstract public function assemble(array $params = [], array $options = []): string;

    /** @return array<mixed> */
    public function getAssembledParams(): array
    {
        return $this->assembled ?? $this->segment->getAssembledParams();
    }

    /**
     * The constraints the Segment is built with.
     *
     * @param array<string,string> $constraints
     * @return array<string,string>
     */
    protected function constraints(array $constraints): array
    {
        return $constraints;
    }

    /**
     * @param int|null $pathOffset
     * @param array<mixed> $options
     */
    protected function matchSegment(Request $request, $pathOffset, array $options): ?RouteMatch
    {
        $match = $this->segment->match($request, $pathOffset, $options);
        return $match instanceof RouteMatch ? $match : null;
    }

    /**
     * @param array<mixed> $params
     * @param array<mixed> $options
     */
    protected function assembleSegment(array $params, array $options): string
    {
        $this->assembled = null;
        return (string) $this->segment->assemble($params, $options);
    }

    /**
     * Record a path this route wrote itself, and the parameters in it: Part
     * withholds those from the child routes.
     *
     * @param list<string> $consumed
     */
    protected function assembledAs(string $path, array $consumed): string
    {
        $this->assembled = $consumed;
        return $path;
    }
}
