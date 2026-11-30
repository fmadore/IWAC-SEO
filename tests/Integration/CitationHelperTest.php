<?php
declare(strict_types=1);

namespace IwacSeo\Test\Integration;

use IwacSeo\Service\CitationData;
use IwacSeo\Service\CitationFormatter;
use IwacSeo\Service\CitationKindMap;
use IwacSeo\Service\ZoteroRdf;
use IwacSeo\View\Helper\Citation as CitationHelper;
use Laminas\ServiceManager\ServiceManager;
use Laminas\View\Helper\AbstractHelper;
use Laminas\View\Helper\ServerUrl;
use Laminas\View\HelperPluginManager;
use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Representation\ResourceClassRepresentation;
use Omeka\Api\Representation\SiteRepresentation;
use Omeka\Api\Representation\ValueRepresentation;
use PHPUnit\Framework\TestCase;

/**
 * The item panel's links obey the rules the head's discovery links do: the
 * pinned public origin, whatever host the request reached, and the unAPI
 * switch — no Zotero RDF link to an endpoint that answers 404.
 */
final class CitationHelperTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('IWAC_SEO_PUBLIC_ORIGIN');
    }

    public function testBehindAProxyEveryLinkNamesThePublicOrigin(): void
    {
        putenv('IWAC_SEO_PUBLIC_ORIGIN=https://islam.zmo.de');
        $model = $this->panel(true);

        self::assertNotNull($model);
        self::assertSame('https://islam.zmo.de/cite/42/bibtex?site=westafrica', $model['downloads']['bibtex']['url']);
        self::assertSame('https://islam.zmo.de/cite/42/csljson?site=westafrica', $model['downloads']['csljson']['url']);
        self::assertSame(
            'https://islam.zmo.de/unapi?id=' . rawurlencode('https://islam.zmo.de/s/westafrica/item/42') . '&format=rdf_zotero',
            $model['zoteroRdf']
        );
        self::assertStringNotContainsString('omeka.internal', (string) json_encode($model));
    }

    public function testWithUnapiOffThePanelOffersNoRdfLink(): void
    {
        $model = $this->panel(false);

        self::assertNotNull($model);
        self::assertNull($model['zoteroRdf']);
        self::assertArrayHasKey('bibtex', $model['downloads'], 'the downloads do not depend on unAPI');
    }

    /** @return array<string,mixed>|null */
    private function panel(bool $unapi): ?array
    {
        $config = require dirname(__DIR__, 2) . '/config/module.config.php';
        $citation = $config['iwac_seo']['citation'];
        $kinds = new CitationKindMap($citation['class_kinds'], 'item');
        $citationData = new CitationData($kinds, $citation['archive_names']);
        $helper = new CitationHelper(
            $citationData,
            new CitationFormatter(),
            new ZoteroRdf($kinds, $citationData),
            $citation['default_style'],
            $citation['styles'],
            $citation['formats'],
            true,
            null,
            null,
            $unapi,
        );

        $site = $this->createStub(SiteRepresentation::class);
        $site->method('slug')->willReturn('westafrica');
        $helpers = new HelperPluginManager(new ServiceManager());
        $helpers->setService('lang', new class extends AbstractHelper {
            public function __invoke(): string
            {
                return 'en';
            }
        });
        $helpers->setService('currentSite', new class ($site) extends AbstractHelper {
            public function __construct(private readonly SiteRepresentation $site)
            {
            }

            public function __invoke(): SiteRepresentation
            {
                return $this->site;
            }
        });
        // The request reached the backend host, as it does behind a proxy.
        $helpers->setService('serverUrl', (new ServerUrl())->setScheme('http')->setHost('omeka.internal:8080'));
        $view = new PhpRenderer();
        $view->setHelperPluginManager($helpers);
        $helper->setView($view);

        return $helper($this->item());
    }

    private function item(): ItemRepresentation
    {
        $values = [
            'dcterms:title' => [$this->value('Le Hadj 2018')],
            'dcterms:identifier' => [$this->value('iwac-article-0000042')],
            'dcterms:date' => [$this->value('2018-08-21')],
        ];
        $class = $this->createStub(ResourceClassRepresentation::class);
        $class->method('id')->willReturn(36);
        $class->method('label')->willReturn('Article');

        $item = $this->createStub(ItemRepresentation::class);
        $item->method('id')->willReturn(42);
        $item->method('isPublic')->willReturn(true);
        $item->method('value')->willReturnCallback(
            static fn (string $term, array $options = []) => !empty($options['all']) ? ($values[$term] ?? []) : ($values[$term][0] ?? null)
        );
        $item->method('media')->willReturn([]);
        $item->method('resourceClass')->willReturn($class);
        $item->method('displayTitle')->willReturn('Le Hadj 2018');
        $item->method('siteUrl')->willReturnCallback(
            static fn (?string $slug = null, bool $canonical = false): string => 'http://omeka.internal:8080/s/' . $slug . '/item/42'
        );
        return $item;
    }

    private function value(string $text): ValueRepresentation
    {
        $value = $this->createStub(ValueRepresentation::class);
        $value->method('isPublic')->willReturn(true);
        $value->method('valueResource')->willReturn(null);
        $value->method('value')->willReturn($text);
        $value->method('uri')->willReturn(null);
        $value->method('lang')->willReturn(null);
        $value->method('__toString')->willReturn($text);
        return $value;
    }
}
