<?php
declare(strict_types=1);

namespace IwacSeo\Controller\Concern;

use IwacSeo\Service\HttpCache;
use Laminas\Http\Response;
use Omeka\Api\Representation\AbstractResourceEntityRepresentation;
use Omeka\Api\Representation\SitePageRepresentation;

/**
 * Body-and-headers plumbing for the module's non-HTML endpoints (sitemap,
 * robots, unAPI, citation downloads).
 *
 * These controllers return raw XML/text/JSON rather than a ViewModel, so each
 * had hand-rolled its own `status()`, `notFound()`, `xml()`, `text()`,
 * `body()` and `fileResponse()` — six near-identical private helpers across
 * three classes. The one behavioural rule they share is worth stating once:
 * every machine-readable representation is served `X-Robots-Tag: noindex`, so
 * the raw feed never competes with the HTML page it describes. The citation
 * documents (the /cite downloads, unAPI's Zotero RDF and format list) are
 * also cacheable, through {@see respondCacheable()}.
 *
 * Requires the using class to be a Laminas AbstractActionController (for
 * getResponse()).
 */
trait SendsResponses
{
    use HttpMessages;

    /**
     * @param array<string,string> $headers extra header lines
     */
    private function respond(
        string $body,
        string $contentType,
        int $status = 200,
        array $headers = [],
        bool $noindex = true
    ): Response {
        $response = $this->httpResponse();
        $response->setStatusCode($status);
        $response->setContent($body);

        $responseHeaders = $response->getHeaders();
        $responseHeaders->addHeaderLine('Content-Type', $contentType);
        if ($noindex) {
            $responseHeaders->addHeaderLine('X-Robots-Tag', 'noindex');
        }
        foreach ($headers as $name => $value) {
            $responseHeaders->addHeaderLine($name, $value);
        }
        return $response;
    }

    /**
     * A generated document with cache validators ({@see HttpCache}): a strong
     * ETag over the body, the record's last change as Last-Modified, and a
     * short public max-age, so a reference manager or a cache revalidates
     * cheaply. A conditional GET whose copy is current is answered 304, with
     * the validators, the extra headers that do not describe a body, and no body.
     *
     * @param array<string,string> $headers extra header lines; all but the
     *   Content-* ones go on the 304 too: a cross-origin client revalidating
     *   with its own If-None-Match can read the answer only if it carries
     *   Access-Control-Allow-Origin
     * @param int $maxAge the public max-age in seconds; 0 sends no Cache-Control
     *   (the validators still let a client revalidate)
     */
    private function respondCacheable(
        string $body,
        string $contentType,
        ?\DateTimeInterface $modified,
        int $status = 200,
        array $headers = [],
        int $maxAge = HttpCache::MAX_AGE
    ): Response {
        $etag = HttpCache::etag($body);
        $validators = $maxAge > 0 ? ['Cache-Control' => 'public, max-age=' . $maxAge] : [];
        $validators['ETag'] = $etag;
        $lastModified = HttpCache::lastModified($modified);
        if ($lastModified !== null) {
            $validators['Last-Modified'] = $lastModified;
        }

        $request = $this->httpRequest();
        if (
            ($request->isGet() || $request->isHead())
            && HttpCache::notModified(
                $etag,
                $modified,
                self::requestHeader($request, 'If-None-Match'),
                self::requestHeader($request, 'If-Modified-Since')
            )
        ) {
            $response = $this->respondWithStatus(304);
            $response->setContent('');
            $responseHeaders = $response->getHeaders();
            // Content-* lines describe the body a 304 does not carry.
            $kept = array_filter(
                $headers,
                static fn (string $name): bool => stripos($name, 'Content-') !== 0,
                ARRAY_FILTER_USE_KEY
            );
            foreach ($validators + $kept + ['X-Robots-Tag' => 'noindex'] as $name => $value) {
                $responseHeaders->addHeaderLine($name, $value);
            }
            return $response;
        }
        return $this->respond($body, $contentType, $status, $validators + $headers);
    }

    /** When a record or page last changed, else when it was made; null when it cannot say. */
    private static function lastChange(AbstractResourceEntityRepresentation|SitePageRepresentation $source): ?\DateTimeInterface
    {
        try {
            $date = $source->modified() ?? $source->created();
        } catch (\Throwable $e) {
            return null;
        }
        return $date instanceof \DateTimeInterface ? $date : null;
    }

    /** A request header's value, or null when it is absent or unreadable. */
    private static function requestHeader(object $request, string $name): ?string
    {
        try {
            $header = $request->getHeader($name);
        } catch (\Throwable $e) {
            return null; // a malformed date, say: no condition to meet
        }
        return is_object($header) ? (string) $header->getFieldValue() : null;
    }

    /** A bare status response with no body (404, 406 …). */
    private function respondWithStatus(int $code): Response
    {
        $response = $this->httpResponse();
        $response->setStatusCode($code);
        return $response;
    }
}
