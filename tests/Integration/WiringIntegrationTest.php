<?php
declare(strict_types=1);

namespace IwacSeo\Test\Integration;

use IwacSeo\Controller\Admin\SeoController;
use IwacSeo\Controller\CitationController;
use IwacSeo\Controller\SitemapController;
use IwacSeo\Controller\UnapiController;
use IwacSeo\Service\CitationData;
use IwacSeo\Service\CitationExport;
use IwacSeo\Service\CitationMeta;
use IwacSeo\Service\HeadMetadata;
use IwacSeo\Service\PageCitationData;
use IwacSeo\Service\Hreflang;
use IwacSeo\Service\IndexNowKey;
use IwacSeo\Service\OmekaJsonLdEmbed;
use IwacSeo\Service\PageSeoStore;
use IwacSeo\Service\RobotsTxt;
use IwacSeo\Service\SettingsGate;
use IwacSeo\Service\Signposting;
use IwacSeo\Service\SitemapGenerator;
use IwacSeo\Service\SiteResolver;
use IwacSeo\Service\ZoteroRdf;
use Laminas\EventManager\EventManager;
use Laminas\EventManager\SharedEventManager;
use Laminas\Http\PhpEnvironment\Request;
use Laminas\Mvc\Controller\ControllerManager;
use Laminas\Mvc\Controller\PluginManager as ControllerPluginManager;
use Laminas\Router\Http\TreeRouteStack;
use Laminas\ServiceManager\ServiceManager;
use Omeka\Api\Manager as ApiManager;
use Omeka\Settings\Settings;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class WiringIntegrationTest extends TestCase
{
    /** @var array<string,mixed> */
    private array $config;

    protected function setUp(): void
    {
        $this->config = require dirname(__DIR__, 2) . '/config/module.config.php';
    }

    public function testMetadataServicesResolveThroughRealServiceManager(): void
    {
        $settings = $this->getMockBuilder(Settings::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get'])
            ->getMock();
        $settings->method('get')->willReturnArgument(1);

        $services = new ServiceManager($this->config['service_manager']);
        $services->setService('Config', $this->config);
        $services->setService('Omeka\Settings', $settings);

        self::assertInstanceOf(CitationMeta::class, $services->get(CitationMeta::class));
        self::assertInstanceOf(ZoteroRdf::class, $services->get(ZoteroRdf::class));
        self::assertInstanceOf(HeadMetadata::class, $services->get(HeadMetadata::class));
        self::assertSame($services->get(HeadMetadata::class), $services->get(HeadMetadata::class));
        self::assertInstanceOf(PageCitationData::class, $services->get(PageCitationData::class));
        self::assertInstanceOf(Signposting::class, $services->get(Signposting::class));

        $services->setService('Omeka\ApiManager', $this->withoutConstructor(ApiManager::class));
        $services->setService('Omeka\Settings\Site', $this->withoutConstructor(\Omeka\Settings\SiteSettings::class));
        self::assertInstanceOf(OmekaJsonLdEmbed::class, $services->get(OmekaJsonLdEmbed::class));
    }

    /**
     * Omeka reads no module's .mo by itself: only core's and the active
     * theme's. The module's catalogue must reach MvcTranslator through the
     * merged translator config, as Laminas's ConfigListener merges it.
     */
    public function testTheFrenchCatalogueReachesOmekasTranslator(): void
    {
        if (!defined('OMEKA_PATH')) {
            define('OMEKA_PATH', rtrim((string) getenv('OMEKA_PATH'), "\/"));
        }
        $core = require OMEKA_PATH . '/application/config/module.config.php';
        $string = 'Bilingual (hreflang) coverage';

        $translate = static function (array $config) use ($string): string {
            $services = new ServiceManager();
            $services->setService('config', $config);
            $translator = (new \Laminas\Mvc\I18n\TranslatorFactory())($services, 'MvcTranslator');
            $inner = $translator->getTranslator();
            self::assertInstanceOf(\Laminas\I18n\Translator\Translator::class, $inner);
            $inner->setLocale('fr');
            return $translator->translate($string);
        };

        // Core's catalogue alone does not know the module's strings.
        self::assertSame($string, $translate(['translator' => $core['translator']]));

        $merged = \Laminas\Stdlib\ArrayUtils::merge(['translator' => $core['translator']], $this->config);
        self::assertSame('Couverture bilingue (hreflang)', $translate($merged));
    }

    /**
     * The page block is registered under the name PageCitationData looks
     * for — the config spells it out, so the two are held equal here — and
     * is a real Omeka block layout.
     */
    public function testThePageCitationBlockIsRegisteredUnderTheNameThatMarksAPageCitable(): void
    {
        $layouts = $this->config['block_layouts']['invokables'];
        self::assertArrayHasKey(PageCitationData::BLOCK_LAYOUT, $layouts);
        self::assertTrue(is_subclass_of($layouts[PageCitationData::BLOCK_LAYOUT], \Omeka\Site\BlockLayout\BlockLayoutInterface::class));
    }

    /**
     * The /{key}.txt route serves exactly the keys the form accepts and the
     * drain job sends with — the config spells the pattern out, so the two
     * are held equal here.
     */
    public function testTheIndexNowKeyRouteMatchesTheKeyDefinition(): void
    {
        $route = $this->config['router']['routes']['iwac-seo-indexnow'];
        self::assertSame(IndexNowKey::PATTERN, $route['options']['constraints']['key']);
    }

    public function testControllersResolveThroughRealControllerManager(): void
    {
        $services = new ServiceManager();
        $dependencies = [
            CitationData::class,
            CitationExport::class,
            \IwacSeo\Service\CitationFormatter::class,
            PageCitationData::class,
            SitemapGenerator::class,
            PageSeoStore::class,
            SettingsGate::class,
            SiteResolver::class,
            Hreflang::class,
            RobotsTxt::class,
            \IwacSeo\Service\LlmsTxt::class,
            ZoteroRdf::class,
            \IwacSeo\Service\IdentifierLookup::class,
            \IwacSeo\Service\PingRepository::class,
        ];
        foreach ($dependencies as $class) {
            $services->setService($class, $this->withoutConstructor($class));
        }
        $services->setService('Config', $this->config);
        $services->setService('EventManager', new EventManager());
        $services->setService('ControllerPluginManager', new ControllerPluginManager($services));
        $services->setService('Omeka\ApiManager', $this->withoutConstructor(ApiManager::class));
        $services->setService('Omeka\Settings\Site', $this->withoutConstructor(\Omeka\Settings\SiteSettings::class));
        $services->setService('Omeka\Connection', \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));

        $controllers = new ControllerManager($services, $this->config['controllers']);
        $controllerClasses = [
            SitemapController::class,
            UnapiController::class,
            CitationController::class,
            SeoController::class,
        ];
        foreach ($controllerClasses as $controller) {
            self::assertInstanceOf($controller, $controllers->get($controller));
        }
    }

    /** @return array<string,array{string,int}> adapter, URLs queued by an update */
    public static function sitemapContent(): array
    {
        return [
            // Sitemap URLs of their own: invalidate and ping.
            'items' => ['ItemAdapter', 1],
            'item sets' => ['ItemSetAdapter', 1],
            'pages' => ['SitePageAdapter', 1],
            // Media visibility and site navigation reshape a sitemap: invalidate only.
            'media' => ['MediaAdapter', 0],
            'sites' => ['SiteAdapter', 0],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('sitemapContent')]
    public function testEveryContentTypeWithASitemapInvalidatesIt(string $type, int $queued): void
    {
        require_once dirname(__DIR__, 2) . '/Module.php';
        $settings = $this->createStub(Settings::class);
        $settings->method('get')->willReturnCallback(static fn (string $key, mixed $default = null): mixed => [
            'iwac_seo_sitemap_enabled' => '1',
            'iwac_seo_ping_enabled' => '1',
            'iwac_seo_indexnow_key' => 'a1b2c3d4e5f60718',
        ][$key] ?? $default);
        $generator = $this->createMock(SitemapGenerator::class);
        $generator->expects(self::exactly(3))->method('clearCache');
        $sites = $this->createStub(SiteResolver::class);
        $sites->method('defaultSlug')->willReturn('afrique_ouest');
        $outbox = new \IwacSeo\Test\Double\InMemoryPingOutbox();

        $services = new ServiceManager($this->config['service_manager']);
        $services->setService('Config', $this->config);
        $services->setService('Omeka\Settings', $settings);
        $services->setService('Omeka\Logger', new \Laminas\Log\Logger(['writers' => [['name' => 'noop']]]));
        $services->setService(SitemapGenerator::class, $generator);
        $services->setService(SiteResolver::class, $sites);
        $services->setService(\IwacSeo\Service\IdentifierLookup::class, $this->createStub(\IwacSeo\Service\IdentifierLookup::class));
        $services->setService(\IwacSeo\Service\PingQueue::class, new \IwacSeo\Service\PingQueue(
            $services->get(SettingsGate::class),
            $this->createStub(\Omeka\Job\Dispatcher::class),
            $outbox
        ));
        $module = new \IwacSeo\Module();
        $module->setServiceLocator($services);
        $events = new SharedEventManager();
        $module->attachListeners($events);

        $record = $this->createStub(\Omeka\Api\Representation\ItemRepresentation::class);
        $record->method('isPublic')->willReturn(true);
        $record->method('siteUrl')->willReturn('https://islam.zmo.de/afrique_ouest/item/42');
        foreach (['api.create.post', 'api.update.post', 'api.delete.post'] as $event) {
            (new EventManager($events, ['Omeka\\Api\\Adapter\\' . $type]))->trigger($event, null, [
                'request' => new \Omeka\Api\Request(\Omeka\Api\Request::UPDATE, 'items'),
                'response' => new \Omeka\Api\Response($record),
            ]);
        }

        // A delete pings the URL noted before it: none here.
        self::assertCount(2 * $queued, $outbox->pushed);
    }

    public function testPublicRoutesMatchTheirConfiguredControllers(): void
    {
        $routes = $this->config['router']['routes'];
        // Omeka core owns the parent admin route, and the site route the module
        // only retypes (PublicUrlsRoutingTest covers it merged over core's).
        unset($routes['admin'], $routes['site']);
        $router = TreeRouteStack::factory(['routes' => $routes]);

        $cases = [
            '/sitemap.xml' => [SitemapController::class, 'sitemapIndex'],
            '/sitemap-items-3.xml' => [SitemapController::class, 'items'],
            '/robots.txt' => [SitemapController::class, 'robots'],
            '/llms.txt' => [SitemapController::class, 'llms'],
            '/unapi' => [UnapiController::class, 'unapi'],
            '/cite/42/ris' => [CitationController::class, 'item'],
            '/cite/page/7/bibtex' => [CitationController::class, 'page'],
        ];
        foreach ($cases as $path => [$controller, $action]) {
            $request = new Request();
            $request->setUri('https://example.test' . $path);
            $match = $router->match($request);

            self::assertNotNull($match, $path);
            self::assertSame($controller, $match->getParam('controller'), $path);
            self::assertSame($action, $match->getParam('action'), $path);
        }
    }

    /** @param class-string $class */
    private function withoutConstructor(string $class): object
    {
        return (new ReflectionClass($class))->newInstanceWithoutConstructor();
    }
}
