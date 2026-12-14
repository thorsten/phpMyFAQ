<?php

declare(strict_types=1);

namespace phpMyFAQ\Setup\Migration\Operations;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(ScopeRenameOperation::class)]
#[UsesNamespace('phpMyFAQ')]
final class ScopeRenameOperationTest extends TestCase
{
    private Configuration $configuration;

    private string $databaseFile;

    protected function setUp(): void
    {
        parent::setUp();

        Database::factory('pdo_sqlite');
        Database::setTablePrefix('');

        $this->databaseFile = tempnam(sys_get_temp_dir(), 'pmf-scope-rename-');
        self::assertNotFalse($this->databaseFile);

        $dbHandle = new Sqlite3();
        $dbHandle->connect($this->databaseFile, '', '');
        $dbHandle->query('CREATE TABLE faqconfig (config_name VARCHAR(255) PRIMARY KEY, config_value TEXT)');

        $this->configuration = new Configuration($dbHandle);
    }

    protected function tearDown(): void
    {
        $this->configuration->getDb()->close();

        parent::tearDown();

        @unlink($this->databaseFile);
    }

    public function testTheTypeIsScopeRename(): void
    {
        $operation = new ScopeRenameOperation($this->configuration, 'news.read', 'page.read');

        $this->assertSame('scope_rename', $operation->getType());
        $this->assertStringContainsString('news.read', $operation->getDescription());
        $this->assertSame('page.read', $operation->toArray()['newScope']);
        $this->assertSame('news.read', $operation->toArray()['oldScope']);
    }

    public function testTheScopeIsRenamedInsideTheStoredList(): void
    {
        $this->createKeyTable();
        $this->key(1, ['faq.read', 'news.read']);

        $this->assertTrue($this->rename());

        $this->assertSame('["faq.read","page.read"]', $this->scopesOfKey(1));
    }

    public function testAKeyThatAlreadyHoldsTheNewScopeDoesNotGetItTwice(): void
    {
        $this->createKeyTable();
        $this->key(1, ['news.read', 'page.read']);

        $this->assertTrue($this->rename());

        $this->assertSame('["page.read"]', $this->scopesOfKey(1));
    }

    public function testASimilarlyNamedScopeIsNotTouched(): void
    {
        $this->createKeyTable();
        $this->key(1, ['news.reader', 'faq.read']);

        $this->assertTrue($this->rename());

        $this->assertSame('["news.reader","faq.read"]', $this->scopesOfKey(1));
    }

    public function testAKeyWithoutScopesAndAnUnreadableListAreLeftAlone(): void
    {
        $this->createKeyTable();
        $this->key(1, []);
        $this->configuration->getDb()->query("INSERT INTO faqapi_keys (id, scopes) VALUES (2, 'not json')");
        $this->configuration->getDb()->query('INSERT INTO faqapi_keys (id, scopes) VALUES (3, NULL)');

        $this->assertTrue($this->rename());

        $this->assertSame('[]', $this->scopesOfKey(1));
        $this->assertSame('not json', $this->scopesOfKey(2));
        $this->assertNull($this->scopesOfKey(3));
    }

    public function testTheOAuthScopeRowIsRenamed(): void
    {
        $this->createScopeTable();
        $this->oauthScope('news.read', 'Read news');

        $this->assertTrue($this->rename());

        $this->assertSame(['page.read'], $this->oauthScopes());
    }

    public function testAnOAuthScopeRowIsDroppedWhenTheNewNameAlreadyExists(): void
    {
        $this->createScopeTable();
        $this->oauthScope('news.read', 'Read news');
        $this->oauthScope('page.read', 'Read pages');

        $this->assertTrue($this->rename());

        $this->assertSame(['page.read'], $this->oauthScopes());
    }

    public function testMissingTablesAreNotAnError(): void
    {
        $this->assertTrue($this->rename());
    }

    private function rename(): bool
    {
        return new ScopeRenameOperation($this->configuration, 'news.read', 'page.read')->execute();
    }

    private function createKeyTable(): void
    {
        $this->configuration
            ->getDb()
            ->query('CREATE TABLE faqapi_keys (id INTEGER NOT NULL, scopes TEXT NULL, PRIMARY KEY (id))');
    }

    private function createScopeTable(): void
    {
        $this->configuration
            ->getDb()
            ->query('CREATE TABLE faqoauth_scopes (scope_id VARCHAR(80) PRIMARY KEY, description TEXT)');
    }

    /**
     * Stored the way ApiKeyController stores it: json_encode() of the list.
     *
     * @param list<string> $scopes
     */
    private function key(int $id, array $scopes): void
    {
        $db = $this->configuration->getDb();
        $db->query(sprintf(
            'INSERT INTO faqapi_keys (id, scopes) VALUES (%d, \'%s\')',
            $id,
            $db->escape((string) json_encode($scopes)),
        ));
    }

    private function scopesOfKey(int $id): ?string
    {
        $db = $this->configuration->getDb();
        $row = $db->fetchObject($db->query(sprintf('SELECT scopes FROM faqapi_keys WHERE id = %d', $id)));
        self::assertInstanceOf(\stdClass::class, $row);

        return $row->scopes === null ? null : (string) $row->scopes;
    }

    private function oauthScope(string $scopeId, string $description): void
    {
        $this->configuration
            ->getDb()
            ->query(sprintf(
                "INSERT INTO faqoauth_scopes (scope_id, description) VALUES ('%s', '%s')",
                $scopeId,
                $description,
            ));
    }

    /**
     * @return list<string>
     */
    private function oauthScopes(): array
    {
        $db = $this->configuration->getDb();

        return array_map(
            static fn(\stdClass $row): string => (string) $row->scope_id,
            $db->fetchAll($db->query('SELECT scope_id FROM faqoauth_scopes ORDER BY scope_id')) ?? [],
        );
    }
}
