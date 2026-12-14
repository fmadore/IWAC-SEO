<?php
declare(strict_types=1);

namespace IwacSeo\Test\Integration;

use IwacSeo\Controller\SitemapController;
use IwacSeo\Service\HttpCache;
use IwacSeo\Service\Hreflang;
use IwacSeo\Service\LlmsTxt;
use IwacSeo\Service\RobotsTxt;
use IwacSeo\Service\SettingsGate;
use IwacSeo\Service\Sitemap\SitemapDocument;
use IwacSeo\Service\SitemapGenerator;
use IwacSeo\Service\SiteResolver;
use Laminas\Http\PhpEnvironment\Request;
use Laminas\Http\Response;
use Laminas\Mvc\Controller\Plugin\Url;
use Laminas\Mvc\Controller\PluginManager;
use Laminas\Mvc\MvcEvent;
use Laminas\Router\RouteMatch;
use Laminas\ServiceManager\ServiceManager;
use Omeka\Api\Representation\SiteRepresentation;
use Omeka\Settings\Settings;
use PHPUnit\Framework\TestCase;

/**
 * The sitemap documents are the largest responses the module serves, and
 * crawlers revalidate them: an unchanged document must cost a 304, not the
 * whole chunk again.
 */
final class SitemapControllerTest extends TestCase
{
    /** 2026-01-15 12:00:00 UTC, the document's generation time. */
    private const GENERATED = 1768478400;
    private const GENERATED_HTTP = 'Thu, 15 Jan 2026 12:00:00 GMT';

    public function testAChunkCarriesItsValidatorsAndTheConfiguredLifetime(): void
    {
        $response = $this->dispatch(['action' => 'items', 'chunk' => '1']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('<urlset/>', $response->getContent());
        self::assertSame(self::GENERATED_HTTP, $this->header($response, 'Last-Modified'));
        self::assertSame(HttpCache::etag('<urlset/>'), $this->header($response, 'ETag'));
        self::assertSame('max-age=86400, public', $this->header($response, 'Cache-Control'));
        self::assertSame('noindex', $this->header($response, 'X-Robots-Tag'));
    }

    public function testAnUnchangedChunkIsAnswered304(): void
    {
        $byDate = $this->dispatch(['action' => 'items', 'chunk' => '1'], ['If-Modified-Since' => self::GENERATED_HTTP]);
        $byTag = $this->dispatch(['action' => 'items', 'chunk' => '1'], ['If-None-Match' => HttpCache::etag('<urlset/>')]);

        foreach ([$byDate, $byTag] as $response) {
            self::assertSame(304, $response->getStatusCode());
            self::assertSame('', $response->getContent());
            self::assertSame('max-age=86400, public', $this->header($response, 'Cache-Control'));
            self::assertSame(self::GENERATED_HTTP, $this->header($response, 'Last-Modified'));
        }
    }

    public function testARebuiltChunkIsSentWhole(): void
    {
        $response = $this->dispatch(
            ['action' => 'items', 'chunk' => '1'],
            ['If-Modified-Since' => 'Thu, 15 Jan 2026 11:59:59 GMT']
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('<urlset/>', $response->getContent());
    }

    public function testAZeroLifetimeSendsNoCacheControlButStillRevalidates(): void
    {
        $settings = ['iwac_seo_sitemap_ttl' => '0'];

        $fresh = $this->dispatch(['action' => 'items', 'chunk' => '1'], [], $settings);
        $revalidated = $this->dispatch(['action' => 'items', 'chunk' => '1'], ['If-Modified-Since' => self::GENERATED_HTTP], $settings);

        self::assertNull($this->header($fresh, 'Cache-Control'));
        self::assertSame(304, $revalidated->getStatusCode());
    }

    public function testTheIndexNowKeyFileIsShortLived(): void
    {
        $response = $this->dispatch(['action' => 'indexNowKey', 'key' => 'abc123'], [], ['iwac_seo_indexnow_key' => 'abc123']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame("abc123\n", $response->getContent());
        self::assertSame('max-age=' . HttpCache::MAX_AGE . ', public', $this->header($response, 'Cache-Control'));
    }

    public function testLlmsTxtIsServedOnThePublicHostAndDropsTheSitemapWhileItIsOff(): void
    {
        $llms = [
            'title' => 'IWAC',
            'sections' => ['Website' => [
                ['title' => 'Home', 'url' => '/s/afrique_ouest/'],
                ['title' => 'Sitemap', 'url' => '/sitemap.xml', 'requires' => 'sitemap'],
            ]],
        ];
        $on = $this->dispatch(['action' => 'llms'], [], [], $llms);
        $off = $this->dispatch(['action' => 'llms'], [], ['iwac_seo_sitemap_enabled' => '0'], $llms);

        self::assertSame(200, $on->getStatusCode());
        self::assertSame('text/plain; charset=utf-8', $this->header($on, 'Content-Type'));
        self::assertSame('noindex', $this->header($on, 'X-Robots-Tag'));
        self::assertStringContainsString("- [Home](https://islam.zmo.de/s/afrique_ouest/)\n", $on->getContent());
        self::assertStringContainsString('(https://islam.zmo.de/sitemap.xml)', $on->getContent());
        self::assertStringNotContainsString('sitemap.xml', $off->getContent());
    }

    public function testLlmsTxtIs404WithoutConfiguration(): void
    {
        self::assertSame(404, $this->dispatch(['action' => 'llms'])->getStatusCode());
    }

    private function header(Response $response, string $name): ?string
    {
        $header = $response->getHeaders()->get($name);
        return $header ? $header->getFieldValue() : null;
    }

    /**
     * @param array<string,string> $route
     * @param array<string,string> $headers request headers
     * @param array<string,string> $values module settings
     * @param array<mixed> $llms the `iwac_seo.llms` map
     */
    private function dispatch(array $route, array $headers = [], array $values = [], array $llms = []): Response
    {
        $generator = $this->createStub(SitemapGenerator::class);
        $generator->method('buildItems')->willReturn(new SitemapDocument('<urlset/>', self::GENERATED));

        $site = $this->createStub(SiteRepresentation::class);
        $site->method('id')->willReturn(1);
        $site->method('slug')->willReturn('afrique_ouest');
        $resolver = $this->createStub(SiteResolver::class);
        $resolver->method('defaultSite')->willReturn($site);

        $settings = $this->createStub(Settings::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $id, $default = null) => $values[$id] ?? $default
        );

        $controller = new SitemapController(
            $generator,
            $resolver,
            new SettingsGate($settings),
            new Hreflang(['enabled' => false]),
            new RobotsTxt(),
            new LlmsTxt($llms),
        );
        $url = $this->createStub(Url::class);
        $url->method('fromRoute')->willReturn('https://islam.zmo.de/s/afrique_ouest');
        $plugins = new PluginManager(new ServiceManager());
        $plugins->setService(Url::class, $url);
        $controller->setPluginManager($plugins);
        $event = new MvcEvent();
        $event->setRouteMatch(new RouteMatch($route));
        $controller->setEvent($event);

        $request = new Request();
        foreach ($headers as $name => $value) {
            $request->getHeaders()->addHeaderLine($name, $value);
        }
        $response = $controller->dispatch($request, new Response());

        self::assertInstanceOf(Response::class, $response);
        return $response;
    }
}
