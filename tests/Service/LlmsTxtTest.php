<?php
declare(strict_types=1);

namespace IwacSeo\Test\Service;

use IwacSeo\Service\LlmsTxt;
use PHPUnit\Framework\TestCase;

final class LlmsTxtTest extends TestCase
{
    public function testRendersTheLlmsTxtShape(): void
    {
        $llms = new LlmsTxt([
            'title' => 'IWAC',
            'summary' => 'A collection.',
            'notes' => ['Search in French.'],
            'sections' => [
                'Machine access' => [
                    ['title' => 'MCP server', 'url' => '/mcp', 'notes' => 'read-only'],
                    ['title' => 'Dataset', 'url' => 'https://huggingface.co/datasets/x/y'],
                ],
                'Optional' => [
                    ['title' => 'Sitemap', 'url' => '/sitemap.xml', 'requires' => 'sitemap'],
                ],
            ],
        ]);

        self::assertSame(
            "# IWAC\n\n> A collection.\n\n- Search in French.\n\n## Machine access\n\n"
            . "- [MCP server](https://islam.zmo.de/mcp): read-only\n"
            . "- [Dataset](https://huggingface.co/datasets/x/y)\n\n"
            . "## Optional\n\n- [Sitemap](https://islam.zmo.de/sitemap.xml)\n",
            $llms->render('https://islam.zmo.de/', true)
        );
        self::assertStringNotContainsString('Optional', $llms->render('https://islam.zmo.de', false), 'an emptied section is dropped');
    }

    public function testIsUnconfiguredWithoutATitle(): void
    {
        self::assertFalse((new LlmsTxt([]))->isConfigured());
        self::assertFalse((new LlmsTxt(['title' => "  \n"]))->isConfigured());
        self::assertTrue((new LlmsTxt(['title' => 'IWAC']))->isConfigured());
    }

    public function testConfigCannotBreakTheMarkdown(): void
    {
        $body = (new LlmsTxt([
            'title' => "IWAC\n## Injected",
            'notes' => ["one\n# two", 42],
            'sections' => [
                'Links' => [
                    ['title' => 'Spaced', 'url' => '/a b'],
                    ['title' => 'Paren', 'url' => '/a)(b'],
                    ['title' => 'Script', 'url' => 'javascript:alert(1)'],
                    ['title' => 'Relative', 'url' => 'relative/path'],
                    ['title' => '', 'url' => '/untitled'],
                    ['title' => 'Bracket ] text', 'url' => '/ok'],
                    'not a link',
                ],
                7 => [['title' => 'Unnamed', 'url' => '/x']],
            ],
        ]))->render('https://islam.zmo.de', true);

        self::assertSame("# IWAC ## Injected\n\n- one # two\n\n## Links\n\n- [Bracket ) text](https://islam.zmo.de/ok)\n", $body);
    }
}
