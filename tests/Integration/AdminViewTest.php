<?php
declare(strict_types=1);

namespace IwacSeo\Test\Integration;

use IwacSeo\Form\ConfigForm;
use Laminas\Form\Form;
use Laminas\ServiceManager\ServiceManager;
use Laminas\View\Helper\AbstractHelper;
use Laminas\View\HelperPluginManager;
use Laminas\View\Renderer\PhpRenderer;
use Laminas\View\Resolver\TemplatePathStack;
use PHPUnit\Framework\TestCase;

/** The admin templates, rendered: what an editor is told, not how it looks. */
final class AdminViewTest extends TestCase
{
    use MetadataFixtures;

    public function testIndexNowIsNotShownAsOnWhileItCannotSend(): void
    {
        self::assertStringContainsString('no key is set', $this->dashboard(['pingEnabled' => true]));
        self::assertStringContainsString(
            'not 8–128 hexadecimal characters',
            $this->dashboard(['pingEnabled' => true, 'indexNowKey' => 'zz', 'indexNowKeyValid' => false])
        );
        $row = $this->dashboard(['pingEnabled' => true, 'indexNowKey' => 'a1b2c3d4']);
        self::assertStringNotContainsString('iwac-seo-warn', $row);
    }

    public function testTheRetryButtonAppearsOnlyWithFailedUrls(): void
    {
        self::assertStringNotContainsString('[retry]', $this->dashboard(['pingEnabled' => true]));
        self::assertStringContainsString('[retry]', $this->dashboard(['queueCounts' => ['pending' => 0, 'failed' => 3]]));
    }

    public function testFiguresFollowTheReadersLanguage(): void
    {
        $counts = ['items' => 14318, 'itemSets' => 136, 'pages' => 1];
        self::assertStringContainsString('<dd>14,318</dd>', $this->dashboard(['counts' => $counts]));
        self::assertStringContainsString("<dd>14\u{202F}318</dd>", $this->dashboard(['counts' => $counts], 'fr'));
    }

    public function testTheStaticPageFormShowsStoredValuesAndWhatABlankFieldUses(): void
    {
        $prose = 'La collection documente l’islam et les musulmans en Afrique de l’Ouest.';
        $html = $this->render('pages', [
            'site' => $this->site(),
            'sites' => [],
            'pages' => [$this->page([['html', ['html' => '<p>' . $prose . '</p>']]])],
            'overrides' => [12 => ['title' => 'Mine & "yours"', 'robots' => 'noindex, follow', 'citation_date' => '2026']],
            'defaultAuthors' => 'Madore, Frédérick',
            'defaultDescription' => 'The whole site.',
            'form' => $this->createStub(Form::class),
            'revision' => 'abc',
        ]);

        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html>' . $html);
        $field = static fn (string $name): \Dom\Element => $document->querySelector('[name="pages[12][' . $name . ']"]')
            ?? self::fail('No field ' . $name);
        self::assertSame('Mine & "yours"', $field('title')->getAttribute('value'));
        self::assertSame($prose, $field('description')->getAttribute('placeholder'));
        self::assertSame('noindex, follow', $field('robots')->querySelector('option[selected]')?->getAttribute('value'));
        self::assertTrue($field('citation_date')->closest('details')?->hasAttribute('open'));
        // Every field has a visible label.
        foreach (['title', 'description', 'robots', 'citation_authors', 'citation_title', 'citation_date'] as $name) {
            self::assertNotNull($document->querySelector('label[for="' . $field($name)->id . '"]'), $name);
        }
    }

    public function testEverySettingSitsUnderAHeading(): void
    {
        $form = new ConfigForm();
        $form->init();
        $groups = $form->getOption('element_groups');
        foreach ($form->getElements() as $element) {
            self::assertArrayHasKey((string) $element->getOption('element_group'), $groups, (string) $element->getName());
        }
    }

    /** @param array<string,mixed> $variables */
    private function dashboard(array $variables, string $lang = 'en_US'): string
    {
        $button = function (string $name): Form {
            $form = $this->createStub(Form::class);
            $form->method('getName')->willReturn($name);
            return $form;
        };
        return $this->render('dashboard', $variables + [
            'site' => $this->site(),
            'originError' => null,
            'noindexSite' => false,
            'gscConfigured' => true,
            'jsonLdEnabled' => true,
            'citationEnabled' => true,
            'unapiEnabled' => true,
            'noindexBrowse' => true,
            'sitemapEnabled' => true,
            'pingEnabled' => false,
            'indexNowKey' => '',
            'indexNowKeyValid' => true,
            'queueCounts' => ['pending' => 0, 'failed' => 0],
            'sitemapUrl' => 'https://islam.zmo.de/sitemap.xml',
            'robotsUrl' => 'https://islam.zmo.de/robots.txt',
            'counts' => ['items' => 0, 'itemSets' => 0, 'pages' => 0],
            'hreflangEnabled' => false,
            'hreflangCoverage' => ['unpaired' => [], 'broken' => []],
            'identifierUrls' => true,
            'identifierReport' => null,
            'clearForm' => $button('clear'),
            'retryForm' => $button('retry'),
            'previewId' => 0,
            'previewItem' => null,
            'citationPreview' => null,
        ], $lang);
    }

    /** @param array<string,mixed> $variables */
    private function render(string $template, array $variables, string $lang = 'en_US'): string
    {
        $view = new PhpRenderer();
        $view->setResolver(new TemplatePathStack(['script_paths' => [dirname(__DIR__, 2) . '/view']]));
        $helpers = new HelperPluginManager(new ServiceManager());
        $formHelper = new class extends AbstractHelper {
            public function __invoke(?object $form = null): self|string
            {
                return $form instanceof Form ? '[' . $form->getName() . ']' : $this;
            }

            public function openTag(object $form): string
            {
                return '<form>';
            }

            public function closeTag(): string
            {
                return '</form>';
            }
        };
        $formHelper->setView($view);
        foreach (
            [
                'translate' => static fn (string $text): string => $text,
                'assetUrl' => static fn (string $file): string => '/' . $file,
                'url' => static fn (): string => '/admin',
                'pageTitle' => static fn (string $title): string => '<h1>' . $title . '</h1>',
                'lang' => static fn (): string => $lang,
                'hyperlink' => static fn (string $text, string $url): string => '<a href="' . $url . '">' . $text . '</a>',
                'formElement' => static fn (): string => '',
                'formAsset' => static fn (): string => '',
                'form' => $formHelper,
            ] as $name => $helper
        ) {
            $helpers->setService($name, $helper);
        }
        $view->setHelperPluginManager($helpers);
        return $view->render('iwac-seo/admin/seo/' . $template, $variables);
    }
}
