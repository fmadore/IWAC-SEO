<?php
declare(strict_types=1);

namespace IwacSeo\Service;

use Laminas\ServiceManager\Factory\FactoryInterface;
use Psr\Container\ContainerInterface;

final class ContentChangesFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $container, $requestedName, ?array $options = null): ContentChanges
    {
        return new ContentChanges(
            $container->get(SettingsGate::class),
            $container->get(SitemapGenerator::class),
            $container->get(PingQueue::class),
            $container->get(SiteResolver::class),
            $container->get(IdentifierLookup::class),
            $container->get('Omeka\Logger'),
        );
    }
}
