<?php

namespace phpMyFAQ\Scheduler;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database\DatabaseDriver;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(TaskRunRepository::class)]
#[UsesNamespace('phpMyFAQ')]
class TaskRunRepositoryTest extends TestCase
{
    use TestDatabaseTrait;

    private TaskRunRepository $repository;

    private Configuration $configuration;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configuration = $this->createTestConfiguration();
        $this->configuration->getDb()->query('DELETE FROM faqscheduler_tasks');
        $this->repository = new TaskRunRepository($this->configuration);
    }

    public function testATaskThatNeverRanHasNoLastRun(): void
    {
        $this->assertNull($this->repository->lastRunAt('backup'));
    }

    public function testRecordStoresAndOverwritesTheLastRun(): void
    {
        $this->repository->record('backup', 1_800_000_000, 'ok');
        $this->repository->record('backup', 1_800_003_600, 'failed');

        $this->assertSame(1_800_003_600, $this->repository->lastRunAt('backup'));
        $this->assertSame(
            ['backup' => ['lastRunAt' => 1_800_003_600, 'lastStatus' => 'failed']],
            $this->repository->all(),
        );
    }

    public function testNamesAreEscaped(): void
    {
        $this->repository->record("o'brien", 1_800_000_000, 'ok');

        $this->assertSame(1_800_000_000, $this->repository->lastRunAt("o'brien"));
    }

    public function testTheRunTimeIsStoredAsAUnixTime(): void
    {
        $this->repository->record('backup', 1_800_000_000, 'ok');

        $db = $this->configuration->getDb();
        $row = $db->fetchArray($db->query(
            "SELECT last_run_at, typeof(last_run_at) AS cell_type FROM faqscheduler_tasks WHERE name = 'backup'",
        ));

        $this->assertSame('integer', $row['cell_type'] ?? null);
        $this->assertSame(1_800_000_000, (int) $row['last_run_at']);
    }

    /**
     * @return array<string, array{mixed, ?int}>
     */
    public static function driverCells(): array
    {
        return [
            'integer' => [1_800_000_000, 1_800_000_000],
            'numeric string' => ['1800000000', 1_800_000_000],
            'null' => [null, null],
            'empty string' => ['', null],
        ];
    }

    #[DataProvider('driverCells')]
    public function testRunTimeCellsFromAllDriversAreReadAsIntegers(mixed $cell, ?int $expected): void
    {
        $db = $this->createStub(DatabaseDriver::class);
        $db->method('query')->willReturn(new \stdClass());
        $rows = [['name' => 'backup', 'last_run_at' => $cell, 'last_status' => 'ok'], null];
        $db->method('fetchArray')->willReturnCallback(static function () use (&$rows): array|false|null {
            return array_shift($rows);
        });

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($db);

        $result = new TaskRunRepository($configuration)->all();

        $this->assertSame($expected, $result['backup']['lastRunAt']);
    }

    public function testWritesUseIntegerLiterals(): void
    {
        $queries = [];
        $db = $this->createStub(DatabaseDriver::class);
        $db->method('escape')->willReturnArgument(0);
        $db->method('query')->willReturnCallback(static function (string $query) use (&$queries): bool {
            $queries[] = $query;

            return true;
        });
        $db->method('affectedRows')->willReturn(0);

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($db);

        new TaskRunRepository($configuration)->record('backup', 1_800_000_000, 'ok');

        $this->assertStringContainsString('SET last_run_at = 1800000000,', $queries[0]);
        $this->assertStringContainsString("VALUES ('backup', 1800000000, 'ok')", $queries[1]);
    }

    public function testAFailedInsertThrowsWithTheDriverError(): void
    {
        $db = $this->createStub(DatabaseDriver::class);
        $db->method('escape')->willReturnArgument(0);
        $db->method('query')->willReturn(false);
        $db->method('error')->willReturn('disk full');

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($db);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to record the run of scheduler task "backup": disk full');

        new TaskRunRepository($configuration)->record('backup', 1_800_000_000, 'ok');
    }

    public function testAFailedReadThrowsWithTheDriverError(): void
    {
        $db = $this->createStub(DatabaseDriver::class);
        $db->method('query')->willReturn(false);
        $db->method('error')->willReturn('no such table');

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($db);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to read the scheduler task runs: no such table');

        new TaskRunRepository($configuration)->all();
    }
}
