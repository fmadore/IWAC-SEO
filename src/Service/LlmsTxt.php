<?php
declare(strict_types=1);

namespace IwacSeo\Service;

use IwacSeo\Router\PublicUrls;

/**
 * The /llms.txt body (https://llmstxt.org/): a short Markdown guide for AI
 * agents that land on the site, saying what the collection is, how to read it
 * responsibly, and where the machine interfaces are — the MCP server, the
 * Omeka API, IIIF, the citation exports and the Hugging Face dataset. Without
 * it an agent sees only HTML pages and never learns those exist.
 *
 * The words are instance data (`iwac_seo.llms` in config/instance.config.php);
 * this class only shapes them into the format: an H1, a blockquote summary,
 * free notes, then H2 sections of `- [title](url): notes` links. A link whose
 * url starts with `/` is made absolute on the public host. A link marked
 * `'requires' => 'sitemap'` is left out while the sitemap is switched off, so
 * the file never points at a 404. Paths are written in core's form,
 * `/s/<slug>/…`; for a site served without the prefix
 * (`iwac_seo.urls.bare_slugs`) they are printed as `/<slug>/…`, in urls and
 * in prose alike.
 */
final class LlmsTxt
{
    /**
     * @param array<mixed> $config the `iwac_seo.llms` map
     * @param list<string> $bareSlugs sites served at /<slug>/ rather than /s/<slug>/
     */
    public function __construct(private readonly array $config, private readonly array $bareSlugs = [])
    {
    }

    public function isConfigured(): bool
    {
        return self::line($this->config['title'] ?? null) !== '';
    }

    public function render(string $hostUrl, bool $sitemapEnabled): string
    {
        $host = rtrim($hostUrl, '/');
        $out = ['# ' . self::line($this->config['title'] ?? null)];

        $summary = self::line($this->config['summary'] ?? null);
        if ($summary !== '') {
            $out[] = '';
            $out[] = '> ' . $summary;
        }

        $notes = [];
        foreach (self::list($this->config['notes'] ?? null) as $note) {
            $note = $this->path(self::line($note));
            if ($note !== '') {
                $notes[] = '- ' . $note;
            }
        }
        if ($notes !== []) {
            $out[] = '';
            array_push($out, ...$notes);
        }

        foreach (self::list($this->config['sections'] ?? null) as $heading => $links) {
            $heading = self::line(is_string($heading) ? $heading : null);
            $lines = [];
            foreach (self::list($links) as $link) {
                $rendered = is_array($link) ? $this->link($link, $host, $sitemapEnabled) : null;
                if ($rendered !== null) {
                    $lines[] = $rendered;
                }
            }
            if ($heading === '' || $lines === []) {
                continue;
            }
            $out[] = '';
            $out[] = '## ' . $heading;
            $out[] = '';
            array_push($out, ...$lines);
        }

        return implode("\n", $out) . "\n";
    }

    /**
     * @param array<mixed> $link
     */
    private function link(array $link, string $host, bool $sitemapEnabled): ?string
    {
        if (($link['requires'] ?? null) === 'sitemap' && !$sitemapEnabled) {
            return null;
        }
        $title = self::line($link['title'] ?? null);
        $url = $this->path(self::line($link['url'] ?? null));
        if ($title === '' || $url === '' || preg_match('/[\s()<>]/', $url)) {
            return null;
        }
        if ($url[0] === '/') {
            $url = $host . $url;
        } elseif (!preg_match('#^https?://#i', $url)) {
            return null;
        }
        // Brackets would close the link text early.
        $title = strtr($title, ['[' => '(', ']' => ')']);
        $notes = $this->path(self::line($link['notes'] ?? null));
        return '- [' . $title . '](' . $url . ')' . ($notes !== '' ? ': ' . $notes : '');
    }

    /** Core-form site paths in $text, in the form the routes print. */
    private function path(string $text): string
    {
        return PublicUrls::withoutLegacyPrefix($text, $this->bareSlugs);
    }

    /** One line of text: a stray newline in config must not open a heading or a list of its own. */
    private static function line(mixed $value): string
    {
        return is_string($value) ? trim((string) preg_replace('/\s+/u', ' ', $value)) : '';
    }

    /** @return array<mixed> */
    private static function list(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }
}
