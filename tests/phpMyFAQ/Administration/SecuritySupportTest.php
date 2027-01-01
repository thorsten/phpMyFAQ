<?php

declare(strict_types=1);

namespace phpMyFAQ\Administration;

use DateTimeImmutable;
use InvalidArgumentException;
use phpMyFAQ\System;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(SecuritySupport::class)]
final class SecuritySupportTest extends TestCase
{
    public function testNeverEndsWithoutAnEndDate(): void
    {
        $securitySupport = new SecuritySupport('');

        self::assertFalse($securitySupport->hasEnded(new DateTimeImmutable('9999-12-31')));
    }

    public function testIsStillRunningBeforeTheEndDate(): void
    {
        $securitySupport = new SecuritySupport('2027-06-30');

        self::assertFalse($securitySupport->hasEnded(new DateTimeImmutable('2027-06-29')));
    }

    public function testIsStillRunningOnTheEndDateItself(): void
    {
        $securitySupport = new SecuritySupport('2027-06-30');

        self::assertFalse($securitySupport->hasEnded(new DateTimeImmutable('2027-06-30 23:59:59')));
    }

    public function testHasEndedOnTheDayAfterTheEndDate(): void
    {
        $securitySupport = new SecuritySupport('2027-06-30');

        self::assertTrue($securitySupport->hasEnded(new DateTimeImmutable('2027-07-01 00:00:00')));
    }

    #[DataProvider('invalidEndDates')]
    public function testRejectsAnEndDateThatIsNotAnIsoDate(string $endDate): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('YYYY-MM-DD');

        new SecuritySupport($endDate);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidEndDates(): array
    {
        return [
            'german format' => ['30.06.2027'],
            'no such day' => ['2027-02-30'],
            'with time' => ['2027-06-30 12:00:00'],
            'text' => ['soon'],
        ];
    }

    public function testTheReleaseConstantIsAValidEndDate(): void
    {
        $this->expectNotToPerformAssertions();

        new SecuritySupport(System::END_OF_SECURITY_SUPPORT);
    }
}
