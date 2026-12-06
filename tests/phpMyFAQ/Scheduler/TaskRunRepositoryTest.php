<?php

namespace phpMyFAQ\Scheduler;

use DateTime;
use DateTimeZone;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database\DatabaseDriver;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(TaskRunRepository::class)]
#[UsesNamespace('phpMyFAQ')]
class TaskRunRepositoryTest extends TestCase
{
    use TestDatabaseTrait;

    private TaskRunRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $configuration = $this->createTestConfiguration();
        $configuration->getDb()->query('DELETE FROM faqscheduler_tasks');
        $this->repository = new TaskRunRepository($configuration);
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

    /**
     * @return array<string, array{mixed, ?int}>
     */
    public static function driverCells(): array
    {
        return [
            'plain string' => ['2027-01-15 08:00:00', 1_800_000_000],
            'string with fractional seconds' => ['2027-01-15 08:00:00.123', 1_800_000_000],
            'DateTime cell (native sqlsrv)' => [new DateTime('2027-01-15 08:00:00', new DateTimeZone('UTC')), 1_800_000_000],
            'null' => [null, null],
            'empty string' => ['', null],
        ];
    }

    #[DataProvider('driverCells')]
    public function testTimestampCellsFromAllDriversAreNormalised(mixed $cell, ?int $expected): void
    {
        $db = $this->createStub(DatabaseDriver::class);
        $db->method('query')->willReturn(new \stdClass());
        $rows = [['name' => 'backup', 'last_run_at' => $cell, 'last_status' => 'ok'], null];
        $db->method('fetchArray')->willReturnCallback(static function () use (&$rows) {
            return array_shift($rows);
        });

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($db);

        $result = new TaskRunRepository($configuration)->all();

        $this->assertSame($expected, $result['backup']['lastRunAt']);
    }
}
