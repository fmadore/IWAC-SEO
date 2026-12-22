<?php
declare(strict_types=1);

namespace IwacSeo\Test\Service;

use IwacSeo\Service\UrlPolicy;
use PHPUnit\Framework\TestCase;

final class UrlPolicyTest extends TestCase
{
    public function testTrackingIsRemovedAndPaginationPreserved(): void
    {
        self::assertSame('https://example.test/items?page=2', UrlPolicy::canonical('https://example.test/items?utm_source=email&page=2#top'));
        self::assertFalse(UrlPolicy::isFiltered('https://example.test/items?page=2&utm_source=email'));
        self::assertSame('https://example.test/items', UrlPolicy::canonical('https://example.test/items?page=1&gclid=abc'));
    }

    public function testOwnHostAcceptsTheRequestHostOrThePinnedPublicOrigin(): void
    {
        $id = 'https://islam.zmo.de/s/afrique_ouest/item/2231';
        self::assertTrue(UrlPolicy::isOwnHost($id, 'ISLAM.zmo.de'));
        self::assertFalse(UrlPolicy::isOwnHost($id, 'omeka.internal'));
        self::assertFalse(UrlPolicy::isOwnHost('/s/afrique_ouest/item/2231', 'islam.zmo.de'));

        putenv('IWAC_SEO_PUBLIC_ORIGIN=https://islam.zmo.de');
        try {
            // Behind a proxy that rewrites Host, the canonical still names the public origin.
            self::assertTrue(UrlPolicy::isOwnHost($id, 'omeka.internal'));
            self::assertFalse(UrlPolicy::isOwnHost('https://evil.example/s/x/item/1', 'omeka.internal'));
        } finally {
            putenv('IWAC_SEO_PUBLIC_ORIGIN');
        }
    }

    public function testPublicOriginRewritesUrlsAndAMalformedOneIsIgnoredNotThrown(): void
    {
        $url = 'http://omeka.internal:8080/s/westafrica/item/1?page=2';
        self::assertSame($url, UrlPolicy::publicUrl($url));
        self::assertNull(UrlPolicy::originError());

        putenv('IWAC_SEO_PUBLIC_ORIGIN=https://islam.zmo.de/');
        try {
            self::assertSame('https://islam.zmo.de/s/westafrica/item/1?page=2', UrlPolicy::publicUrl($url));
            self::assertNull(UrlPolicy::originError());

            // A path makes it no origin: the page keeps rendering on Omeka's own URL.
            putenv('IWAC_SEO_PUBLIC_ORIGIN=https://islam.zmo.de/s/afrique_ouest');
            self::assertSame($url, UrlPolicy::publicUrl($url));
            self::assertNotNull(UrlPolicy::originError());
        } finally {
            putenv('IWAC_SEO_PUBLIC_ORIGIN');
        }
    }

    public function testFiltersAreNotMadeIndexableByPagination(): void
    {
        self::assertTrue(UrlPolicy::isFiltered('https://example.test/items?page=2&search=islam'));
        self::assertTrue(UrlPolicy::isFiltered('https://example.test/items?page[]=2'));
    }

    public function testParameterNamesAndRepeatedValuesAreKeptAsWritten(): void
    {
        // parse_str() would hand back f_country, and one country of the two.
        $url = 'https://islam.zmo.de/afrique_ouest/recherche';
        self::assertSame(
            $url . '?f.country=Togo&f.country=B%C3%A9nin&q=hadj%20omra',
            UrlPolicy::canonical($url . '?q=hadj+omra&f.country=Togo&f.country=B%C3%A9nin')
        );
        self::assertTrue(UrlPolicy::isFiltered($url . '?f.country=Togo'));
    }

    public function testClickIdentifiersNeitherReachTheCanonicalNorHideThePage(): void
    {
        $url = 'https://islam.zmo.de/afrique_ouest/item/iwac-article-0000001';
        foreach (['srsltid=AfmB', 'mc_cid=1&mc_eid=2', 'yclid=3', '_gl=1*x&_ga=2', 'gbraid=4', 'UTM_Source=x', 'mtm_campaign=y'] as $query) {
            self::assertSame($url, UrlPolicy::canonical($url . '?' . $query), $query);
            self::assertFalse(UrlPolicy::isFiltered($url . '?' . $query), $query);
        }
    }

    public function testANumericQueryKeyIsKeptNotFatal(): void
    {
        // parse_str() yields int keys for these; strtolower() used to throw a
        // TypeError under strict_types, turning "?0=1" into an HTTP 500.
        $base = 'https://islam.zmo.de/s/afrique_ouest/item';
        self::assertSame($base . '?0=1', UrlPolicy::canonical($base . '?0=1'));
        self::assertSame($base . '?123=x&page=2', UrlPolicy::canonical($base . '?utm_source=a&123=x&page=2'));
        self::assertTrue(UrlPolicy::isFiltered($base . '?0=1'));
        self::assertTrue(UrlPolicy::isFiltered($base . '?7=&page=3'));
    }

    public function testAFileUrlOnTheRequestHostMovesToThePublicOrigin(): void
    {
        $server = $_SERVER;
        $_SERVER['HTTP_HOST'] = 'omeka:8080';
        putenv('IWAC_SEO_PUBLIC_ORIGIN=https://islam.zmo.de');
        try {
            self::assertSame('https://islam.zmo.de/files/large/abc.jpg', UrlPolicy::publicFileUrl('http://omeka:8080/files/large/abc.jpg'));
            self::assertSame('https://islam.zmo.de/files/original/a.pdf', UrlPolicy::publicFileUrl('/files/original/a.pdf'));
            // Omeka's own server URL can name the public host by its old scheme.
            self::assertSame('https://islam.zmo.de/files/b.pdf', UrlPolicy::publicFileUrl('http://islam.zmo.de/files/b.pdf'));
            // A remote file store or CDN is somebody else's host: kept.
            self::assertSame('https://cdn.example.org/files/a.jpg', UrlPolicy::publicFileUrl('https://cdn.example.org/files/a.jpg'));
            self::assertSame('//cdn.example.org/a.jpg', UrlPolicy::publicFileUrl('//cdn.example.org/a.jpg'));
        } finally {
            putenv('IWAC_SEO_PUBLIC_ORIGIN');
            $_SERVER = $server;
        }
    }

    public function testAFileUrlIsUntouchedWithoutAPinnedOriginOrARequest(): void
    {
        $server = $_SERVER;
        $_SERVER['HTTP_HOST'] = 'omeka:8080';
        try {
            self::assertSame('http://omeka:8080/files/a.jpg', UrlPolicy::publicFileUrl('http://omeka:8080/files/a.jpg'));
            putenv('IWAC_SEO_PUBLIC_ORIGIN=https://islam.zmo.de');
            unset($_SERVER['HTTP_HOST'], $_SERVER['SERVER_NAME']);
            // A CLI run (the cron) has no request host to recognise.
            self::assertSame('http://omeka:8080/files/b.jpg', UrlPolicy::publicFileUrl('http://omeka:8080/files/b.jpg'));
        } finally {
            putenv('IWAC_SEO_PUBLIC_ORIGIN');
            $_SERVER = $server;
        }
    }
}
