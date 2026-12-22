<?php
declare(strict_types=1);

namespace IwacSeo\Test\Integration;

use IwacSeo\Controller\Admin\SeoController;
use IwacSeo\Controller\CitationController;
use IwacSeo\Controller\SitemapController;
use IwacSeo\Controller\UnapiController;
use IwacSeo\Router\PublicUrls;
use Laminas\Http\Request;
use Laminas\Router\Http\RouteMatch;
use Laminas\Router\Http\Segment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every URL the module serves, through the real Laminas router: which action
 * answers it, and with which parameters.
 *
 * The controller tests set the route parameters themselves, so they cannot see
 * a route that matches but passes none. That is how `:chunk.xml` shipped: every
 * item sitemap was a copy of the first.
 */
final class ModuleRoutesTest extends TestCase
{
    private const KEY = '0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        PublicUrls::configure(['afrique_ouest', 'westafrica'], true, null);
    }

    protected function tearDown(): void
    {
        PublicUrls::reset();
    }

    /** @param array<string,string> $params */
    #[DataProvider('served')]
    public function testAUrlReachesItsActionWithItsParameters(string $path, string $controller, string $action, array $params = []): void
    {
        $match = $this->match($path);
        self::assertNotNull($match, $path);
        self::assertSame($controller, $match->getParam('controller'));
        self::assertSame($action, $match->getParam('action'));

        $own = array_diff_key($match->getParams(), ['controller' => 1, 'action' => 1, '__NAMESPACE__' => 1, '__ADMIN__' => 1]);
        self::assertSame($params, $own, 'exactly these parameters, under these names');
    }

    /** @return iterable<string,array{0:string,1:string,2:string,3?:array<string,string>}> */
    public static function served(): iterable
    {
        yield 'index' => ['/sitemap.xml', SitemapController::class, 'sitemapIndex'];
        yield 'default site pages' => ['/sitemap-pages.xml', SitemapController::class, 'pages'];
        yield 'one site pages' => ['/sitemap-pages-westafrica.xml', SitemapController::class, 'pages', ['site-slug' => 'westafrica']];
        yield 'one site pages, underscore' => ['/sitemap-pages-afrique_ouest.xml', SitemapController::class, 'pages', ['site-slug' => 'afrique_ouest']];
        yield 'item sets' => ['/sitemap-item-sets.xml', SitemapController::class, 'itemSets'];
        yield 'first items' => ['/sitemap-items-1.xml', SitemapController::class, 'items', ['chunk' => '1']];
        yield 'later items' => ['/sitemap-items-12.xml', SitemapController::class, 'items', ['chunk' => '12']];
        yield 'robots' => ['/robots.txt', SitemapController::class, 'robots'];
        yield 'llms' => ['/llms.txt', SitemapController::class, 'llms'];
        yield 'IndexNow key' => ['/' . self::KEY . '.txt', SitemapController::class, 'indexNowKey', ['key' => self::KEY]];
        yield 'unAPI' => ['/unapi', UnapiController::class, 'unapi'];
        yield 'item citation' => ['/cite/123/bibtex', CitationController::class, 'item', ['id' => '123', 'format' => 'bibtex']];
        yield 'page citation' => ['/cite/page/7/ris', CitationController::class, 'page', ['id' => '7', 'format' => 'ris']];
        yield 'dashboard' => ['/admin/iwac-seo', SeoController::class, 'dashboard'];
        yield 'static pages' => ['/admin/iwac-seo/pages', SeoController::class, 'pages'];
        yield 'regenerate' => ['/admin/iwac-seo/regenerate', SeoController::class, 'regenerate'];
    }

    #[DataProvider('refused')]
    public function testAConstraintIsApplied(string $path): void
    {
        $match = $this->match($path);
        self::assertNotContains(
            $match?->getParam('controller'),
            [SitemapController::class, CitationController::class],
            $path
        );
    }

    /** @return iterable<string,array{string}> */
    public static function refused(): iterable
    {
        yield 'chunk is a number' => ['/sitemap-items-abc.xml'];
        yield 'nothing after the chunk' => ['/sitemap-items-1.xml.xml'];
        yield 'a site slug has no dot' => ['/sitemap-pages-west.africa.xml'];
        yield 'a key is hexadecimal' => ['/humans.txt'];
        yield 'a key is long enough' => ['/abc.txt'];
        yield 'a citation id is a number' => ['/cite/abc/ris'];
    }

    /**
     * A constraint on a parameter the route does not have is silently ignored
     * by Laminas. Holds for routes added later too.
     */
    public function testEveryConstraintNamesAParameterOfItsRoute(): void
    {
        $routes = (require dirname(__DIR__, 2) . '/config/module.config.php')['router']['routes'];
        $checked = 0;
        foreach ($routes as $name => $route) {
            if (($route['type'] ?? null) !== Segment::class) {
                continue;
            }
            $segment = new Segment($route['options']['route'], $route['options']['constraints'] ?? [], $route['options']['defaults']);
            $constrained = array_keys($route['options']['constraints'] ?? []);
            $segment->assemble(array_fill_keys($constrained, '1'));
            self::assertSame($constrained, array_values($segment->getAssembledParams()), $name);
            ++$checked;
        }
        self::assertGreaterThanOrEqual(5, $checked);
    }

    private function match(string $path): ?RouteMatch
    {
        $request = new Request();
        $request->setUri('https://islam.zmo.de' . $path);
        $match = PublicUrlsRoutingTest::moduleRouter()->match($request);
        return $match instanceof RouteMatch ? $match : null;
    }
}
