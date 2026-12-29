<?php

declare(strict_types=1);

namespace phpMyFAQ\Visits;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(DailyVisits::class)]
final class DailyVisitsTest extends TestCase
{
    private string $previousTimezone;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousTimezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Berlin');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->previousTimezone);

        parent::tearDown();
    }

    public function testCountVisitAddsTheVisitToTheLocalDayOfTheTimestamp(): void
    {
        $repository = $this->createMock(DailyVisitsRepositoryInterface::class);
        $repository
            ->expects($this->once())
            ->method('increment')
            ->with($this->callback(
                static fn(DateTimeImmutable $day): bool => (
                    $day->format('Y-m-d H:i:s e') === '2026-12-07 00:00:00 Europe/Berlin'
                ),
            ))
            ->willReturn(true);

        // 23:30 UTC on December 6th is already December 7th in Berlin
        $this->assertTrue(new DailyVisits($repository)->countVisit((int) strtotime('2026-12-06 23:30:00 UTC')));
    }

    public function testCountVisitReportsAVisitThatCouldNotBeStored(): void
    {
        $repository = $this->createStub(DailyVisitsRepositoryInterface::class);
        $repository->method('increment')->willReturn(false);

        $this->assertFalse(new DailyVisits($repository)->countVisit(1_700_000_000));
    }

    public function testGetVisitsForDaysEndsOnTheDayOfTheEndDateAndFillsDaysWithoutVisits(): void
    {
        $repository = $this->createMock(DailyVisitsRepositoryInterface::class);
        $repository
            ->expects($this->once())
            ->method('getVisitsBetween')
            ->with(
                $this->callback(static function (DateTimeImmutable $day): bool {
                    self::assertSame('2026-12-03 00:00:00', $day->format('Y-m-d H:i:s'));
                    return true;
                }),
                $this->callback(static function (DateTimeImmutable $day): bool {
                    self::assertSame('2026-12-07 00:00:00', $day->format('Y-m-d H:i:s'));
                    return true;
                }),
            )
            ->willReturn(['2026-12-04' => 12, '2026-12-07' => 3]);

        $visits = new DailyVisits($repository)->getVisitsForDays((int) strtotime('2026-12-07 18:45:00'), 5);

        $this->assertSame(
            [
                ['date' => '2026-12-03', 'number' => 0],
                ['date' => '2026-12-04', 'number' => 12],
                ['date' => '2026-12-05', 'number' => 0],
                ['date' => '2026-12-06', 'number' => 0],
                ['date' => '2026-12-07', 'number' => 3],
            ],
            array_map(static fn(\stdClass $visit): array => (array) $visit, $visits),
        );
    }

    public function testGetVisitsForDaysCoversThirtyDaysByDefault(): void
    {
        $visits = new DailyVisits($this->emptyRepository())->getVisitsForDays((int) strtotime('2026-12-07 12:00:00'));

        $this->assertCount(30, $visits);
        $this->assertSame('2026-11-08', $visits[0]->date);
        $this->assertSame('2026-12-07', $visits[29]->date);
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function clampedDaysProvider(): iterable
    {
        yield 'zero days' => [0, 1];
        yield 'negative days' => [-5, 1];
        yield 'one day' => [1, 1];
        yield 'a year' => [365, 365];
        yield 'more than a year' => [5000, 365];
    }

    #[DataProvider('clampedDaysProvider')]
    public function testGetVisitsForDaysKeepsTheRangeBetweenOneDayAndOneYear(int $days, int $expected): void
    {
        $visits = new DailyVisits($this->emptyRepository())->getVisitsForDays(
            (int) strtotime('2026-12-07 12:00:00'),
            $days,
        );

        $this->assertCount($expected, $visits);
        $this->assertSame('2026-12-07', $visits[array_key_last($visits)]->date);
    }

    /**
     * @return iterable<string, array{string, int, list<string>}>
     */
    public static function daylightSavingTimeProvider(): iterable
    {
        yield 'the 23 hour day in spring' => [
            '2026-03-30 12:00:00',
            3,
            ['2026-03-28', '2026-03-29', '2026-03-30'],
        ];
        yield 'the 25 hour day in autumn' => [
            '2026-10-26 00:30:00',
            3,
            ['2026-10-24', '2026-10-25', '2026-10-26'],
        ];
    }

    /**
     * @param list<string> $expectedDays
     */
    #[DataProvider('daylightSavingTimeProvider')]
    public function testGetVisitsForDaysHasOneEntryPerCalendarDayAcrossDaylightSavingTime(
        string $endDate,
        int $days,
        array $expectedDays,
    ): void {
        $visits = new DailyVisits($this->emptyRepository())->getVisitsForDays((int) strtotime($endDate), $days);

        $this->assertSame($expectedDays, array_map(static fn(\stdClass $visit): string => $visit->date, $visits));
    }

    public function testGetVisitsForDaysHasNoDuplicateDayInAWholeYearWithBothTimeChanges(): void
    {
        $visits = new DailyVisits($this->emptyRepository())->getVisitsForDays(
            (int) strtotime('2026-12-07 12:00:00'),
            365,
        );

        $days = array_map(static fn(\stdClass $visit): string => $visit->date, $visits);

        $this->assertCount(365, array_unique($days));
        $this->assertSame('2025-12-08', $days[0]);
    }

    public function testGetTotalReturnsTheVisitsOfAllDays(): void
    {
        $repository = $this->createStub(DailyVisitsRepositoryInterface::class);
        $repository->method('countTotal')->willReturn(4711);

        $this->assertSame(4711, new DailyVisits($repository)->getTotal());
    }

    public function testClearDeletesTheVisitsOfAllDays(): void
    {
        $repository = $this->createMock(DailyVisitsRepositoryInterface::class);
        $repository->expects($this->once())->method('deleteAll')->willReturn(true);

        $this->assertTrue(new DailyVisits($repository)->clear());
    }

    private function emptyRepository(): DailyVisitsRepositoryInterface
    {
        $repository = $this->createStub(DailyVisitsRepositoryInterface::class);
        $repository->method('getVisitsBetween')->willReturn([]);

        return $repository;
    }
}
