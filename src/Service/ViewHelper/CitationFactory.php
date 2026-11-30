<?php
declare(strict_types=1);

namespace IwacSeo\Service\ViewHelper;

use IwacSeo\Service\CitationData;
use IwacSeo\Service\CitationFormatter;
use IwacSeo\Service\PageCitationData;
use IwacSeo\Service\PageSeoStore;
use IwacSeo\Service\SettingsGate;
use IwacSeo\Service\ZoteroRdf;
use IwacSeo\View\Helper\Citation;
use Laminas\ServiceManager\Factory\FactoryInterface;
use Psr\Container\ContainerInterface;

final class CitationFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $container, $requestedName, ?array $options = null): Citation
    {
        $config = $container->get('Config')['iwac_seo']['citation'] ?? [];

        // The panel shares the citation kill-switch with the Highwire/DC meta
        // tags — through the same SettingsGate, so there is one definition of
        // "on" rather than a copy that has to be kept in sync by hand.
        $settings = $container->get(SettingsGate::class);
        $enabled = $settings->isOn('iwac_seo_citation_meta', true);

        return new Citation(
            $container->get(CitationData::class),
            $container->get(CitationFormatter::class),
            $container->get(ZoteroRdf::class),
            $config['default_style'] ?? 'chicago',
            $config['styles'] ?? ['chicago' => 'Chicago', 'apa' => 'APA', 'mla' => 'MLA'],
            $config['formats'] ?? ['bibtex', 'ris', 'csljson'],
            $enabled,
            $container->get(PageCitationData::class),
            $container->get(PageSeoStore::class),
            // The same switch the unAPI controller and discovery link read.
            $settings->isOn('iwac_seo_unapi', true),
        );
    }
}
