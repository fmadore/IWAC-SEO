<?php
declare(strict_types=1);

namespace IwacSeo\Test\Integration;

use IwacSeo\Service\PingAnswer;
use IwacSeo\Service\Pinger;
use IwacSeo\Service\PingOutcome;
use Laminas\Http\Client;
use Laminas\Http\Client\Adapter\Test as TestAdapter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Pinger reports what IndexNow answered, through Laminas' real HTTP client
 * with its test adapter standing in for the network.
 */
final class PingerTest extends TestCase
{
    private const URLS = ['https://islam.zmo.de/s/afrique_ouest/item/1'];

    private const KEY = 'a1b2c3d4e5f60718';

    private TestAdapter $adapter;

    private Pinger $pinger;

    protected function setUp(): void
    {
        $this->adapter = new TestAdapter();
        $client = new Client();
        $client->setAdapter($this->adapter);
        $this->pinger = new Pinger($client);
    }

    private function submit(string $key = self::KEY): PingAnswer
    {
        return $this->pinger->submitIndexNow('islam.zmo.de', $key, 'https://islam.zmo.de/' . $key . '.txt', self::URLS);
    }

    /** What the Pinger makes of a 403 with this body. */
    private function explain(string $body, string $headers = ''): string
    {
        $this->adapter->setResponse("HTTP/1.1 403 Forbidden\r\n" . $headers . "\r\n" . $body);
        $answer = $this->submit();
        self::assertSame(403, $answer->status, 'the body never changes the status');
        return $answer->explanation;
    }

    public function testReturnsTheStatusIndexNowAnswered(): void
    {
        $this->adapter->setResponse("HTTP/1.1 202 Accepted\r\n\r\n");
        $this->assertSame(202, $this->submit()->status);
        $this->assertSame(PingOutcome::Accepted, PingOutcome::fromStatus(202));

        $this->adapter->setResponse("HTTP/1.1 403 Forbidden\r\n\r\n");
        $this->assertSame(403, $this->submit()->status);

        $this->adapter->setResponse("HTTP/1.1 503 Service Unavailable\r\n\r\n");
        $this->assertSame(503, $this->submit()->status);
    }

    /** @return array<string,array{string,string}> body => what is kept of it */
    public static function bodies(): array
    {
        $json = '{"errorCode":"UserForbiddedToAccessSite","message":"User is unauthorized to access the site.","details":null}';
        return [
            'JSON, as Bing sends it' => [$json, $json],
            'nothing' => ['', ''],
            'several lines become one' => ["Key not valid.\r\n\tCheck  the\u{a0}file.\n", 'Key not valid. Check the file.'],
            'a page from a proxy: its text, without styles' => [
                "<!DOCTYPE html><html><head><style type='text/css'>body > p { margin: 0 }</style><title>Microsoft</title></head>"
                . '<body><h2>The request is blocked.</h2><script>if (1 < 2) { track(); }</script><p>Ref&nbsp;A</body></html>',
                'Microsoft The request is blocked. Ref&nbsp;A',
            ],
            // Nested and unclosed tags are what a simple pattern lets through.
            'markup never survives, closed or not' => ['<<p>p><img/onerror=alert(1)>Blocked<a href=//evil.test', '< p> Blocked'],
            'a sign that opens no tag stays' => ['{"message":"send < 10000 URLs, <10 a second"}', '{"message":"send < 10000 URLs, <10 a second"}'],
            'invalid UTF-8, which json_encode() refuses' => ["Acc\xE8s refus\xE9\x00", 'Acc?s refus?'],
        ];
    }

    #[DataProvider('bodies')]
    public function testARefusalSaysWhyInOnePlainLine(string $body, string $expected): void
    {
        $this->assertSame($expected, $this->explain($body));
    }

    public function testTheKeyIsTakenOutOfTheExplanation(): void
    {
        $this->assertSame(
            'No [key] at https://islam.zmo.de/[key].txt',
            $this->explain('No ' . strtoupper(self::KEY) . ' at https://islam.zmo.de/' . self::KEY . '.txt')
        );
    }

    public function testALongExplanationIsCutWithNoPieceOfTheKeyLeft(): void
    {
        // The 500th character falls in the middle of the key.
        $explanation = $this->explain(str_repeat('é', 490) . self::KEY . str_repeat(' more', 200));

        $this->assertSame(500, mb_strlen($explanation));
        $this->assertStringEndsWith('é[key] mor…', $explanation);

        $exact = str_repeat('é', 500);
        $this->assertSame($exact, $this->explain($exact), 'nothing is cut at the limit itself');
    }

    /** The client asks for compression, so the raw body can be binary. */
    public function testTheExplanationIsDecodedFirst(): void
    {
        $gzip = (string) gzencode('Key not valid');
        $this->assertSame('Key not valid', $this->explain($gzip, "Content-Encoding: gzip\r\n"));
        $this->assertSame(
            'Key not valid',
            $this->explain(dechex(strlen($gzip)) . "\r\n" . $gzip . "\r\n0\r\n\r\n", "Content-Encoding: gzip\r\nTransfer-Encoding: chunked\r\n")
        );
    }

    /**
     * Laminas throws on a body it cannot decode. Let through, that would pass
     * for a transport failure, and an answered batch would be sent again.
     */
    public function testAnUndecodableBodyIsStillAnAnswer(): void
    {
        $this->assertSame('', $this->explain('not gzip', "Content-Encoding: gzip\r\n"));
        $this->assertSame('', $this->explain('not chunked', "Transfer-Encoding: chunked\r\n"));

        $this->adapter->setResponse("HTTP/1.1 202 Accepted\r\nContent-Encoding: gzip\r\n\r\nnot gzip");
        $this->assertSame(202, $this->submit()->status);
    }

    /** The caller (the drain job) logs it; swallowed here, nothing ever did. */
    public function testATransportFailureReachesTheCaller(): void
    {
        $this->adapter->setNextRequestWillFail(true);
        $this->expectException(\Laminas\Http\Client\Adapter\Exception\RuntimeException::class);
        $this->submit();
    }

    /** A key IndexNow could never verify is not sent at all. */
    public function testAMalformedKeyIsNeverSent(): void
    {
        $this->adapter->setResponse("HTTP/1.1 200 OK\r\n\r\n");
        // Armed to fail the next connection: if either malformed submission
        // reached the network it would consume this, and the well-formed one
        // below would succeed.
        $this->adapter->setNextRequestWillFail(true);
        $this->assertSame(Pinger::NOT_SENT, $this->submit('not-hex!')->status);
        $this->assertSame(Pinger::NOT_SENT, $this->submit('abc')->status);

        try {
            $this->submit();
            $this->fail('the first real connection fails as armed');
        } catch (\Laminas\Http\Client\Adapter\Exception\RuntimeException) {
        }
        $this->assertSame(200, $this->submit()->status);
    }
}
