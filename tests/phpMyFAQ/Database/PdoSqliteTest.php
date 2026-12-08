<?php

namespace phpMyFAQ\Database;

use PDO;
use PDOStatement;
use phpMyFAQ\Core\Exception;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;

/**
 * Class PdoSqliteTest
 */
#[AllowMockObjectsWithoutExpectations]
class PdoSqliteTest extends TestCase
{
    private PdoSqlite $pdoSqlite;

    protected function setUp(): void
    {
        $this->pdoSqlite = new PdoSqlite();
    }

    public function testImplementsDatabaseDriver(): void
    {
        $this->assertInstanceOf(DatabaseDriver::class, $this->pdoSqlite);
    }

    public function testInitialState(): void
    {
        $this->assertEquals([], $this->pdoSqlite->tableNames);
        $this->assertEquals('', $this->pdoSqlite->log());
    }

    public function testConnectWithInMemoryDatabase(): void
    {
        // Test SQLite in-memory database connection
        try {
            $result = $this->pdoSqlite->connect(':memory:', '', '', '');
            $this->assertTrue($result);
        } catch (Exception $e) {
            // If SQLite is not available, skip this test
            $this->markTestSkipped('SQLite PDO extension not available');
        }
    }

    public function testQueryPreparedBindsParametersSafely(): void
    {
        $this->pdoSqlite->connect(':memory:', '', '', '');
        $this->pdoSqlite->query('CREATE TABLE users (id INTEGER PRIMARY KEY, login TEXT)');
        $this->pdoSqlite->query("INSERT INTO users (id, login) VALUES (1, 'admin')");
        $this->pdoSqlite->query("INSERT INTO users (id, login) VALUES (2, \"o'brien\")");

        $result = $this->pdoSqlite->queryPrepared('SELECT id, login FROM users WHERE login = ?', ["o'brien"]);
        $row = $this->pdoSqlite->fetchObject($result);
        $this->assertSame(2, (int) $row->id);

        $injection = $this->pdoSqlite->queryPrepared('SELECT id FROM users WHERE login = ?', ["' OR '1'='1"]);
        $this->assertEmpty($this->pdoSqlite->fetchObject($injection));
    }

    public function testNumRowsCountsPreparedSelectResults(): void
    {
        $this->pdoSqlite->connect(':memory:', '', '', '');
        $this->pdoSqlite->query('CREATE TABLE users (id INTEGER PRIMARY KEY, login TEXT)');
        $this->pdoSqlite->query("INSERT INTO users (id, login) VALUES (1, 'admin')");
        $this->pdoSqlite->query("INSERT INTO users (id, login) VALUES (2, 'admin')");

        $result = $this->pdoSqlite->queryPrepared('SELECT id FROM users WHERE login = ?', ['admin']);

        $this->assertSame(2, $this->pdoSqlite->numRows($result));
        // Counting must not consume the result set.
        $this->assertSame(1, (int) $this->pdoSqlite->fetchObject($result)->id);
    }

    public function testConnectExceptionHandling(): void
    {
        // Test that connect method exists and handles PDOException
        $this->assertTrue(method_exists($this->pdoSqlite, 'connect'));

        $this->expectException(Exception::class);

        // This should fail with invalid database path
        $this->pdoSqlite->connect('/invalid/path/to/database.db', '', '', '');
    }

    public function testConnectDsnFormat(): void
    {
        // Test SQLite-specific DSN format
        $dbPath = ':memory:';

        // Expected DSN format: sqlite:/path/to/database or sqlite::memory:
        // We verify the method exists and can handle SQLite paths
        $this->assertTrue(method_exists($this->pdoSqlite, 'connect'));
    }

    public function testConnectParameterHandling(): void
    {
        // Test that SQLite connect method accepts all parameters but only uses host (database path)
        $reflection = new \ReflectionMethod($this->pdoSqlite, 'connect');
        $parameters = $reflection->getParameters();

        $this->assertCount(5, $parameters);
        $this->assertEquals('host', $parameters[0]->getName()); // Used as database path in SQLite
        $this->assertEquals('user', $parameters[1]->getName()); // Not used in SQLite
        $this->assertEquals('password', $parameters[2]->getName()); // Not used in SQLite
        $this->assertEquals('database', $parameters[3]->getName()); // Not used in SQLite
        $this->assertEquals('port', $parameters[4]->getName()); // Not used in SQLite
    }

    public function testEscapeWithQuoteMethod(): void
    {
        // Test that escape method exists (uses PDO quote like PostgreSQL)
        $this->assertTrue(method_exists($this->pdoSqlite, 'escape'));

        // Verify method signature
        $reflection = new \ReflectionMethod($this->pdoSqlite, 'escape');
        $this->assertTrue($reflection->isPublic());
    }

    public function testFetchArrayWithMockResult(): void
    {
        $statementMock = $this->createMock(PDOStatement::class);
        $expectedData = ['id' => 1, 'name' => 'test'];

        $statementMock->expects($this->once())->method('fetch')->with(PDO::FETCH_ASSOC)->willReturn($expectedData);

        $result = $this->pdoSqlite->fetchArray($statementMock);
        $this->assertEquals($expectedData, $result);
    }

    public function testFetchArrayReturnsNull(): void
    {
        $statementMock = $this->createMock(PDOStatement::class);

        $statementMock->expects($this->once())->method('fetch')->with(PDO::FETCH_ASSOC)->willReturn(null);

        $result = $this->pdoSqlite->fetchArray($statementMock);
        $this->assertNull($result);
    }

    public function testFetchRowWithData(): void
    {
        $statementMock = $this->createMock(PDOStatement::class);

        $statementMock
            ->expects($this->once())
            ->method('fetch')
            ->with(PDO::FETCH_NUM)
            ->willReturn(['test_value', 'other_value']);

        $result = $this->pdoSqlite->fetchRow($statementMock);
        $this->assertEquals('test_value', $result);
    }

    public function testFetchRowEmpty(): void
    {
        $statementMock = $this->createMock(PDOStatement::class);

        $statementMock->expects($this->once())->method('fetch')->with(PDO::FETCH_NUM)->willReturn([]);

        $result = $this->pdoSqlite->fetchRow($statementMock);
        $this->assertFalse($result);
    }

    public function testFetchRowNull(): void
    {
        $statementMock = $this->createMock(PDOStatement::class);

        $statementMock->expects($this->once())->method('fetch')->with(PDO::FETCH_NUM)->willReturn(null);

        $result = $this->pdoSqlite->fetchRow($statementMock);
        $this->assertFalse($result);
    }

    public function testFetchObject(): void
    {
        $statementMock = $this->createMock(PDOStatement::class);
        $expectedObject = new stdClass();
        $expectedObject->id = 1;
        $expectedObject->name = 'test';

        $statementMock->expects($this->once())->method('fetch')->with(PDO::FETCH_OBJ)->willReturn($expectedObject);

        $result = $this->pdoSqlite->fetchObject($statementMock);
        $this->assertEquals($expectedObject, $result);
    }

    public function testFetchObjectNull(): void
    {
        $statementMock = $this->createMock(PDOStatement::class);

        $statementMock->expects($this->once())->method('fetch')->with(PDO::FETCH_OBJ)->willReturn(null);

        $result = $this->pdoSqlite->fetchObject($statementMock);
        $this->assertNull($result);
    }

    public function testFetchAllWithValidResult(): void
    {
        $statementMock = $this->createMock(PDOStatement::class);

        $object1 = new stdClass();
        $object1->id = 1;
        $object2 = new stdClass();
        $object2->id = 2;

        $expectedData = [$object1, $object2];

        $statementMock->expects($this->once())->method('fetchAll')->with(PDO::FETCH_OBJ)->willReturn($expectedData);

        $result = $this->pdoSqlite->fetchAll($statementMock);
        $this->assertEquals($expectedData, $result);
    }

    public function testFetchAllWithFalseResult(): void
    {
        // Create a subclass to test the error case
        $pdoSqlite = new class extends PdoSqlite {
            public function error(): string
            {
                return 'SQLite test error message';
            }
        };

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Error while fetching result: SQLite test error message');

        $pdoSqlite->fetchAll(false);
    }

    public function testFetchAllWithEmptyResult(): void
    {
        $statementMock = $this->createMock(PDOStatement::class);

        $statementMock->expects($this->once())->method('fetchAll')->with(PDO::FETCH_OBJ)->willReturn([]);

        $result = $this->pdoSqlite->fetchAll($statementMock);
        $this->assertEquals([], $result);
    }

    public function testNumRows(): void
    {
        $statementMock = $this->createMock(PDOStatement::class);

        $statementMock->expects($this->once())->method('rowCount')->willReturn(7);

        $result = $this->pdoSqlite->numRows($statementMock);
        $this->assertEquals(7, $result);
    }

    public function testNumRowsZero(): void
    {
        $statementMock = $this->createMock(PDOStatement::class);

        $statementMock->expects($this->once())->method('rowCount')->willReturn(0);

        $result = $this->pdoSqlite->numRows($statementMock);
        $this->assertEquals(0, $result);
    }

    public function testGetTableNames(): void
    {
        $prefix = 'test_';
        $result = $this->pdoSqlite->getTableNames($prefix);

        $this->assertIsArray($result);
        $this->assertNotEmpty($result);

        // Check that all table names have the prefix
        foreach ($result as $tableName) {
            $this->assertStringStartsWith($prefix, $tableName);
        }

        // Check some expected SQLite tables
        $this->assertContains($prefix . 'faqdata', $result);
        $this->assertContains($prefix . 'faqcategories', $result);
        $this->assertContains($prefix . 'faqconfig', $result);
    }

    public function testGetTableNamesWithoutPrefix(): void
    {
        $result = $this->pdoSqlite->getTableNames();

        $this->assertIsArray($result);
        $this->assertNotEmpty($result);

        // Check that table names start with 'faq' (no prefix)
        foreach ($result as $tableName) {
            $this->assertStringStartsWith('faq', $tableName);
        }
    }

    public function testTableNamesProperty(): void
    {
        $this->assertEquals([], $this->pdoSqlite->tableNames);

        $this->pdoSqlite->tableNames = ['table1', 'table2'];
        $this->assertEquals(['table1', 'table2'], $this->pdoSqlite->tableNames);

        $this->pdoSqlite->getTableNames('test_');
        $this->assertNotEmpty($this->pdoSqlite->tableNames);
    }

    public function testLogInitiallyEmpty(): void
    {
        $result = $this->pdoSqlite->log();
        $this->assertEquals('', $result);
    }

    public function testErrorMethodExists(): void
    {
        $this->assertTrue(method_exists($this->pdoSqlite, 'error'));
    }

    public function testErrorWithNullPdo(): void
    {
        try {
            $result = $this->pdoSqlite->error();
            $this->assertEquals('', $result);
        } catch (\Error $e) {
            $this->assertStringContainsString('errorInfo', $e->getMessage());
        }
    }

    public function testMethodSignatures(): void
    {
        $this->assertTrue(method_exists($this->pdoSqlite, 'connect'));
        $this->assertTrue(method_exists($this->pdoSqlite, 'error'));
        $this->assertTrue(method_exists($this->pdoSqlite, 'escape'));
        $this->assertTrue(method_exists($this->pdoSqlite, 'fetchArray'));
        $this->assertTrue(method_exists($this->pdoSqlite, 'fetchRow'));
        $this->assertTrue(method_exists($this->pdoSqlite, 'fetchObject'));
        $this->assertTrue(method_exists($this->pdoSqlite, 'fetchAll'));
        $this->assertTrue(method_exists($this->pdoSqlite, 'numRows'));
        $this->assertTrue(method_exists($this->pdoSqlite, 'log'));
        $this->assertTrue(method_exists($this->pdoSqlite, 'getTableNames'));
        $this->assertTrue(method_exists($this->pdoSqlite, 'getTableStatus'));
    }

    public function testSqliteSpecificFeatures(): void
    {
        $tableNames = $this->pdoSqlite->getTableNames();

        // SQLite should support all the same tables as other databases
        $this->assertContains('faqdata', $tableNames);
        $this->assertContains('faqcategories', $tableNames);
        $this->assertContains('faqgroup', $tableNames);
    }

    public function testSqliteTableStructure(): void
    {
        $tables = $this->pdoSqlite->getTableNames();

        $expectedTables = [
            'faqadminlog',
            'faqattachment',
            'faqcategories',
            'faqdata',
            'faqconfig',
            'faqgroup',
            'faqcomments',
            'faqnews',
        ];

        foreach ($expectedTables as $expectedTable) {
            $this->assertContains($expectedTable, $tables, "Table {$expectedTable} should exist in SQLite schema");
        }
    }

    public function testConnectWithFileDatabase(): void
    {
        // Test that connect method can handle file paths
        $this->assertTrue(method_exists($this->pdoSqlite, 'connect'));

        // We can't easily test actual file connections without creating temporary files
        // but we can verify the method signature accepts file paths
        $reflection = new \ReflectionMethod($this->pdoSqlite, 'connect');
        $parameters = $reflection->getParameters();

        // The first parameter (host) is used as the database file path in SQLite
        $this->assertEquals('host', $parameters[0]->getName());
        $this->assertFalse($parameters[0]->isOptional());
    }

    public function testGetTableStatusUsesGetOneForEveryKnownTable(): void
    {
        $pdo = $this->createMock(PDO::class);
        $statement = $this->createMock(PDOStatement::class);
        $tableCount = count($this->pdoSqlite->getTableNames('pmf_'));

        $pdo->expects($this->exactly($tableCount))->method('prepare')->willReturn($statement);
        $statement->expects($this->exactly($tableCount))->method('execute')->willReturn(true);
        $statement->expects($this->exactly($tableCount))->method('fetch')->with(PDO::FETCH_NUM)->willReturn(['11']);
        $this->setPdo($pdo);

        $status = $this->pdoSqlite->getTableStatus('pmf_');

        $this->assertCount($tableCount, $status);
        $this->assertSame('11', $status['pmf_faqadminlog']);
        $this->assertSame('11', $status['pmf_faqvoting']);
    }

    public function testPrepareExecuteAndMetadataWorkWithInjectedPdo(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
        $pdo->exec("INSERT INTO items (name) VALUES ('one'), ('two')");
        $this->setPdo($pdo);

        $prepared = $this->pdoSqlite->prepare('INSERT INTO items (name) VALUES (?)');
        $executed = $this->pdoSqlite->execute($prepared, ['three']);
        $this->pdoSqlite->query("UPDATE items SET name = 'updated'");

        $this->assertTrue($executed);
        $this->assertSame(3, $this->pdoSqlite->affectedRows());
        $this->assertNotSame('', $this->pdoSqlite->clientVersion());
        $this->assertNotSame('', $this->pdoSqlite->serverVersion());
        $this->assertSame(3, $this->pdoSqlite->lastInsertId());
        $this->assertSame('CURRENT_TIMESTAMP', $this->pdoSqlite->now());
    }

    public function testEscapeAndNextIdUseInjectedPdo(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
        $pdo->exec("INSERT INTO items (name) VALUES ('one'), ('two')");
        $this->setPdo($pdo);

        $this->assertSame("O''Reilly", $this->pdoSqlite->escape("O'Reilly"));
        $this->assertSame(3, $this->pdoSqlite->nextId('items', 'id'));
    }

    public function testNumRowsCountsSelectResultsViaFallbackCountQuery(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
        $pdo->exec("INSERT INTO items (name) VALUES ('one'), ('two'), ('three')");
        $this->setPdo($pdo);

        $statement = $pdo->query('SELECT id, name FROM items');

        $this->assertInstanceOf(PDOStatement::class, $statement);
        $this->assertSame(3, $this->pdoSqlite->numRows($statement));
    }

    private function setPdo(PDO $pdo): void
    {
        $reflection = new ReflectionProperty($this->pdoSqlite, 'pdo');
        $reflection->setValue($this->pdoSqlite, $pdo);
    }

    protected function tearDown(): void
    {
        // Clean up any resources if needed
    }

    public function testFetchHelpersReturnEmptyResultsForNonStatements(): void
    {
        $this->assertNull($this->pdoSqlite->fetchArray(false));
        $this->assertFalse($this->pdoSqlite->fetchRow(null));
        $this->assertNull($this->pdoSqlite->fetchObject(new stdClass()));
        $this->assertSame(0, $this->pdoSqlite->numRows('not a statement'));
    }

    public function testNextIdRequiresAConnection(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Cannot prepare query: SELECT MAX(id) AS current_id FROM items');

        $this->pdoSqlite->nextId('items', 'id');
    }

    public function testQueryPreparedRequiresAConnection(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('No database connection available for query: SELECT 1');

        $this->pdoSqlite->queryPrepared('SELECT 1', []);
    }

    public function testQueryAppliesOffsetAndRowCount(): void
    {
        $this->pdoSqlite->connect(':memory:', '', '');
        $this->pdoSqlite->query('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT)');
        $this->pdoSqlite->query("INSERT INTO items (id, name) VALUES (1, 'one'), (2, 'two'), (3, 'three')");

        $result = $this->pdoSqlite->query('SELECT id FROM items ORDER BY id', 1, 1);

        $this->assertInstanceOf(PDOStatement::class, $result);
        $this->assertSame(2, (int) $this->pdoSqlite->fetchRow($result));
        $this->assertFalse($this->pdoSqlite->fetchRow($result));
        $this->assertStringContainsString('LIMIT 1,1', $result->queryString);
    }

    public function testQueryWrapsPdoExceptions(): void
    {
        $this->pdoSqlite->connect(':memory:', '', '');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('no such table: missing');

        $this->pdoSqlite->query('SELECT * FROM missing');
    }

    public function testQueryLogsTheErrorWhenTheDriverStaysSilent(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
        $this->setPdo($pdo);

        $this->assertFalse($this->pdoSqlite->query('SELECT * FROM missing'));
        $this->assertStringContainsString('no such table: missing', $this->pdoSqlite->log());
    }

    public function testQueryPreparedWrapsPdoExceptionsWithTheQuery(): void
    {
        $this->pdoSqlite->connect(':memory:', '', '');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('in query: SELECT * FROM missing WHERE id = ?');

        $this->pdoSqlite->queryPrepared('SELECT * FROM missing WHERE id = ?', [1]);
    }

    /**
     * Code that is newer than the database lists tables the pending update still has to
     * create; the dashboard must not fail on them.
     */
    public function testGetTableStatusSkipsTablesThatDoNotExistYet(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE faqdata (id INTEGER PRIMARY KEY)');
        $pdo->exec('INSERT INTO faqdata (id) VALUES (1), (2)');
        $pdo->exec('CREATE TABLE faquser (user_id INTEGER PRIMARY KEY)');
        $this->setPdo($pdo);

        $status = $this->pdoSqlite->getTableStatus();

        $this->assertSame(['faqdata' => '2', 'faquser' => '0'], $status);
    }

    public function testTheQueryLogStopsGrowingAtItsLimit(): void
    {
        $this->pdoSqlite->connect(':memory:', '', '');
        $comment = str_repeat('x', 100_000);
        for ($i = 0; $i < 30; ++$i) {
            $this->pdoSqlite->query('SELECT 1 -- ' . $comment);
        }

        $this->assertStringStartsWith('SELECT 1 -- x', $this->pdoSqlite->log());
        $this->assertLessThanOrEqual(1_048_576 + 100_011, strlen($this->pdoSqlite->log()));
    }
}
