<?php
declare(strict_types=1);

namespace IwacSeo\Test\Integration;

use IwacSeo\Controller\Admin\SeoController;
use IwacSeo\Controller\CitationController;
use IwacSeo\Controller\SitemapController;
use IwacSeo\Controller\UnapiController;
use IwacSeo\Module;
use Laminas\EventManager\SharedEventManager;
use Laminas\Mvc\Application;
use Laminas\Mvc\MvcEvent;
use Laminas\ServiceManager\ServiceManager;
use Omeka\Permissions\Acl;
use PHPUnit\Framework\TestCase;

/**
 * The module's ACL rules, applied by the real onBootstrap() to Omeka's own Acl
 * class, with the controllers registered as resources the way Omeka's
 * AclFactory registers them (every key under `controllers` in the config).
 *
 * A renamed controller key or a dropped allow() would otherwise show only in
 * production: anonymous 403s on /sitemap.xml, /unapi and /cite, or the admin
 * SEO screens opened to authors.
 */
final class AclIntegrationTest extends TestCase
{
    private Acl $acl;

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 2) . '/Module.php';
        $config = require dirname(__DIR__, 2) . '/config/module.config.php';

        $acl = new Acl();
        foreach (
            [Acl::ROLE_RESEARCHER, Acl::ROLE_AUTHOR, Acl::ROLE_REVIEWER,
            Acl::ROLE_EDITOR, Acl::ROLE_SITE_ADMIN, Acl::ROLE_GLOBAL_ADMIN] as $role
        ) {
            $acl->addRole($role);
        }
        $controllers = array_merge(
            array_keys($config['controllers']['invokables'] ?? []),
            array_keys($config['controllers']['factories'] ?? [])
        );
        foreach ($controllers as $controller) {
            $acl->addResource($controller);
        }

        $services = new ServiceManager();
        $services->setService('Omeka\Acl', $acl);
        $services->setService('SharedEventManager', new SharedEventManager());
        $application = $this->createStub(Application::class);
        $application->method('getServiceManager')->willReturn($services);
        // The canonical-URL redirect listener attaches here.
        $application->method('getEventManager')->willReturn(new \Laminas\EventManager\EventManager());
        $event = new MvcEvent();
        $event->setApplication($application);

        (new Module())->onBootstrap($event);
        $this->acl = $acl;
    }

    public function testThePublicEndpointsAreOpenToAnonymousVisitors(): void
    {
        foreach ([SitemapController::class, UnapiController::class, CitationController::class] as $controller) {
            self::assertTrue($this->acl->isAllowed(null, $controller), $controller);
        }
    }

    public function testTheAdminScreensAreForEditorsAndAbove(): void
    {
        self::assertFalse($this->acl->isAllowed(null, SeoController::class), 'anonymous');
        foreach ([Acl::ROLE_RESEARCHER, Acl::ROLE_AUTHOR, Acl::ROLE_REVIEWER] as $role) {
            self::assertFalse($this->acl->isAllowed($role, SeoController::class), $role);
        }
        foreach ([Acl::ROLE_EDITOR, Acl::ROLE_SITE_ADMIN, Acl::ROLE_GLOBAL_ADMIN] as $role) {
            self::assertTrue($this->acl->isAllowed($role, SeoController::class), $role);
        }
    }
}
