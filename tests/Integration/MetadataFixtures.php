<?php
declare(strict_types=1);

namespace IwacSeo\Test\Integration;

use IwacSeo\Service\CitationKindMap;
use IwacSeo\Service\StructuredData;
use Laminas\ServiceManager\ServiceManager;
use Laminas\View\Helper\Doctype;
use Laminas\View\Helper\HeadLink;
use Laminas\View\Helper\HeadMeta;
use Laminas\View\Helper\HeadScript;
use Laminas\View\Helper\HeadTitle;
use Laminas\View\HelperPluginManager;
use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Representation\AssetRepresentation;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Representation\ItemSetRepresentation;
use Omeka\Api\Representation\MediaRepresentation;
use Omeka\Api\Representation\ResourceClassRepresentation;
use Omeka\Api\Representation\SitePageBlockRepresentation;
use Omeka\Api\Representation\SitePageRepresentation;
use Omeka\Api\Representation\SiteRepresentation;
use Omeka\Api\Representation\ValueRepresentation;
use Omeka\Settings\Settings;

/**
 * Omeka representations and a Laminas view for the metadata tests: PHPUnit
 * stubs of the real classes, never local reimplementations of them.
 */
trait MetadataFixtures
{
    private const CANONICAL = 'https://example.test/s/afrique_ouest/item/42';

    private CitationKindMap $kinds;

    protected function setUp(): void
    {
        $config = require dirname(__DIR__, 2) . '/config/instance.config.php';
        $this->kinds = new CitationKindMap($config['iwac_seo']['citation']['class_kinds'], 'item');
    }

    private function structuredData(): StructuredData
    {
        return new StructuredData(
            [54 => 'DefinedTerm', 244 => 'DefinedTerm', 94 => 'Person', 96 => 'Organization', 9 => 'Place',
                77 => 'CreativeWork', 38 => 'VideoObject',
                178 => 'ScholarlyArticle', 35 => 'ScholarlyArticle', 99 => 'Event',
                36 => 'NewsArticle', 40 => 'Book', 58 => 'ImageObject'],
            'CreativeWork'
        );
    }

    /**
     * A resource mock carrying exactly $values, for the JSON-LD shape tests.
     *
     * @param array<string,string|array<int,ValueRepresentation>> $values term =>
     *   a single literal, or the term's values when a test needs several
     *   (languages, visibility)
     * @param array<string,array{0:string,1:int}> $links term => [title, item id]
     *   for values that point at another record rather than holding a literal
     * @param array<MediaRepresentation> $media the item's media, in order
     * @param array<string,string> $uris term => URI, for the uri-typed values
     *   (fabio:hasURL, the Wikidata dcterms:identifier) whose payload is the
     *   link rather than the text
     * @return ItemRepresentation
     */
    private function resource(
        int $classId,
        array $values,
        array $links = [],
        array $media = [],
        array $uris = []
    ): ItemRepresentation {
        $class = $this->createStub(ResourceClassRepresentation::class);
        $class->method('id')->willReturn($classId);
        $class->method('label')->willReturn('Test class');

        $wrapped = [];
        foreach ($values as $term => $text) {
            $wrapped[$term] = is_array($text) ? $text : [$this->value($text)];
        }
        foreach ($links as $term => [$title, $linkedId]) {
            $wrapped[$term] = [$this->linkedValue($title, $linkedId)];
        }
        foreach ($uris as $term => $uri) {
            $wrapped[$term] = [$this->value($uri, $uri)];
        }

        $item = $this->createStub(ItemRepresentation::class);
        $item->method('id')->willReturn(42);
        $item->method('value')->willReturnCallback(
            static function (string $term, array $options = []) use ($wrapped) {
                $matches = $wrapped[$term] ?? [];
                return !empty($options['all']) ? $matches : ($matches[0] ?? null);
            }
        );
        $item->method('media')->willReturn($media);
        $item->method('resourceClass')->willReturn($class);
        $item->method('displayTitle')->willReturn(is_string($values['dcterms:title'] ?? null) ? $values['dcterms:title'] : 'Untitled');
        $item->method('siteUrl')->willReturn(self::CANONICAL);
        $item->method('primaryMedia')->willReturn(null);
        $item->method('thumbnail')->willReturn(null);
        $item->method('itemSets')->willReturn([]);
        return $item;
    }

    private function renderer(string $currentUrl = self::CANONICAL): PhpRenderer
    {
        $view = new PhpRenderer();
        $helpers = new HelperPluginManager(new ServiceManager());
        $instances = [
            'doctype' => new Doctype(),
            'headMeta' => new HeadMeta(),
            'headLink' => new HeadLink(),
            'headScript' => new HeadScript(),
            'headTitle' => new HeadTitle(),
        ];
        foreach ($instances as $name => $helper) {
            $helper->setView($view);
            $helpers->setService($name, $helper);
        }
        // Laminas's real ServerUrl helper reads $_SERVER; the contract the
        // module depends on is just serverUrl(true) === "the URL being served",
        // and serverUrl('/path') === that path made absolute.
        $origin = (string) preg_replace('#^(https?://[^/]+).*$#', '$1', $currentUrl);
        $helpers->setService(
            'serverUrl',
            static fn (bool|string|null $arg = null): string => is_string($arg) ? $origin . $arg : $currentUrl
        );
        // Laminas's real Url helper needs a router; the one route the JSON-LD
        // breadcrumb asks for is the site home.
        $helpers->setService(
            'url',
            static fn (string $route, array $params = [], array $options = []): string
                => $origin . '/s/' . ($params['site-slug'] ?? 'afrique_ouest') . '/'
        );
        $view->setHelperPluginManager($helpers);
        return $view;
    }

    private function decoded(string $html): string
    {
        return html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** @return ItemRepresentation */
    private function item(): ItemRepresentation
    {
        $values = [
            'dcterms:title' => [$this->value('A & B in West Africa')],
            'dcterms:creator' => [$this->value('Frédérick Madore')],
            'dcterms:date' => [$this->value('2025-05-13')],
            'dcterms:publisher' => [$this->value('Fraternité Matin')],
            'dcterms:language' => [$this->value('Français')],
            'dcterms:subject' => [$this->value('Islam')],
            'dcterms:spatial' => [$this->value("Côte d'Ivoire")],
            'dcterms:abstract' => [$this->value('A formal abstract.')],
            'bibo:shortDescription' => [$this->value('A concise newspaper summary.')],
            'bibo:issue' => [$this->value('1234')],
            'bibo:pageStart' => [$this->value('3')],
            'bibo:pageEnd' => [$this->value('4')],
            'dcterms:identifier' => [$this->value('iwac-article-0000042')],
        ];

        $class = $this->createStub(ResourceClassRepresentation::class);
        $class->method('id')->willReturn(36);
        $class->method('label')->willReturn('Newspaper article');

        $item = $this->createStub(ItemRepresentation::class);
        $item->method('id')->willReturn(42);
        $item->method('value')->willReturnCallback(
            static function (string $term, array $options = []) use ($values) {
                $matches = $values[$term] ?? [];
                return !empty($options['all']) ? $matches : ($matches[0] ?? null);
            }
        );
        $item->method('media')->willReturn([]);
        $item->method('resourceClass')->willReturn($class);
        $item->method('displayTitle')->willReturn('A & B in West Africa');
        $item->method('siteUrl')->willReturnCallback(
            static function (string $slug, bool $canonical = false): string {
                return 'https://example.test/s/' . $slug . '/item/42';
            }
        );
        $item->method('primaryMedia')->willReturn(null);
        $item->method('thumbnail')->willReturn(null);
        $item->method('itemSets')->willReturn([]);
        return $item;
    }

    private function linkedValue(string $title, int $linkedId): ValueRepresentation
    {
        $linked = $this->createStub(ItemRepresentation::class);
        $linked->method('isPublic')->willReturn(true);
        $linked->method('value')->willReturnCallback(static fn ($term, $options = []) => !empty($options['all']) ? [] : null);
        $linked->method('displayTitle')->willReturn($title);
        $linked->method('siteUrl')->willReturnCallback(
            static fn (string $slug, bool $canonical = false): string
                => 'https://example.test/s/' . $slug . '/item/' . $linkedId
        );

        $value = $this->createStub(ValueRepresentation::class);
        $value->method('isPublic')->willReturn(true);
        $value->method('__toString')->willReturn($title);
        $value->method('valueResource')->willReturn($linked);
        $value->method('uri')->willReturn(null);
        return $value;
    }

    /**
     * A dcterms:language value linking a language record shaped like IWAC's:
     * titled in French, with what passes for its code in dcterms:alternative.
     *
     * @return ValueRepresentation&\PHPUnit\Framework\MockObject\Stub
     */
    private function languageValue(string $title, ?string $alternative, bool $public = true): ValueRepresentation
    {
        $alternatives = $alternative !== null ? [$this->value($alternative)] : [];
        $record = $this->createStub(ItemRepresentation::class);
        $record->method('isPublic')->willReturn(true);
        $record->method('displayTitle')->willReturn($title);
        $record->method('value')->willReturnCallback(
            static function (string $term, array $options = []) use ($alternatives) {
                $matches = $term === 'dcterms:alternative' ? $alternatives : [];
                return !empty($options['all']) ? $matches : ($matches[0] ?? null);
            }
        );

        $value = $this->createStub(ValueRepresentation::class);
        $value->method('isPublic')->willReturn($public);
        $value->method('__toString')->willReturn($title);
        $value->method('valueResource')->willReturn($record);
        return $value;
    }

    private function value(string $text, ?string $uri = null, ?string $lang = null, bool $public = true): ValueRepresentation
    {
        $value = $this->createStub(ValueRepresentation::class);
        $value->method('value')->willReturn($uri === null ? $text : null);
        $value->method('isPublic')->willReturn($public);
        $value->method('lang')->willReturn($lang);
        $value->method('__toString')->willReturn($text);
        $value->method('valueResource')->willReturn(null);
        $value->method('uri')->willReturn($uri);
        return $value;
    }

    /** @return SiteRepresentation */
    private function site(?SitePageRepresentation $homepage = null): SiteRepresentation
    {
        $site = $this->createStub(SiteRepresentation::class);
        $site->method('slug')->willReturn('afrique_ouest');
        $site->method('title')->willReturn("Collection Islam Afrique de l'Ouest");
        $site->method('homepage')->willReturn($homepage);
        return $site;
    }

    /** @param array<string,mixed> $values */
    private function settings(array $values): Settings
    {
        $settings = $this->createStub(Settings::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $id, $default = null) => $values[$id] ?? $default
        );
        return $settings;
    }

    /**
     * A static page whose blocks are [layout, block data], in order.
     *
     * @param list<array{string,array<string,mixed>}> $blocks
     */
    private function page(array $blocks = [], string $slug = 'about'): SitePageRepresentation
    {
        $page = $this->createStub(SitePageRepresentation::class);
        $page->method('id')->willReturn(12);
        $page->method('title')->willReturn('About the collection');
        $page->method('isPublic')->willReturn(true);
        $page->method('siteUrl')->willReturn('https://example.test/s/afrique_ouest/page/' . $slug);
        $page->method('blocks')->willReturn(array_map(function (array $block): SitePageBlockRepresentation {
            $stub = $this->createStub(SitePageBlockRepresentation::class);
            $stub->method('layout')->willReturn($block[0]);
            $stub->method('dataValue')->willReturnCallback(
                static fn (string $key, mixed $default = null): mixed => $block[1][$key] ?? $default
            );
            return $stub;
        }, $blocks));
        return $page;
    }

    /** @param array<string,string> $values term => text */
    private function itemSet(array $values = [], ?AssetRepresentation $thumbnail = null, bool $public = true): ItemSetRepresentation
    {
        $itemSet = $this->createStub(ItemSetRepresentation::class);
        $itemSet->method('isPublic')->willReturn($public);
        $itemSet->method('displayTitle')->willReturn('Sidwaya');
        $itemSet->method('thumbnail')->willReturn($thumbnail);
        $itemSet->method('siteUrl')->willReturnCallback(
            static fn (string $slug): string => 'https://example.test/s/' . $slug . '/item-set/9'
        );
        $itemSet->method('value')->willReturnCallback(
            fn (string $term, array $options = []): array => isset($values[$term]) ? [$this->value($values[$term])] : []
        );
        return $itemSet;
    }

    /**
     * The contents of every <meta name="$name">, in document order.
     *
     * @return string[]
     */
    private function metaContents(string $html, string $name): array
    {
        preg_match_all('#<meta name="' . preg_quote($name, '#') . '" content="([^"]*)"#', $this->decoded($html), $matches);
        return $matches[1];
    }
}
