<?php
declare(strict_types=1);

namespace IwacSeo\Test\Integration;

use IwacSeo\Router\CanonicalRedirect;
use IwacSeo\Router\IdentifierSegment;
use IwacSeo\Router\IwacIdentifier;
use IwacSeo\Router\PublicUrls;
use IwacSeo\Router\SiteRoute;
use IwacSeo\Test\Double\InMemoryIdentifierResolver;
use Laminas\Http\Request;
use Laminas\Http\Response;
use Laminas\Mvc\Controller\PluginManager;
use Laminas\Mvc\ModuleRouteListener;
use Laminas\Mvc\MvcEvent;
use Laminas\Router\Http\RouteMatch;
use Laminas\Router\Http\TreeRouteStack;
use Laminas\Router\Http\RouteInterface as HttpRouteInterface;
use Laminas\ServiceManager\ServiceManager;
use Laminas\Stdlib\ArrayUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The public URL routes, merged over Omeka 4.2.1's own route config exactly
 * as Laminas's ConfigListener merges a module's config, and matched and
 * assembled by the real Laminas router.
 *
 * Fixture records: item 12345 is iwac-article-0000123, item 55 is
 * iwac-index-0000055, item 777 has no identifier, item set 456 is
 * iwac-collection-0000012, media 900 (media never have one).
 */
final class PublicUrlsRoutingTest extends TestCase
{
    private const BARE = ['afrique_ouest', 'westafrica'];

    private InMemoryIdentifierResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new InMemoryIdentifierResolver([
            IwacIdentifier::ITEMS => [12345 => 'iwac-article-0000123', 55 => 'iwac-index-0000055'],
            IwacIdentifier::ITEM_SETS => [456 => 'iwac-collection-0000012'],
        ]);
        PublicUrls::configure(self::BARE, true, $this->resolver);
    }

    protected function tearDown(): void
    {
        PublicUrls::reset();
    }

    // ─── Matching ───────────────────────────────────────────────────────────

    public function testAnIdentifierUrlMatchesTheShowActionCoreDispatches(): void
    {
        foreach (['/afrique_ouest/item/iwac-article-0000123', '/westafrica/item/iwac-article-0000123'] as $path) {
            $match = $this->match($path);
            self::assertSame('site/resource-id', $match->getMatchedRouteName(), $path);
            self::assertSame('item', $match->getParam('controller'));
            self::assertSame('show', $match->getParam('action'));
            self::assertSame('12345', $match->getParam('id'), 'core\'s controller reads the numeric id');
            self::assertTrue($match->getParam('__SITE__'));
            self::assertSame('Omeka\Controller\Site', $match->getParam('__NAMESPACE__'));
            self::assertFalse(CanonicalRedirect::isMarked($match), $path . ' is canonical');
        }
        self::assertSame('westafrica', $this->match('/westafrica/item/iwac-article-0000123')->getParam('site-slug'));
    }

    public function testTheSameRecordUnderTheLegacyPrefixMatchesAndIsMarked(): void
    {
        $match = $this->match('/s/afrique_ouest/item/iwac-article-0000123');
        self::assertSame('12345', $match->getParam('id'));
        self::assertTrue($match->getParam(SiteRoute::LEGACY_PREFIX));
        self::assertNull($match->getParam(IdentifierSegment::NON_CANONICAL));
    }

    public function testASiteNotListedKeepsTheCorePrefix(): void
    {
        $match = $this->match('/s/staging/item/iwac-article-0000123');
        self::assertSame('staging', $match->getParam('site-slug'));
        self::assertFalse(CanonicalRedirect::isMarked($match));
        self::assertNull($this->tryMatch('/staging/item/iwac-article-0000123'), 'only listed slugs lose the prefix');
    }

    public function testANumericIdIsMarkedOnlyWhenTheRecordOwnsAnIdentifier(): void
    {
        self::assertTrue($this->match('/afrique_ouest/item/12345')->getParam(IdentifierSegment::NON_CANONICAL));
        $without = $this->match('/afrique_ouest/item/777');
        self::assertSame('777', $without->getParam('id'));
        self::assertFalse(CanonicalRedirect::isMarked($without), 'a record without an identifier keeps its numeric URL');
    }

    public function testAnUppercaseIdentifierResolvesAndIsMarked(): void
    {
        $match = $this->match('/afrique_ouest/item/IWAC-Article-0000123');
        self::assertSame('12345', $match->getParam('id'));
        self::assertTrue($match->getParam(IdentifierSegment::NON_CANONICAL));
    }

    public function testAnUnknownIdentifierIsANotFoundPageNotAnError(): void
    {
        $match = $this->match('/afrique_ouest/item/iwac-article-9999999');
        // Core's own fall-through: the generic /:controller[/:action] route,
        // with the identifier read as an action the controller does not have.
        self::assertSame('site/resource', $match->getMatchedRouteName());
        self::assertSame('iwac-article-9999999', $match->getParam('action'));
        self::assertSame(404, $this->dispatchCoreSiteController($match)->getStatusCode());
    }

    /**
     * Each controller serves its own kinds: an item identifier under
     * `item-set`, or a collection under `item`, names no page.
     */
    public function testAnIdentifierOfTheWrongKindIsNotFound(): void
    {
        $collectionUnderItem = $this->match('/afrique_ouest/item/iwac-collection-0000012');
        self::assertSame('site/resource', $collectionUnderItem->getMatchedRouteName());
        self::assertSame(404, $this->dispatchCoreSiteController($collectionUnderItem)->getStatusCode());

        $articleUnderSet = $this->match('/afrique_ouest/item-set/iwac-article-0000123');
        self::assertSame('site/resource', $articleUnderSet->getMatchedRouteName());
        self::assertSame(404, $this->dispatchCoreSiteController($articleUnderSet, 'ItemSet')->getStatusCode());

        self::assertSame('site/resource', $this->match('/afrique_ouest/media/iwac-article-0000123')->getMatchedRouteName());
        self::assertSame('site/resource', $this->match('/afrique_ouest/item/iwac-unknown-0000123')->getMatchedRouteName());
    }

    /**
     * `/item-set/<id>` is matched by `site/item-set`, not `site/resource-id`:
     * equal-priority children are tried last-declared first. The identifier
     * form reaches the same route with the same parameters, so it renders the
     * page `/item-set/456` renders today: core's item browse of the set.
     */
    public function testAnItemSetIdentifierMatchesTheRouteTheNumericUrlMatches(): void
    {
        $numeric = $this->match('/afrique_ouest/item-set/456');
        $identifier = $this->match('/afrique_ouest/item-set/iwac-collection-0000012');

        self::assertSame('site/item-set', $numeric->getMatchedRouteName());
        self::assertSame('site/item-set', $identifier->getMatchedRouteName());
        self::assertSame('Item', $identifier->getParam('controller'));
        self::assertSame('browse', $identifier->getParam('action'));
        self::assertSame('456', $identifier->getParam('item-set-id'));
        self::assertTrue($numeric->getParam(IdentifierSegment::NON_CANONICAL));
        self::assertFalse(CanonicalRedirect::isMarked($identifier));
        self::assertSame(CanonicalRedirect::params($numeric), CanonicalRedirect::params($identifier));
    }

    /** What site/resource-id does with controller item-set when it is reached (a path with an action). */
    public function testTheResourceIdRouteServesCollectionsUnderItemSet(): void
    {
        $match = $this->match('/afrique_ouest/item-set/iwac-collection-0000012/show');
        self::assertSame('site/resource-id', $match->getMatchedRouteName());
        self::assertSame('456', $match->getParam('id'));
        self::assertFalse(CanonicalRedirect::isMarked($match), 'show is the default action, so this is the identifier form');
    }

    public function testOtherActionsAndMediaStayNumeric(): void
    {
        $edit = $this->match('/afrique_ouest/item/12345/edit');
        self::assertSame('edit', $edit->getParam('action'));
        self::assertFalse(CanonicalRedirect::isMarked($edit), 'only the show action is addressed by identifier');

        $viaIdentifier = $this->match('/afrique_ouest/item/iwac-article-0000123/edit');
        self::assertSame('12345', $viaIdentifier->getParam('id'));
        self::assertTrue($viaIdentifier->getParam(IdentifierSegment::NON_CANONICAL), 'the canonical form of another action is numeric');

        $media = $this->match('/afrique_ouest/media/900');
        self::assertSame('900', $media->getParam('id'));
        self::assertFalse(CanonicalRedirect::isMarked($media));
    }

    public function testAnotherModulesChildRouteWorksUnderTheBarePrefix(): void
    {
        $match = $this->match('/westafrica/fake-module/thing');
        self::assertSame('site/fake-module', $match->getMatchedRouteName());
        self::assertSame('thing', $match->getParam('thing'));
        self::assertSame('/westafrica/fake-module/thing', $this->router()->assemble(
            ['site-slug' => 'westafrica', 'thing' => 'thing'],
            ['name' => 'site/fake-module']
        ));
    }

    /**
     * IwacSearch's routes: literal children of `site` at priority 1000
     * (`/item/search` must not be read as an item id), and top-level
     * `/search` and `/browse`, which are no site's slug.
     */
    public function testIwacSearchRoutesKeepTheirPaths(): void
    {
        self::assertSame('site/iwac-item-search', $this->match('/afrique_ouest/item/search')->getMatchedRouteName());
        self::assertSame('site/iwac-item-search', $this->match('/s/afrique_ouest/item/search')->getMatchedRouteName());
        self::assertSame('site/iwac-search', $this->match('/westafrica/search')->getMatchedRouteName());
        self::assertSame('iwac-top-search', $this->match('/search')->getMatchedRouteName());
        self::assertSame('iwac-top-browse', $this->match('/browse')->getMatchedRouteName());
        self::assertSame('iwac-seo-sitemap', $this->match('/sitemap.xml')->getMatchedRouteName());
        self::assertNull($this->tryMatch('/afrique_ouestx/item/12345'), 'a bare slug matches whole, not as a prefix');
    }

    public function testTheSiteRootMatchesBareAndUnderTheLegacyPrefix(): void
    {
        $bare = $this->match('/afrique_ouest');
        self::assertSame('site', $bare->getMatchedRouteName());
        self::assertSame('Index', $bare->getParam('controller'));
        self::assertFalse(CanonicalRedirect::isMarked($bare));
        self::assertTrue($this->match('/s/afrique_ouest')->getParam(SiteRoute::LEGACY_PREFIX));
        self::assertSame('site/page', $this->match('/afrique_ouest/page/accueil')->getMatchedRouteName());
    }

    public function testAdminAndApiAreUntouched(): void
    {
        $admin = $this->match('/admin/item/12345');
        self::assertSame('admin/id', $admin->getMatchedRouteName());
        self::assertSame('12345', $admin->getParam('id'));
        self::assertFalse(CanonicalRedirect::isMarked($admin));
        self::assertSame('/admin/item/12345', $this->router()->assemble(['controller' => 'item', 'id' => 12345], ['name' => 'admin/id']));
        self::assertNull($this->tryMatch('/admin/item/iwac-article-0000123') ?->getParam('id'));

        $api = $this->match('/api/items/12345');
        self::assertSame('api/default', $api->getMatchedRouteName());
        self::assertSame('12345', $api->getParam('id'));
        self::assertSame('/api/items/12345', $this->router()->assemble(['resource' => 'items', 'id' => 12345], ['name' => 'api/default']));
    }

    // ─── Assembling ─────────────────────────────────────────────────────────

    /** @return array<string,array{string,array<string,mixed>,string}> */
    public static function assembleCases(): array
    {
        return [
            'item' => ['site/resource-id', ['site-slug' => 'afrique_ouest', 'controller' => 'item', 'id' => 12345], '/afrique_ouest/item/iwac-article-0000123'],
            'item, string id' => ['site/resource-id', ['site-slug' => 'westafrica', 'controller' => 'item', 'id' => '12345'], '/westafrica/item/iwac-article-0000123'],
            'item, show' => ['site/resource-id', ['site-slug' => 'westafrica', 'controller' => 'item', 'id' => 55, 'action' => 'show'], '/westafrica/item/iwac-index-0000055'],
            'item, no identifier' => ['site/resource-id', ['site-slug' => 'afrique_ouest', 'controller' => 'item', 'id' => 777], '/afrique_ouest/item/777'],
            'item, other action' => ['site/resource-id', ['site-slug' => 'afrique_ouest', 'controller' => 'item', 'id' => 12345, 'action' => 'edit'], '/afrique_ouest/item/12345/edit'],
            'media' => ['site/resource-id', ['site-slug' => 'afrique_ouest', 'controller' => 'media', 'id' => 900], '/afrique_ouest/media/900'],
            'media with an item id' => ['site/resource-id', ['site-slug' => 'afrique_ouest', 'controller' => 'media', 'id' => 12345], '/afrique_ouest/media/12345'],
            'item set, item-set route' => ['site/item-set', ['site-slug' => 'afrique_ouest', 'item-set-id' => 456], '/afrique_ouest/item-set/iwac-collection-0000012'],
            'item set, resource-id route' => ['site/resource-id', ['site-slug' => 'afrique_ouest', 'controller' => 'item-set', 'id' => 456], '/afrique_ouest/item-set/iwac-collection-0000012'],
            'item id under item-set' => ['site/resource-id', ['site-slug' => 'afrique_ouest', 'controller' => 'item-set', 'id' => 12345], '/afrique_ouest/item-set/12345'],
            'site not listed' => ['site/resource-id', ['site-slug' => 'staging', 'controller' => 'item', 'id' => 12345], '/s/staging/item/iwac-article-0000123'],
            'site root' => ['site', ['site-slug' => 'westafrica'], '/westafrica'],
            'page' => ['site/page', ['site-slug' => 'westafrica', 'page-slug' => 'home'], '/westafrica/page/home'],
            'browse' => ['site/resource', ['site-slug' => 'westafrica', 'controller' => 'item'], '/westafrica/item'],
        ];
    }

    /** @param array<string,mixed> $params */
    #[DataProvider('assembleCases')]
    public function testAssemblesTheCanonicalForm(string $route, array $params, string $expected): void
    {
        self::assertSame($expected, $this->router()->assemble($params, ['name' => $route]));
    }

    /**
     * The theme and core's admin build item-set links through
     * site/resource-id, ItemSetRepresentation::siteUrl() through
     * site/item-set: both print the same URL.
     */
    public function testBothWaysOfBuildingAnItemSetLinkPrintTheSameUrl(): void
    {
        $router = $this->router();
        foreach ([456, 999] as $id) {
            self::assertSame(
                $router->assemble(['site-slug' => 'westafrica', 'item-set-id' => $id], ['name' => 'site/item-set']),
                $router->assemble(['site-slug' => 'westafrica', 'controller' => 'item-set', 'id' => $id], ['name' => 'site/resource-id'])
            );
        }
    }

    public function testQueryStringsAreAssembledAsCoreAssemblesThem(): void
    {
        self::assertSame(
            '/afrique_ouest/item/iwac-article-0000123?lr_page=2',
            $this->router()->assemble(
                ['site-slug' => 'afrique_ouest', 'controller' => 'item', 'id' => 12345],
                ['name' => 'site/resource-id', 'query' => ['lr_page' => 2]]
            )
        );
    }

    // ─── Switches ───────────────────────────────────────────────────────────

    /** @return array<string,array{string}> */
    public static function corePaths(): array
    {
        $paths = [];
        foreach (
            [
            '/s/afrique_ouest', '/s/afrique_ouest/item/12345', '/s/afrique_ouest/item/777', '/s/afrique_ouest/item/12345/edit',
            '/s/westafrica/item-set/456', '/s/westafrica/media/900', '/s/westafrica/page/home', '/s/westafrica/item',
            '/s/afrique_ouest/item/iwac-article-0000123', '/s/westafrica/item-set/iwac-collection-0000012',
            '/afrique_ouest/item/12345', '/afrique_ouest', '/admin/item/12345', '/api/items/12345',
            ] as $path
        ) {
            $paths[$path] = [$path];
        }
        return $paths;
    }

    /** With both switches off, every path matches exactly as core's router matches it. */
    #[DataProvider('corePaths')]
    public function testBothSwitchesOffIsCore(string $path): void
    {
        PublicUrls::configure([], false, $this->resolver);
        $core = self::moduleRouter(false);

        $ours = $this->tryMatch($path);
        $theirs = $core->match($this->request($path));
        self::assertSame($theirs?->getMatchedRouteName(), $ours?->getMatchedRouteName(), $path);
        self::assertSame($theirs?->getParams(), $ours?->getParams(), $path);
    }

    public function testBothSwitchesOffAssemblesAsCore(): void
    {
        PublicUrls::configure([], false, $this->resolver);
        $core = self::moduleRouter(false);
        foreach (self::assembleCases() as [$route, $params]) {
            self::assertSame($core->assemble($params, ['name' => $route]), $this->router()->assemble($params, ['name' => $route]));
        }
    }

    public function testIdentifierUrlsAloneKeepThePrefix(): void
    {
        PublicUrls::configure([], true, $this->resolver);
        self::assertSame('/s/afrique_ouest/item/iwac-article-0000123', $this->router()->assemble(
            ['site-slug' => 'afrique_ouest', 'controller' => 'item', 'id' => 12345],
            ['name' => 'site/resource-id']
        ));
        self::assertNull($this->tryMatch('/afrique_ouest/item/iwac-article-0000123'));
        self::assertFalse(CanonicalRedirect::isMarked($this->match('/s/afrique_ouest/item/iwac-article-0000123')));
    }

    public function testBareSlugsAloneKeepNumericIds(): void
    {
        PublicUrls::configure(self::BARE, false, $this->resolver);
        self::assertSame('/afrique_ouest/item/12345', $this->router()->assemble(
            ['site-slug' => 'afrique_ouest', 'controller' => 'item', 'id' => 12345],
            ['name' => 'site/resource-id']
        ));
        self::assertFalse(CanonicalRedirect::isMarked($this->match('/afrique_ouest/item/12345')));
        self::assertSame('site/resource', $this->match('/afrique_ouest/item/iwac-article-0000123')->getMatchedRouteName());
    }

    public function testNoResolverMeansNoIdentifiersEvenWhenSwitchedOn(): void
    {
        PublicUrls::configure(self::BARE, true, null);
        self::assertFalse(PublicUrls::identifierUrlsActive());
        self::assertSame('/afrique_ouest/item/12345', $this->router()->assemble(
            ['site-slug' => 'afrique_ouest', 'controller' => 'item', 'id' => 12345],
            ['name' => 'site/resource-id']
        ));
    }

    // ─── Redirects ──────────────────────────────────────────────────────────

    public function testALegacyNumericUrlRedirectsInOneHopWithItsQueryVerbatim(): void
    {
        $path = '/s/afrique_ouest/item/12345';
        $query = 'lr_page=2&lr_q=Hadj%20%C3%A9t%C3%A9&b%5B0%5D=1';
        self::assertSame(
            '/afrique_ouest/item/iwac-article-0000123?' . $query,
            $this->redirectTarget($path . '?' . $query)
        );
    }

    /** @return array<string,array{string,?string}> */
    public static function redirectCases(): array
    {
        return [
            'legacy prefix, identifier' => ['/s/westafrica/item/iwac-article-0000123', '/westafrica/item/iwac-article-0000123'],
            'numeric' => ['/westafrica/item/12345', '/westafrica/item/iwac-article-0000123'],
            'uppercase' => ['/westafrica/item/IWAC-ARTICLE-0000123', '/westafrica/item/iwac-article-0000123'],
            'legacy uppercase' => ['/s/westafrica/item/IWAC-ARTICLE-0000123', '/westafrica/item/iwac-article-0000123'],
            'identifier, other action' => ['/westafrica/item/iwac-article-0000123/edit', '/westafrica/item/12345/edit'],
            'item set' => ['/s/afrique_ouest/item-set/456', '/afrique_ouest/item-set/iwac-collection-0000012'],
            'item set, numeric' => ['/afrique_ouest/item-set/456', '/afrique_ouest/item-set/iwac-collection-0000012'],
            'legacy, no identifier' => ['/s/afrique_ouest/item/777', '/afrique_ouest/item/777'],
            'legacy media' => ['/s/afrique_ouest/media/900', '/afrique_ouest/media/900'],
            'legacy site root' => ['/s/afrique_ouest', '/afrique_ouest'],
            'legacy page' => ['/s/afrique_ouest/page/accueil', '/afrique_ouest/page/accueil'],
            'legacy browse' => ['/s/afrique_ouest/item', '/afrique_ouest/item'],
            'legacy module child' => ['/s/afrique_ouest/fake-module/x', '/afrique_ouest/fake-module/x'],
            'legacy IwacSearch' => ['/s/afrique_ouest/item/search', '/afrique_ouest/item/search'],
            'canonical item' => ['/westafrica/item/iwac-article-0000123', null],
            'no identifier' => ['/afrique_ouest/item/777', null],
            'site not listed' => ['/s/staging/item/12345', '/s/staging/item/iwac-article-0000123'],
            'site not listed, canonical' => ['/s/staging/item/iwac-article-0000123', null],
            'admin' => ['/admin/item/12345', null],
            'api' => ['/api/items/12345', null],
            'module host root' => ['/sitemap.xml', null],
            'top-level search' => ['/search', null],
        ];
    }

    #[DataProvider('redirectCases')]
    public function testRedirectsExactlyTheNonCanonicalPublicUrls(string $path, ?string $expected): void
    {
        self::assertSame($expected, $this->redirectTarget($path));
    }

    /**
     * No loop: the target of every redirect matches without a mark, and so
     * would be answered itself, not redirected again.
     */
    #[DataProvider('redirectCases')]
    public function testEveryRedirectTargetIsItselfCanonical(string $path, ?string $expected): void
    {
        $target = $this->redirectTarget($path . '?x=1');
        if ($target === null) {
            self::assertNull($expected);
            return;
        }
        $match = $this->match((string) parse_url($target, PHP_URL_PATH));
        self::assertFalse(CanonicalRedirect::isMarked($match), $target);
        self::assertNull($this->redirectTarget($target), $target . ' redirects again');
    }

    /**
     * A legacy prefix alone is cut out of the path as it arrived: whatever
     * route matched (another module's, a Regex, a Wildcard, an optional
     * segment, a default action spelled out), the rest of the path is kept
     * byte for byte, and the target reaches the same route unmarked.
     *
     * @return array<string,array{string}>
     */
    public static function legacyPaths(): array
    {
        $paths = [];
        foreach (
            [
            '/s/afrique_ouest/item/browse',
            '/s/afrique_ouest/item/browse?x=1&y[]=%C3%A9',
            '/s/afrique_ouest/item-set/browse',
            '/s/westafrica/fake-opt',
            '/s/westafrica/fake-opt/one',
            '/s/westafrica/fake-opt/one/list',
            '/s/westafrica/fake-opt/one/list/',
            '/s/westafrica/fake-rx/thing.json',
            '/s/westafrica/fake-rx/thing',
            '/s/westafrica/fake-wild/a/1/b/2',
            '/s/westafrica/fake-wild/sort/caf%C3%A9%2Fbar',
            '/s/westafrica/fake-module/caf%C3%A9',
            '/s/westafrica/fake-module/A%20B',
            '/s/westafrica/page/accueil',
            ] as $path
        ) {
            $paths[$path] = [$path];
        }
        return $paths;
    }

    #[DataProvider('legacyPaths')]
    public function testALegacyPrefixAloneIsCutOutOfThePathAsItArrived(string $pathAndQuery): void
    {
        $request = $this->request($pathAndQuery);
        $original = $this->router()->match($request);
        self::assertInstanceOf(RouteMatch::class, $original, $pathAndQuery . ' matches no route');
        self::assertNull($original->getParam(IdentifierSegment::NON_CANONICAL));
        $name = $original->getMatchedRouteName();

        $expected = (string) preg_replace('#^/s/#', '/', $pathAndQuery);
        self::assertSame($expected, $this->redirectTarget($pathAndQuery));

        $target = $this->match((string) parse_url($expected, PHP_URL_PATH));
        self::assertSame($name, $target->getMatchedRouteName(), 'the target reaches the same route');
        self::assertFalse(CanonicalRedirect::isMarked($target));
        self::assertNull($this->redirectTarget($expected));
    }

    /** The case a round trip through assemble() used to get wrong. */
    public function testRoutesThatDoNotRoundTripKeepTheirPath(): void
    {
        // The Regex spec drops the format, the Wildcard reorders nothing but
        // is rebuilt from params, the optional segments and the default action
        // would be dropped by an assemble.
        self::assertSame('/westafrica/fake-rx/thing.json', $this->redirectTarget('/s/westafrica/fake-rx/thing.json'));
        self::assertSame('/westafrica/fake-opt/one/list/', $this->redirectTarget('/s/westafrica/fake-opt/one/list/'));
        self::assertSame('/afrique_ouest/item/browse', $this->redirectTarget('/s/afrique_ouest/item/browse'));
        self::assertNotSame(
            '/westafrica/fake-rx/thing.json',
            $this->router()->assemble(['site-slug' => 'westafrica', 'name' => 'thing', 'format' => 'json'], ['name' => 'site/fake-regex']),
            'the Regex route is indeed lossy'
        );
    }

    public function testAPercentEncodedSlugIsNotASiteAndIsLeftAlone(): void
    {
        // Core's slug constraint is read on the raw path, so this is no route
        // at all, as it was before; nothing is redirected or re-encoded.
        self::assertNull($this->tryMatch('/s/afrique%5Fouest/item/12345'));
        self::assertNull($this->redirectTarget('/s/afrique%5Fouest/item/12345'));
    }

    /** Omeka installed in a sub-directory: `/s` is removed right after the base URL, and only there. */
    public function testTheLegacyPrefixIsCutAfterTheBaseUrl(): void
    {
        $router = self::moduleRouter();
        $router->setBaseUrl('/omeka');
        $target = function (string $path) use ($router): ?string {
            $request = $this->request($path);
            $match = $router->match($request);
            if (!$match instanceof RouteMatch) {
                return null;
            }
            $this->applyModuleRouteListener($match);
            return CanonicalRedirect::target($request, $match, $router);
        };

        self::assertSame('/omeka/afrique_ouest/item/browse?x=1', $target('/omeka/s/afrique_ouest/item/browse?x=1'));
        self::assertSame('/omeka/westafrica/fake-module/s', $target('/omeka/s/westafrica/fake-module/s'));
        self::assertSame(
            '/omeka/afrique_ouest/item/iwac-article-0000123?lr_page=2',
            $target('/omeka/s/afrique_ouest/item/12345?lr_page=2'),
            'a numeric id is still fixed in the same hop'
        );
        self::assertNull($target('/omeka/afrique_ouest/item/browse'));
        self::assertNull($target('/omeka/afrique_ouest/item/iwac-article-0000123'));
    }

    public function testOnlyGetAndHeadAreRedirected(): void
    {
        self::assertSame('/afrique_ouest/item/iwac-article-0000123', $this->redirectTarget('/s/afrique_ouest/item/12345', 'HEAD'));
        foreach (['POST', 'PUT', 'DELETE', 'PATCH', 'OPTIONS'] as $method) {
            self::assertNull($this->redirectTarget('/s/afrique_ouest/item/12345', $method), $method);
        }
        // The old URL still works for them: it matches core's show action.
        $match = $this->match('/s/afrique_ouest/item/12345');
        self::assertSame(['item', 'show', '12345'], [$match->getParam('controller'), $match->getParam('action'), $match->getParam('id')]);
    }

    /** The MVC listener answers 301 with the Location, and passes a canonical request through. */
    public function testTheRouteListenerAnswers301(): void
    {
        $event = $this->routedEvent('/s/westafrica/item/12345?lr_page=2');
        $response = CanonicalRedirect::onRoute($event);

        self::assertInstanceOf(Response::class, $response);
        self::assertSame(301, $response->getStatusCode());
        $location = $response->getHeaders()->get('Location');
        self::assertNotFalse($location);
        self::assertSame('/westafrica/item/iwac-article-0000123?lr_page=2', $location->getFieldValue());

        self::assertNull(CanonicalRedirect::onRoute($this->routedEvent('/westafrica/item/iwac-article-0000123?lr_page=2')));
    }

    public function testTheRedirectNamesThePublicOriginWhenOneIsPinned(): void
    {
        putenv('IWAC_SEO_PUBLIC_ORIGIN=https://islam.zmo.de');
        try {
            $response = CanonicalRedirect::onRoute($this->routedEvent('/s/afrique_ouest/item/12345?lr_page=2'));
            self::assertNotNull($response);
            $location = $response->getHeaders()->get('Location');
            self::assertNotFalse($location);
            self::assertSame(
                'https://islam.zmo.de/afrique_ouest/item/iwac-article-0000123?lr_page=2',
                $location->getFieldValue()
            );
        } finally {
            putenv('IWAC_SEO_PUBLIC_ORIGIN');
        }
    }

    // ─── Helpers ────────────────────────────────────────────────────────────

    private function redirectTarget(string $pathAndQuery, string $method = 'GET'): ?string
    {
        $request = $this->request($pathAndQuery, $method);
        $match = $this->router()->match($request);
        if (!$match instanceof RouteMatch) {
            return null;
        }
        $this->applyModuleRouteListener($match);
        return CanonicalRedirect::target($request, $match, $this->router());
    }

    private function routedEvent(string $pathAndQuery): MvcEvent
    {
        $request = $this->request($pathAndQuery);
        $match = $this->router()->match($request);
        self::assertInstanceOf(RouteMatch::class, $match);
        $this->applyModuleRouteListener($match);
        $event = new MvcEvent();
        $event->setRequest($request);
        $event->setResponse(new Response());
        $event->setRouter($this->router());
        $event->setRouteMatch($match);
        return $event;
    }

    /** What Omeka's ModuleRouteListener does to the match before the redirect listener sees it. */
    private function applyModuleRouteListener(RouteMatch $match): void
    {
        $event = new MvcEvent();
        $event->setRouteMatch($match);
        (new ModuleRouteListener())->onRoute($event);
    }

    private function dispatchCoreSiteController(RouteMatch $match, string $controller = 'Item'): Response
    {
        $class = 'Omeka\Controller\Site\\' . $controller . 'Controller';
        /** @var \Laminas\Mvc\Controller\AbstractActionController $instance */
        $instance = new $class();
        $instance->setPluginManager(new PluginManager(new ServiceManager()));
        $event = new MvcEvent();
        $event->setRouteMatch($match);
        $instance->setEvent($event);
        $response = new Response();
        $instance->dispatch(new Request(), $response);
        return $response;
    }

    private function match(string $path): RouteMatch
    {
        $match = $this->tryMatch($path);
        self::assertInstanceOf(RouteMatch::class, $match, $path . ' matches no route');
        return $match;
    }

    private function tryMatch(string $path): ?RouteMatch
    {
        $match = $this->router()->match($this->request($path));
        return $match instanceof RouteMatch ? $match : null;
    }

    private function request(string $pathAndQuery, string $method = 'GET'): Request
    {
        $request = new Request();
        $request->setMethod($method);
        $request->setUri('https://islam.zmo.de' . $pathAndQuery);
        return $request;
    }

    /** @var TreeRouteStack<HttpRouteInterface>|null */
    private ?TreeRouteStack $router = null;

    /** @return TreeRouteStack<HttpRouteInterface> */
    private function router(): TreeRouteStack
    {
        return $this->router ??= self::moduleRouter();
    }

    /**
     * Core's routes with the module's merged over them, plus routes other
     * modules add. Without $publicUrls, the module's own routes but core's
     * `site` route types: what the router was before this change.
     *
     * @return TreeRouteStack<HttpRouteInterface>
     */
    public static function moduleRouter(bool $publicUrls = true): TreeRouteStack
    {
        $module = require dirname(__DIR__, 2) . '/config/module.config.php';
        $ours = $module['router']['routes'];
        if (!$publicUrls) {
            unset($ours['site']);
        }
        $routes = ArrayUtils::merge(self::coreRoutes(), $ours);
        $routes = ArrayUtils::merge($routes, self::otherModulesRoutes());
        $router = new TreeRouteStack();
        $router->addRoutes($routes);
        $router->setBaseUrl('');
        return $router;
    }

    /** @return array<string,mixed> */
    private static function coreRoutes(): array
    {
        if (!defined('OMEKA_PATH')) {
            define('OMEKA_PATH', rtrim((string) getenv('OMEKA_PATH'), '\\/'));
        }
        return (require OMEKA_PATH . '/application/config/routes.config.php')['router']['routes'];
    }

    /**
     * A third-party child of `site`, and IwacSearch's routes as it declares
     * them: literal site children at priority 1000 and top-level pages.
     *
     * @return array<string,mixed>
     */
    private static function otherModulesRoutes(): array
    {
        $literal = static fn (string $route, int $priority = 0): array => [
            'type' => \Laminas\Router\Http\Literal::class,
            'priority' => $priority,
            'options' => ['route' => $route, 'defaults' => ['controller' => 'Other', 'action' => 'index']],
        ];
        return [
            'site' => ['child_routes' => [
                'fake-module' => [
                    'type' => \Laminas\Router\Http\Segment::class,
                    'options' => ['route' => '/fake-module/:thing', 'defaults' => ['controller' => 'Fake', 'action' => 'index']],
                ],
                'iwac-item-search' => $literal('/item/search', 1000),
                'iwac-search' => $literal('/search', 1000),
                // Routes whose match does not survive an assemble.
                'fake-optional' => [
                    'type' => \Laminas\Router\Http\Segment::class,
                    'options' => [
                        'route' => '/fake-opt[/:a[/:b]][/]',
                        'defaults' => ['controller' => 'Fake', 'action' => 'index', 'a' => 'one', 'b' => 'list'],
                    ],
                ],
                'fake-regex' => [
                    'type' => \Laminas\Router\Http\Regex::class,
                    'options' => [
                        'regex' => '/fake-rx/(?<name>[a-z]+)(\\.(?<format>json|xml))?',
                        'spec' => '/fake-rx/%name%',
                        'defaults' => ['controller' => 'Fake', 'action' => 'index'],
                    ],
                ],
                'fake-wild' => [
                    'type' => \Laminas\Router\Http\Literal::class,
                    'options' => ['route' => '/fake-wild', 'defaults' => ['controller' => 'Fake', 'action' => 'index']],
                    'may_terminate' => true,
                    'child_routes' => [
                        'params' => ['type' => \Laminas\Router\Http\Wildcard::class],
                    ],
                ],
            ]],
            'iwac-top-search' => $literal('/search'),
            'iwac-top-browse' => $literal('/browse'),
        ];
    }
}
