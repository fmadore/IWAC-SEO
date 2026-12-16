<?php
declare(strict_types=1);

namespace IwacSeo\Service\Controller;

use IwacSeo\Controller\Admin\SeoController;
use IwacSeo\Service\Hreflang;
use IwacSeo\Service\PageSeoStore;
use IwacSeo\Service\SitemapGenerator;
use IwacSeo\Service\SiteResolver;
use IwacSeo\Service\SettingsGate;
use Laminas\ServiceManager\Factory\FactoryInterface;
use Psr\Container\ContainerInterface;

final class SeoControllerFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $container, $requestedName, ?array $options = null): SeoController
    {
        return new SeoController(
            $container->get(SitemapGenerator::class),
            $container->get(PageSeoStore::class),
            $container->get('Omeka\ApiManager'),
            $container->get(SettingsGate::class),
            $container->get(SiteResolver::class),
            $container->get(Hreflang::class),
            $container->get(\IwacSeo\Service\CitationData::class),
            $container->get(\IwacSeo\Service\CitationFormatter::class),
            new \IwacSeo\Service\PingRepository($container->get('Omeka\Connection')),
            (array) ($container->get('Config')['iwac_seo']['citation']['page']['authors'] ?? []),
            $container->get(\IwacSeo\Service\IdentifierLookup::class),
        );
    }
}
