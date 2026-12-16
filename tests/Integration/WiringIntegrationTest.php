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

    public function testEveryContentTypeWithASitemapInvalidatesIt(): void
    {
        require_once dirname(__DIR__, 2) . '/Module.php';
        $events = new SharedEventManager();
        (new \IwacSeo\Module())->attachListeners($events);

        $handlers = static function (string $adapter, string $event) use ($events): array {
            $out = [];
            foreach ($events->getListeners(['Omeka\\Api\\Adapter\\' . $adapter], $event) as $byPriority) {
                foreach ($byPriority as $listener) {
                    $out[] = is_array($listener) ? $listener[1] : null;
                }
            }
            return $out;
        };
        foreach (['api.create.post', 'api.update.post', 'api.delete.post'] as $event) {
            // Sitemap URLs of their own: invalidate and ping.
            foreach (['ItemAdapter', 'ItemSetAdapter', 'SitePageAdapter'] as $adapter) {
                self::assertSame(['handleContentChange'], $handlers($adapter, $event), $adapter . ' ' . $event);
            }
            // Media visibility and site navigation reshape a sitemap: invalidate only.
            foreach (['MediaAdapter', 'SiteAdapter'] as $adapter) {
                self::assertSame(['handleSitemapChange'], $handlers($adapter, $event), $adapter . ' ' . $event);
            }
        }
        // The pinged types note, before the change, what the post-event cannot read.
        foreach (['api.hydrate.pre' => 'noteVisibility', 'api.delete.pre' => 'noteDeletion'] as $event => $handler) {
            foreach (['ItemAdapter', 'ItemSetAdapter', 'SitePageAdapter'] as $adapter) {
                self::assertSame([$handler], $handlers($adapter, $event), $adapter . ' ' . $event);
            }
            foreach (['MediaAdapter', 'SiteAdapter'] as $adapter) {
                self::assertSame([], $handlers($adapter, $event), $adapter . ' ' . $event);
            }
        }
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
