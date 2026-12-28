<?php
declare(strict_types=1);

namespace IwacSeo\Test\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\DebugStack;
use IwacSeo\Router\IwacIdentifier;
use IwacSeo\Service\IdentifierLookup;
use PHPUnit\Framework\TestCase;

/**
 * The lookup's SQL, on Omeka's own table layout (value, resource, property,
 * vocabulary, item_item_set) in SQLite.
 */
final class IdentifierLookupTest extends TestCase
{
    private const ITEM = 'Omeka\Entity\Item';
    private const SET = 'Omeka\Entity\ItemSet';

    private Connection $connection;
    private DebugStack $queries;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach (
            [
            'CREATE TABLE vocabulary (id INTEGER PRIMARY KEY, namespace_uri TEXT, prefix TEXT)',
            'CREATE TABLE property (id INTEGER PRIMARY KEY, vocabulary_id INTEGER, local_name TEXT)',
            'CREATE TABLE resource (id INTEGER PRIMARY KEY, resource_type TEXT, is_public INTEGER)',
            'CREATE TABLE value (id INTEGER PRIMARY KEY AUTOINCREMENT, resource_id INTEGER, property_id INTEGER,
                value_resource_id INTEGER, value TEXT, is_public INTEGER)',
            'CREATE TABLE item_item_set (item_id INTEGER, item_set_id INTEGER)',
            ] as $sql
        ) {
            $this->connection->executeStatement($sql);
        }
        $this->connection->insert('vocabulary', ['id' => 1, 'namespace_uri' => 'http://purl.org/dc/terms/', 'prefix' => 'dcterms']);
        $this->connection->insert('property', ['id' => 10, 'vocabulary_id' => 1, 'local_name' => 'identifier']);
        $this->connection->insert('property', ['id' => 11, 'vocabulary_id' => 1, 'local_name' => 'relation']);

        $this->resource(100, self::ITEM, ['iwac-article-0000123']);
        // An index record: a Wikidata id first, then its accession number.
        $this->resource(101, self::ITEM, ['Q12345', 'https://orcid.org/0000-0001', 'iwac-index-0000055']);
        $this->resource(102, self::ITEM, ['iwac-article-0000777']); // the duplicate's owner…
        $this->resource(103, self::ITEM, ['iwac-article-0000777']); // …and its second carrier
        $this->resource(104, self::ITEM, ['IWAC-ARTICLE-0000999']); // not the stored form
        $this->resource(105, self::ITEM, []);
        $this->resource(106, self::ITEM, ['iwac-article-0000106'], valuePublic: false);
        $this->resource(107, self::ITEM, ['iwac-collection-0000099']); // a collection id on an item
        $this->resource(108, self::ITEM, [], public: false);
        $this->resource(200, self::SET, ['iwac-collection-0000012']);
        $this->resource(201, self::SET, []);
        // Item 100 links item 101 and is in set 200.
        $this->connection->insert('value', ['resource_id' => 100, 'property_id' => 11, 'value_resource_id' => 101, 'is_public' => 1]);
        $this->connection->insert('item_item_set', ['item_id' => 100, 'item_set_id' => 200]);

        $this->queries = new DebugStack();
        $this->connection->getConfiguration()->setSQLLogger($this->queries);
    }

    public function testBothDirections(): void
    {
        $lookup = new IdentifierLookup($this->connection);
        self::assertSame('iwac-article-0000123', $lookup->identifierFor(IwacIdentifier::ITEMS, 100));
        self::assertSame(100, $lookup->idFor(IwacIdentifier::ITEMS, 'iwac-article-0000123'));
        self::assertSame('iwac-collection-0000012', $lookup->identifierFor(IwacIdentifier::ITEM_SETS, 200));
        self::assertSame(200, $lookup->idFor(IwacIdentifier::ITEM_SETS, 'iwac-collection-0000012'));
    }

    public function testTheIwacValueIsChosenNotTheFirstIdentifier(): void
    {
        $lookup = new IdentifierLookup($this->connection);
        self::assertSame('iwac-index-0000055', $lookup->identifierFor(IwacIdentifier::ITEMS, 101));
        self::assertNull($lookup->idFor(IwacIdentifier::ITEMS, 'Q12345'));
    }

    public function testASharedIdentifierBelongsToTheLowestIdOnly(): void
    {
        $lookup = new IdentifierLookup($this->connection);
        self::assertSame(102, $lookup->idFor(IwacIdentifier::ITEMS, 'iwac-article-0000777'));
        self::assertSame('iwac-article-0000777', $lookup->identifierFor(IwacIdentifier::ITEMS, 102));
        self::assertNull($lookup->identifierFor(IwacIdentifier::ITEMS, 103), 'the second carrier keeps its numeric URL');
    }

    public function testWhatIsNotAStrictPublicIdentifierOfTheRightKindIsNone(): void
    {
        $lookup = new IdentifierLookup($this->connection);
        self::assertNull($lookup->identifierFor(IwacIdentifier::ITEMS, 104), 'stored in uppercase');
        self::assertNull($lookup->idFor(IwacIdentifier::ITEMS, 'IWAC-ARTICLE-0000999'), 'callers pass lowercase');
        self::assertNull($lookup->identifierFor(IwacIdentifier::ITEMS, 105));
        self::assertNull($lookup->identifierFor(IwacIdentifier::ITEMS, 106), 'a private value never reaches a URL');
        self::assertNull($lookup->idFor(IwacIdentifier::ITEMS, 'iwac-article-0000106'));
        self::assertNull($lookup->identifierFor(IwacIdentifier::ITEMS, 107));
        self::assertNull($lookup->idFor(IwacIdentifier::ITEM_SETS, 'iwac-collection-0000099'), 'that value is on an item');
        self::assertNull($lookup->idFor(IwacIdentifier::ITEMS, 'iwac-collection-0000012'));
        self::assertNull($lookup->identifierFor(IwacIdentifier::ITEM_SETS, 100), 'item 100 is no item set');
        self::assertNull($lookup->identifierFor(IwacIdentifier::ITEMS, 999999));
    }

    public function testAPageOfRecordsCostsTwoQueriesAndRepeatsCostNone(): void
    {
        $lookup = new IdentifierLookup($this->connection);
        $lookup->prefetch(IwacIdentifier::ITEMS, [100, 101, 102, 103, 104, 105]);
        $afterPrefetch = count($this->queries->queries);

        foreach ([100, 101, 102, 103, 104, 105] as $id) {
            $lookup->identifierFor(IwacIdentifier::ITEMS, $id);
        }
        $lookup->idFor(IwacIdentifier::ITEMS, 'iwac-article-0000123');
        self::assertSame($afterPrefetch, count($this->queries->queries), 'answered from the memo');
        self::assertLessThanOrEqual(3, $afterPrefetch, 'property id, values, owners');
    }

    public function testAnItemPagePrefetchesItsLinksAndItemSets(): void
    {
        $lookup = new IdentifierLookup($this->connection);
        $lookup->prefetchItemPage(100);
        $after = count($this->queries->queries);

        self::assertSame('iwac-article-0000123', $lookup->identifierFor(IwacIdentifier::ITEMS, 100));
        self::assertSame('iwac-index-0000055', $lookup->identifierFor(IwacIdentifier::ITEMS, 101));
        self::assertSame('iwac-collection-0000012', $lookup->identifierFor(IwacIdentifier::ITEM_SETS, 200));
        self::assertSame($after, count($this->queries->queries));
    }

    public function testForgetDropsAMemoisedAnswer(): void
    {
        $lookup = new IdentifierLookup($this->connection);
        self::assertNull($lookup->identifierFor(IwacIdentifier::ITEMS, 105));
        $this->connection->insert('value', ['resource_id' => 105, 'property_id' => 10, 'value' => 'iwac-article-0000105', 'is_public' => 1]);
        self::assertNull($lookup->identifierFor(IwacIdentifier::ITEMS, 105), 'memoised for the request');

        $lookup->forget(IwacIdentifier::ITEMS, 105);
        self::assertSame('iwac-article-0000105', $lookup->identifierFor(IwacIdentifier::ITEMS, 105));
    }

    public function testTheDashboardReport(): void
    {
        $lookup = new IdentifierLookup($this->connection);
        self::assertSame(
            ['iwac-article-0000777' => [['id' => 102, 'type' => 'items'], ['id' => 103, 'type' => 'items']]],
            $lookup->sharedIdentifiers()
        );
        // 104 (uppercase counts as present for LIKE, as MySQL's collation does),
        // 105, and 106 (its only value is private); 108 is private itself.
        $missing = $lookup->publicWithoutIdentifier();
        self::assertSame(['items' => 2, 'item_sets' => 1], $missing);
    }

    /** A clash is between records: values are not what is counted. */
    public function testOnlyAnIdentifierOnTwoRecordsIsShared(): void
    {
        $this->connection->executeStatement('DELETE FROM value');
        $this->resource(300, self::ITEM, ['iwac-article-0000300']);
        $this->resource(301, self::ITEM, ['iwac-article-0000300']);
        // One record holding its identifier twice clashes with nothing…
        $this->resource(302, self::ITEM, ['iwac-article-0000302', 'iwac-article-0000302']);
        // …and is still listed once when another record does hold it.
        $this->resource(303, self::ITEM, ['iwac-article-0000303', 'iwac-article-0000303']);
        $this->resource(304, self::ITEM, ['iwac-article-0000303'], valuePublic: false);
        // Shared, but not IWAC identifiers of this property.
        $this->resource(305, self::ITEM, ['Q42']);
        $this->resource(306, self::ITEM, ['Q42']);
        $this->connection->insert('value', ['resource_id' => 305, 'property_id' => 11, 'value' => 'iwac-article-0000302', 'is_public' => 1]);

        self::assertSame(
            [
                'iwac-article-0000300' => [['id' => 300, 'type' => 'items'], ['id' => 301, 'type' => 'items']],
                'iwac-article-0000303' => [['id' => 303, 'type' => 'items'], ['id' => 304, 'type' => 'items']],
            ],
            (new IdentifierLookup($this->connection))->sharedIdentifiers()
        );
    }

    /**
     * SQLite answers either form at once, so only the SQL can show this:
     * MySQL re-runs a grouped subquery inside IN (…) for every row outside
     * it, and the dashboard never finished loading.
     */
    public function testTheDashboardReportGroupsTheIdentifiersOnce(): void
    {
        $lookup = new IdentifierLookup($this->connection);
        $lookup->sharedIdentifiers();
        $lookup->publicWithoutIdentifier();

        $sql = implode("\n", array_column($this->queries->queries, 'sql'));
        self::assertStringContainsString('HAVING COUNT(DISTINCT', $sql);
        self::assertDoesNotMatchRegularExpression('/\bIN\s*\(\s*SELECT\b/i', $sql);
    }

    public function testADatabaseWithoutDctermsAnswersNothing(): void
    {
        $this->connection->executeStatement('DELETE FROM property');
        $lookup = new IdentifierLookup($this->connection);
        self::assertNull($lookup->identifierFor(IwacIdentifier::ITEMS, 100));
        self::assertNull($lookup->idFor(IwacIdentifier::ITEMS, 'iwac-article-0000123'));
        self::assertSame([], $lookup->sharedIdentifiers());
    }

    /** @param string[] $identifiers */
    private function resource(int $id, string $type, array $identifiers, bool $public = true, bool $valuePublic = true): void
    {
        $this->connection->insert('resource', ['id' => $id, 'resource_type' => $type, 'is_public' => $public ? 1 : 0]);
        foreach ($identifiers as $identifier) {
            $this->connection->insert('value', [
                'resource_id' => $id, 'property_id' => 10, 'value' => $identifier, 'is_public' => $valuePublic ? 1 : 0,
            ]);
        }
    }
}
