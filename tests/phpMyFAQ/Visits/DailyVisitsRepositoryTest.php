<?php

declare(strict_types=1);

namespace phpMyFAQ\Visits;

use DateTimeImmutable;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Database\DatabaseDriver;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(DailyVisitsRepository::class)]
#[UsesNamespace('phpMyFAQ')]
final class DailyVisitsRepositoryTest extends TestCase
{
    use TestDatabaseTrait;

    private Sqlite3 $db;

    private DailyVisitsRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = $this->connectToTestDatabaseCopy(new Sqlite3());
        Database::setTablePrefix('');
        $this->db->query('DELETE FROM faqvisitsdaily');

        $this->repository = new DailyVisitsRepository(new Configuration($this->db));
    }

    public function testFirstVisitOfADayCreatesItsRow(): void
    {
        $this->assertTrue($this->repository->increment(new DateTimeImmutable('2026-12-07')));

        $this->assertSame(['2026-12-07' => 1], $this->storedVisits());
    }

    public function testFurtherVisitsOfADayAreAddedToItsRow(): void
    {
        $day = new DateTimeImmutable('2026-12-07 15:30:00');

        $this->assertTrue($this->repository->increment($day));
        $this->assertTrue($this->repository->increment($day));
        $this->assertTrue($this->repository->increment($day));

        $this->assertSame(['2026-12-07' => 3], $this->storedVisits());
    }

    public function testEveryDayHasItsOwnRow(): void
    {
        $this->repository->increment(new DateTimeImmutable('2026-12-07'));
        $this->repository->increment(new DateTimeImmutable('2026-12-08'));
        $this->repository->increment(new DateTimeImmutable('2026-12-08'));

        $this->assertSame(['2026-12-07' => 1, '2026-12-08' => 2], $this->storedVisits());
    }

    public function testTheTableHoldsNothingButTheDayAndItsVisits(): void
    {
        $this->repository->increment(new DateTimeImmutable('2026-12-07'));

        $row = $this->db->fetchArray($this->db->query('SELECT * FROM faqvisitsdaily'));

        $this->assertIsArray($row);
        $this->assertSame(['day', 'visits'], array_values(array_filter(array_keys($row), is_string(...))));
    }

    public function testCountTotalIsZeroWithoutVisits(): void
    {
        $this->assertSame(0, $this->repository->countTotal());
    }

    public function testCountTotalAddsUpAllDays(): void
    {
        $this->insertDay('2026-12-01', 4);
        $this->insertDay('2026-12-02', 6);
        $this->repository->increment(new DateTimeImmutable('2026-12-02'));

        $this->assertSame(11, $this->repository->countTotal());
    }

    public function testGetVisitsBetweenIncludesBothEndsInOrderAndNothingElse(): void
    {
        $this->insertDay('2026-12-05', 5);
        $this->insertDay('2026-12-03', 3);
        $this->insertDay('2026-12-01', 1);
        $this->insertDay('2026-12-06', 6);
        $this->insertDay('2026-11-30', 9);

        $visits = $this->repository->getVisitsBetween(
            new DateTimeImmutable('2026-12-01'),
            new DateTimeImmutable('2026-12-05 23:59:59'),
        );

        $this->assertSame(['2026-12-01' => 1, '2026-12-03' => 3, '2026-12-05' => 5], $visits);
    }

    public function testGetVisitsBetweenIsEmptyWithoutVisitsInTheRange(): void
    {
        $this->insertDay('2026-12-06', 6);

        $this->assertSame(
            [],
            $this->repository->getVisitsBetween(
                new DateTimeImmutable('2026-12-01'),
                new DateTimeImmutable('2026-12-05'),
            ),
        );
    }

    public function testDeleteAllRemovesEveryDay(): void
    {
        $this->insertDay('2026-12-05', 5);
        $this->insertDay('2026-12-06', 6);

        $this->assertTrue($this->repository->deleteAll());

        $this->assertSame([], $this->storedVisits());
        $this->assertSame(0, $this->repository->countTotal());
    }

    /**
     * Two requests see no row for today; the insert of the slower one fails on the primary key
     * and its visit has to land on the row the faster one created.
     */
    public function testAVisitThatLosesTheRaceForTheFirstRowIsCountedOnTheRowOfTheWinner(): void
    {
        $queries = [];
        $affectedRows = [0, 1];

        $driver = $this->createStub(DatabaseDriver::class);
        $driver
            ->method('query')
            ->willReturnCallback(static function (string $query) use (&$queries): bool {
                $queries[] = $query;

                return !str_starts_with($query, 'INSERT');
            });
        $driver
            ->method('affectedRows')
            ->willReturnCallback(static function () use (&$affectedRows): int {
                return array_shift($affectedRows) ?? 0;
            });

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($driver);

        $repository = new DailyVisitsRepository($configuration);

        $this->assertTrue($repository->increment(new DateTimeImmutable('2026-12-07')));
        $this->assertSame(
            [
                "UPDATE faqvisitsdaily SET visits = visits + 1 WHERE day = '2026-12-07'",
                "INSERT INTO faqvisitsdaily (day, visits) VALUES ('2026-12-07', 1)",
                "UPDATE faqvisitsdaily SET visits = visits + 1 WHERE day = '2026-12-07'",
            ],
            $queries,
        );
    }

    public function testIncrementFailsWhenTheVisitCanNeitherBeAddedNorInserted(): void
    {
        $driver = $this->createStub(DatabaseDriver::class);
        $driver->method('query')->willReturn(false);
        $driver->method('affectedRows')->willReturn(0);

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($driver);

        $repository = new DailyVisitsRepository($configuration);

        $this->assertFalse($repository->increment(new DateTimeImmutable('2026-12-07')));
        $this->assertSame(0, $repository->countTotal());
        $this->assertSame(
            [],
            $repository->getVisitsBetween(new DateTimeImmutable('2026-12-01'), new DateTimeImmutable('2026-12-07')),
        );
        $this->assertFalse($repository->deleteAll());
    }

    private function insertDay(string $day, int $visits): void
    {
        $this->db->query(sprintf("INSERT INTO faqvisitsdaily (day, visits) VALUES ('%s', %d)", $day, $visits));
    }

    /**
     * @return array<string, int>
     */
    private function storedVisits(): array
    {
        $visits = [];
        foreach ($this->db->fetchAll($this->db->query('SELECT day, visits FROM faqvisitsdaily ORDER BY day'))
            ?? [] as $row) {
            $visits[(string) $row->day] = (int) $row->visits;
        }

        return $visits;
    }
}
