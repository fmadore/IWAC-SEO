<?php
declare(strict_types=1);

namespace IwacSeo\Service;

use Laminas\Http\Client as HttpClient;
use Laminas\Http\Response;

/**
 * Submits changed URLs to IndexNow (Bing, Yandex and other participating
 * engines) so they are crawled sooner. One POST carries up to 10,000 URLs.
 *
 * Google is deliberately NOT pinged: its sitemap-ping endpoint was retired in
 * 2023, and Google discovers content through the robots.txt `Sitemap:` line and
 * Search Console instead.
 */
class Pinger
{
    private const ENDPOINT = 'https://api.indexnow.org/indexnow';
    private const MAX_URLS = 10000;

    /** How much of an answer's text is kept, in characters. */
    private const MAX_EXPLANATION = 500;

    /** The submission could not be sent: no response, or nothing valid to send. */
    public const NOT_SENT = 0;

    public function __construct(private readonly HttpClient $httpClient)
    {
    }

    /**
     * @param string[] $urls
     * @return PingAnswer the HTTP status IndexNow answered (200/202 when
     *   accepted) and what its body says, or {@see NOT_SENT} when there was
     *   nothing valid to send; {@see PingOutcome::fromStatus()} classifies it
     * @throws \Throwable a transport failure (DNS, TLS, timeout), left to the
     *   caller to log: swallowed here, it was never reported anywhere
     */
    public function submitIndexNow(string $host, string $key, string $keyLocation, array $urls): PingAnswer
    {
        $urls = array_values(array_unique(array_filter($urls)));
        if (!IndexNowKey::isValid($key) || $urls === []) {
            return new PingAnswer(self::NOT_SENT);
        }
        $urls = array_slice($urls, 0, self::MAX_URLS);

        $payload = json_encode([
            'host'        => $host,
            'key'         => $key,
            'keyLocation' => $keyLocation,
            'urlList'     => $urls,
        ]);
        if ($payload === false) {
            return new PingAnswer(self::NOT_SENT);
        }

        // Clone so per-request state never leaks into the shared client.
        $client = clone $this->httpClient;
        $client->setUri(self::ENDPOINT);
        $client->setMethod('POST');
        $client->setOptions(['timeout' => 10]);
        $client->setHeaders(['Content-Type' => 'application/json; charset=utf-8']);
        $client->setRawBody($payload);
        $response = $client->send();
        return new PingAnswer((int) $response->getStatusCode(), self::explanation($response, $key));
    }

    /**
     * The answer's body as one line of plain text: the status says that a
     * submission was refused, the body why.
     *
     * The text comes from outside, perhaps from a proxy as an HTML page, so
     * no markup is let through to the log. The key is removed before the text
     * is cut, or the cut could leave half of it.
     */
    private static function explanation(Response $response, string $key): string
    {
        try {
            $text = Text::clean($response->getBody());
        } catch (\Throwable $e) {
            // A body that cannot be decoded is still an answer. Thrown on, it
            // would pass for a transport failure and the batch be sent again.
            return '';
        }
        $text = preg_replace('~<(script|style)\b.*?</\1\s*>|<[a-z/!?][^>]*>?~is', ' ', $text) ?? '';
        $text = str_ireplace($key, '[key]', $text);
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        return mb_strlen($text) > self::MAX_EXPLANATION
            ? mb_substr($text, 0, self::MAX_EXPLANATION - 1) . '…'
            : $text;
    }

    public static function accepted(int $status): bool
    {
        return $status >= 200 && $status < 300;
    }

    /**
     * Whether a failed submission is worth retrying: no answer, a server
     * error, a timeout or rate limiting. Any other 4xx (400 bad request, 403
     * key not valid, 422 URLs not of this host) will fail the same way again.
     */
    public static function retryable(int $status): bool
    {
        return $status === self::NOT_SENT || $status === 408 || $status === 429 || $status >= 500;
    }
}
