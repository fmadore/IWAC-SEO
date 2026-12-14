<?php
declare(strict_types=1);

namespace IwacSeo\Service;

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
 * the file never points at a 404.
 */
final class LlmsTxt
{
    /**
     * @param array<mixed> $config the `iwac_seo.llms` map
     */
    public function __construct(private readonly array $config)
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
            $note = self::line($note);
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
                $rendered = is_array($link) ? self::link($link, $host, $sitemapEnabled) : null;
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
    private static function link(array $link, string $host, bool $sitemapEnabled): ?string
    {
        if (($link['requires'] ?? null) === 'sitemap' && !$sitemapEnabled) {
            return null;
        }
        $title = self::line($link['title'] ?? null);
        $url = self::line($link['url'] ?? null);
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
        $notes = self::line($link['notes'] ?? null);
        return '- [' . $title . '](' . $url . ')' . ($notes !== '' ? ': ' . $notes : '');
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
