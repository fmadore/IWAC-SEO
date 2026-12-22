<?php
declare(strict_types=1);

namespace IwacSeo\Test\Integration;

use Doctrine\DBAL\DriverManager;
use IwacSeo\Controller\Admin\SeoController;
use IwacSeo\Form\PageSeoForm;
use IwacSeo\Service\CitationData;
use IwacSeo\Service\CitationFormatter;
use IwacSeo\Service\CitationKindMap;
use IwacSeo\Service\Hreflang;
use IwacSeo\Service\PageSeoStore;
use IwacSeo\Service\PingOutcome;
use IwacSeo\Service\PingRepository;
use IwacSeo\Service\SettingsGate;
use IwacSeo\Service\SitemapGenerator;
use IwacSeo\Service\SiteResolver;
use Laminas\Form\Element\Submit;
use Laminas\Form\Form;
use Laminas\Http\PhpEnvironment\Request;
use Laminas\Http\Response;
use Laminas\Mvc\Controller\Plugin\Redirect;
use Laminas\Mvc\Controller\Plugin\Url;
use Laminas\Mvc\Controller\PluginManager;
use Laminas\Mvc\MvcEvent;
use Laminas\Router\RouteMatch;
use Laminas\ServiceManager\ServiceManager;
use Laminas\Stdlib\Parameters;
use Laminas\View\Model\ViewModel;
use Omeka\Api\Exception\NotFoundException;
use Omeka\Api\Exception\PermissionDeniedException;
use Omeka\Api\Manager as ApiManager;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Representation\SitePageRepresentation;
use Omeka\Api\Representation\SiteRepresentation;
use Omeka\Api\Response as ApiResponse;
use Omeka\Form\ConfirmForm;
use Omeka\Mvc\Controller\Plugin\GetForm;
use Omeka\Mvc\Controller\Plugin\Messenger;
use Omeka\Mvc\Controller\Plugin\Translate;
use Omeka\Settings\SiteSettings;
use PHPUnit\Framework\TestCase;

/** Admin → SEO: what a save stores, and what becomes of one that fails. */
final class SeoControllerTest extends TestCase
{
    use MetadataFixtures {
        page as private aboutPage;
    }

    /** @var array<int,array<string,mixed>> the stored iwac_seo_pages map */
    private array $stored = [];

    private bool $formValid = true;

    /** @var array<string,list<string>> */
    private array $messages = [];

    private int $cacheClears = 0;

    private PingRepository $pings;

    protected function setUp(): void
    {
        $config = require dirname(__DIR__, 2) . '/config/instance.config.php';
        $this->kinds = new CitationKindMap($config['iwac_seo']['citation']['class_kinds'], 'item');
        $this->pings = new PingRepository(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
        $this->pings->install();
    }

    public function testASaveStoresTheOverridesAndClearsTheSitemap(): void
    {
        $this->stored = [1 => ['title' => 'Old'], 2 => ['title' => 'Kept']];

        $response = $this->post('pages', [1 => ['title' => 'New', 'citation_date' => '2026-05-01']]);

        self::assertInstanceOf(Response::class, $response);
        self::assertSame([1 => ['title' => 'New', 'citation_date' => '2026-05-01'], 2 => ['title' => 'Kept']], $this->stored);
        self::assertSame(1, $this->cacheClears);
        self::assertSame(['success'], array_keys($this->messages));
    }

    public function testAnExpiredTokenSavesNothingAndKeepsWhatWasTyped(): void
    {
        $this->formValid = false;

        $view = $this->post('pages', [1 => ['title' => 'Typed for an hour']]);

        self::assertInstanceOf(ViewModel::class, $view);
        self::assertSame('Typed for an hour', $view->getVariable('overrides')[1]['title']);
        self::assertSame([], $this->stored);
        self::assertSame(0, $this->cacheClears);
        self::assertStringContainsString('open for too long', $this->error());
    }

    public function testAConflictKeepsWhatWasTypedAndLetsTheEditorSaveAgain(): void
    {
        $stale = $this->revision();
        $this->stored = [1 => ['title' => 'Another editor']];

        $view = $this->post('pages', [1 => ['title' => 'Mine'], 2 => ['title' => 'Also mine']], $stale);

        self::assertInstanceOf(ViewModel::class, $view);
        self::assertSame([1 => ['title' => 'Another editor']], $this->stored);
        self::assertSame('Mine', $view->getVariable('overrides')[1]['title']);
        self::assertStringContainsString('Page 1, Page 2.', $this->error());

        // The form now carries the current revision: a second save is deliberate.
        $response = $this->post('pages', [1 => ['title' => 'Mine']], $view->getVariable('revision'));
        self::assertInstanceOf(Response::class, $response);
        self::assertSame('Mine', $this->stored[1]['title']);
    }

    public function testAnUnreadableDateSavesNothingAndNamesThePage(): void
    {
        $view = $this->post('pages', [1 => ['title' => 'Fine'], 2 => ['citation_date' => 'mai 2026']]);

        self::assertInstanceOf(ViewModel::class, $view);
        self::assertSame([], $this->stored);
        self::assertSame('mai 2026', $view->getVariable('overrides')[2]['citation_date']);
        self::assertSame('Fine', $view->getVariable('overrides')[1]['title']);
        self::assertStringContainsString('correct it on Page 2.', $this->error());
    }

    public function testClearingTheSitemapNeedsAValidPost(): void
    {
        $this->dispatch('regenerate', new Request());
        $this->formValid = false;
        $this->post('regenerate');
        self::assertSame(0, $this->cacheClears);

        $this->formValid = true;
        $this->post('regenerate');
        self::assertSame(1, $this->cacheClears);
    }

    public function testRetryQueuesTheFailedUrlsAgain(): void
    {
        $this->pings->push('https://islam.zmo.de/afrique_ouest/item/iwac-article-0000001');
        $this->pings->finish($this->pings->claim(), PingOutcome::Refused);
        self::assertSame(['pending' => 0, 'failed' => 1], $this->pings->counts());

        $this->dispatch('retry', new Request());
        self::assertSame(1, $this->pings->counts()['failed'], 'a GET changes nothing');

        $this->post('retry');
        self::assertSame(['pending' => 1, 'failed' => 0], $this->pings->counts());
    }

    public function testTheCitationPreviewSaysWhatItFound(): void
    {
        $view = $this->preview(42);
        self::assertSame('Newspaper article', $view->getVariable('citationPreview')['kind']);
        self::assertSame(['en', 'fr'], array_keys($view->getVariable('citationPreview')['styles']));
        self::assertSame(42, $view->getVariable('previewId'));

        // A person is found, but is not a work to cite.
        $view = $this->preview(8);
        self::assertNull($view->getVariable('citationPreview'));
        self::assertNotNull($view->getVariable('previewItem'));
        self::assertSame([], $this->messages);

        foreach ([404, 403] as $id) {
            $this->messages = [];
            $view = $this->preview($id);
            self::assertNull($view->getVariable('previewItem'));
            self::assertStringContainsString('No item has the ID ' . $id, $this->error());
        }
    }

    // ─── Fixtures ───────────────────────────────────────────────────────────

    private function error(): string
    {
        return $this->messages['error'][0] ?? '';
    }

    private function preview(int $id): ViewModel
    {
        $request = new Request();
        $request->setQuery(new Parameters(['item_id' => (string) $id]));
        $view = $this->dispatch('dashboard', $request);
        self::assertInstanceOf(ViewModel::class, $view);
        return $view;
    }

    /** @param array<int,array<string,string>> $pages */
    private function post(string $action, array $pages = [], ?string $revision = null): mixed
    {
        $request = new Request();
        $request->setMethod('POST');
        $request->setPost(new Parameters(['site_id' => '1', 'pages' => $pages, 'revision' => $revision ?? $this->revision()]));
        return $this->dispatch($action, $request);
    }

    private function revision(): string
    {
        return $this->store()->revision();
    }

    private function store(): PageSeoStore
    {
        $settings = $this->createStub(SiteSettings::class);
        $settings->method('get')->willReturnCallback(fn (): array => $this->stored);
        $settings->method('set')->willReturnCallback(function (string $key, array $map): void {
            $this->stored = $map;
        });
        return new PageSeoStore($settings);
    }

    private function dispatch(string $action, Request $request): mixed
    {
        $generator = $this->createStub(SitemapGenerator::class);
        $generator->method('clearCache')->willReturnCallback(function (): void {
            $this->cacheClears++;
        });
        $generator->method('counts')->willReturn(['items' => 0, 'itemSets' => 0, 'pages' => 0]);
        $site = $this->createStub(SiteRepresentation::class);
        $site->method('id')->willReturn(1);
        $site->method('slug')->willReturn('afrique_ouest');
        $resolver = $this->createStub(SiteResolver::class);
        $resolver->method('defaultSite')->willReturn($site);

        $controller = new SeoController(
            $generator,
            $this->store(),
            $this->api($site),
            new SettingsGate($this->settings([])),
            $resolver,
            new Hreflang(['enabled' => false]),
            new CitationData($this->kinds),
            new CitationFormatter(),
            $this->pings,
        );
        $controller->setPluginManager($this->plugins());
        $event = new MvcEvent();
        $event->setRouteMatch(new RouteMatch(['action' => $action]));
        $controller->setEvent($event);
        return $controller->dispatch($request, new Response());
    }

    private function api(SiteRepresentation $site): ApiManager
    {
        $pages = array_map(function (int $id): SitePageRepresentation {
            $page = $this->createStub(SitePageRepresentation::class);
            $page->method('id')->willReturn($id);
            $page->method('title')->willReturn('Page ' . $id);
            return $page;
        }, [1, 2]);
        $api = $this->createStub(ApiManager::class);
        $api->method('search')->willReturnCallback(
            static fn (string $resource): ApiResponse => new ApiResponse($resource === 'sites' ? [$site] : $pages)
        );
        $api->method('read')->willReturnCallback(fn (string $resource, int $id): ApiResponse => match ($id) {
            42 => new ApiResponse($this->item()),
            8 => new ApiResponse($this->resource(94, ['dcterms:title' => 'Ouattara, Mamadou'])),
            403 => throw new PermissionDeniedException(),
            default => throw new NotFoundException(),
        });
        return $api;
    }

    private function plugins(): PluginManager
    {
        $messenger = $this->createStub(Messenger::class);
        foreach (['addSuccess' => 'success', 'addError' => 'error', 'addWarning' => 'warning'] as $method => $type) {
            $messenger->method($method)->willReturnCallback(function (string $message) use ($type): void {
                $this->messages[$type][] = $message;
            });
        }
        $url = $this->createStub(Url::class);
        $url->method('fromRoute')->willReturn('https://islam.zmo.de/afrique_ouest');
        $redirect = $this->createStub(Redirect::class);
        $redirect->method('toRoute')->willReturn((new Response())->setStatusCode(302));
        $getForm = $this->createStub(GetForm::class);
        $getForm->method('__invoke')->willReturnCallback(function (string $class): Form {
            $form = $this->createStub($class === PageSeoForm::class ? PageSeoForm::class : ConfirmForm::class);
            $form->method('setData')->willReturnSelf();
            $form->method('get')->willReturn(new Submit('submit'));
            $form->method('isValid')->willReturnCallback(fn (): bool => $this->formValid);
            return $form;
        });
        $translate = $this->createStub(Translate::class);
        $translate->method('__invoke')->willReturnArgument(0);

        $plugins = new PluginManager(new ServiceManager());
        $plugins->setAllowOverride(true);
        foreach (['messenger' => $messenger, 'getForm' => $getForm, 'translate' => $translate] as $name => $plugin) {
            $plugins->setService($name, $plugin);
        }
        $plugins->setService(Url::class, $url);
        $plugins->setService(Redirect::class, $redirect);
        return $plugins;
    }
}
