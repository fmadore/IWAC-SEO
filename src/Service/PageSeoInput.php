<?php
declare(strict_types=1);

namespace IwacSeo\Service;

/**
 * The static-page SEO form as submitted: the values as typed, for showing the
 * form again when a save fails, and the overrides to store.
 */
final class PageSeoInput
{
    /**
     * @param array<int,array<string,mixed>> $overrides page id => what to store, complete for the site
     * @param array<int,string> $invalidDates page id => a citation date no citation could read
     */
    private function __construct(
        public readonly array $overrides,
        public readonly array $invalidDates,
    ) {
    }

    /**
     * @param mixed $posted `pages[id][field]` from the request
     * @param int[] $pageIds the site's pages; anything else posted is ignored
     * @param array<int,array<string,mixed>> $stored what is saved now. A page
     *   the request does not mention keeps it: a page added since the form was
     *   opened, or fields PHP dropped at max_input_vars, must not be cleared.
     */
    public static function fromPost(mixed $posted, array $pageIds, array $stored): self
    {
        $overrides = $invalidDates = [];
        foreach ($pageIds as $id) {
            $fields = is_array($posted) ? $posted[$id] ?? null : null;
            $values = is_array($fields) ? self::values($fields) : $stored[$id] ?? [];
            if ($values !== []) {
                $overrides[$id] = $values;
            }
            $date = $values['citation_date'] ?? null;
            if (is_array($fields) && is_string($date) && !PageCitationData::isValidDate($date)) {
                $invalidDates[$id] = $date;
            }
        }
        return new self($overrides, $invalidDates);
    }

    /**
     * The pages whose overrides differ from $stored.
     *
     * @param array<int,array<string,mixed>> $stored
     * @return int[]
     */
    public function changedFrom(array $stored): array
    {
        return array_values(array_filter(
            array_unique([...array_keys($this->overrides), ...array_keys($stored)]),
            // Loosely: the same values in another key order are the same.
            fn (int $id): bool => ($this->overrides[$id] ?? []) != ($stored[$id] ?? [])
        ));
    }

    /**
     * One page's overrides, without the fields left blank.
     *
     * @param array<mixed> $fields
     * @return array<string,mixed>
     */
    private static function values(array $fields): array
    {
        $text = static fn (string $name): string => is_scalar($fields[$name] ?? null) ? trim((string) $fields[$name]) : '';
        $robots = $text('robots');
        $authors = array_map('trim', preg_split('/\R/u', $text('citation_authors')) ?: []);
        return array_filter([
            'title'            => $text('title'),
            'description'      => $text('description'),
            'image'            => (int) $text('image') ?: null,
            'robots'           => in_array($robots, PageIndexability::ROBOTS, true) ? $robots : '',
            'citation_authors' => implode("\n", array_filter($authors, static fn (string $author): bool => $author !== '')),
            'citation_title'   => $text('citation_title'),
            'citation_date'    => $text('citation_date'),
        ], static fn (mixed $value): bool => $value !== null && $value !== '');
    }
}
