<?php
declare(strict_types=1);

namespace IwacSeo\Service;

use IwacSeo\Router\PublicUrls;
use Laminas\ServiceManager\Factory\FactoryInterface;
use Psr\Container\ContainerInterface;

final class LlmsTxtFactory implements FactoryInterface
{
    /**
     * @param string $requestedName
     * @param array<mixed>|null $options
     */
    public function __invoke(ContainerInterface $container, $requestedName, ?array $options = null): LlmsTxt
    {
        $config = (array) $container->get('Config');
        $llms = $config['iwac_seo']['llms'] ?? [];
        return new LlmsTxt(is_array($llms) ? $llms : [], PublicUrls::settings($config)['bare_slugs']);
    }
}
