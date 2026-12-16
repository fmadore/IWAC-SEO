<?php
declare(strict_types=1);

namespace IwacSeo\Test\Integration;

use IwacSeo\Router\PublicUrls;
use Laminas\EventManager\EventManager;
use Laminas\EventManager\SharedEventManager;
use Laminas\Http\PhpEnvironment\Request;
use Laminas\Http\PhpEnvironment\Response;
use Laminas\ModuleManager\ModuleManager;
use Laminas\Mvc\Application;
use Laminas\Mvc\MvcEvent;
use Laminas\ServiceManager\ServiceManager;
use PHPUnit\Framework\TestCase;

/**
 * The public URL policy must be in place before any module's onBootstrap
 * runs. Internationalisation bootstraps before IWAC SEO and asks
 * Omeka\Status whether the request is a site request; Status routes the
 * request to answer and memoizes the answer. With the bare slugs not yet
 * configured, `/<slug>/…` matched no site route, and every url() on the page
 * came back null (production, 1.9.0).
 */
final class BootstrapOrderTest extends TestCase
{
    protected function tearDown(): void
    {
        PublicUrls::reset();
    }

    public function testAModuleBootstrappingFirstAlreadySeesTheBareSlugs(): void
    {
        require_once dirname(__DIR__, 2) . '/Module.php';
        PublicUrls::reset();
        $shared = new SharedEventManager();
        (new \IwacSeo\Module())->init(new ModuleManager([], new EventManager($shared)));

        // As Laminas's OnBootstrapListener attaches an earlier module's
        // onBootstrap: on the shared manager, default priority.
        $seen = null;
        $shared->attach(Application::class, MvcEvent::EVENT_BOOTSTRAP, static function () use (&$seen): void {
            $seen = PublicUrls::bareSlugs();
        });

        $services = new ServiceManager(['services' => ['Config' => [
            'iwac_seo' => ['urls' => ['bare_slugs' => ['afrique_ouest', 'westafrica'], 'identifier_urls' => true]],
        ]]]);
        $application = new Application($services, new EventManager($shared), new Request(), new Response());
        $event = new MvcEvent(MvcEvent::EVENT_BOOTSTRAP, $application);
        $event->setApplication($application);
        $application->getEventManager()->triggerEvent($event);

        self::assertSame(['afrique_ouest', 'westafrica'], $seen);
    }
}
