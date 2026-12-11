<?php

declare(strict_types=1);

namespace phpMyFAQ\Backup;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RetentionPolicy::class)]
#[UsesClass(BackupId::class)]
final class RetentionPolicyTest extends TestCase
{
    /** @return list<BackupId> five sets, one per day, 1 to 5 December 2026, in no particular order */
    private function ids(): array
    {
        return array_map(
            BackupId::fromString(...),
            [
                '20261203-120000-00000003',
                '20261201-120000-00000001',
                '20261205-120000-00000005',
                '20261202-120000-00000002',
                '20261204-120000-00000004',
            ],
        );
    }

    /**
     * @param list<BackupId> $ids
     * @return list<string>
     */
    private function days(array $ids): array
    {
        return array_map(static fn(BackupId $id): string => substr($id->value, 6, 2), $ids);
    }

    public function testKeepLastExpiresEverythingButTheNewest(): void
    {
        $expired = new RetentionPolicy(keepLast: 2, keepDays: null)->expired($this->ids(), new DateTimeImmutable('2026-12-05 13:00 UTC'));

        $this->assertSame(['01', '02', '03'], $this->days($expired));
    }

    public function testKeepDaysExpiresSetsOlderThanTheLimit(): void
    {
        $expired = new RetentionPolicy(keepLast: null, keepDays: 2)->expired($this->ids(), new DateTimeImmutable('2026-12-05 13:00 UTC'));

        $this->assertSame(['01', '02', '03'], $this->days($expired));
    }

    public function testASetIsKeptWhenEitherRuleKeepsIt(): void
    {
        $expired = new RetentionPolicy(keepLast: 1, keepDays: 3)->expired($this->ids(), new DateTimeImmutable('2026-12-05 13:00 UTC'));

        $this->assertSame(['01', '02'], $this->days($expired));

        // The count keeps 3 and 4 December, which are older than one day.
        $expired = new RetentionPolicy(keepLast: 3, keepDays: 1)->expired($this->ids(), new DateTimeImmutable('2026-12-05 13:00 UTC'));

        $this->assertSame(['01', '02'], $this->days($expired));
    }

    public function testANumberOfDaysBeyondTheRangeOfADateExpiresNothing(): void
    {
        // PHP wraps this cutoff around into the future, where no set would be young enough to keep.
        $policy = new RetentionPolicy(keepLast: null, keepDays: PHP_INT_MAX);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('--keep-days is too large');
        $policy->expired($this->ids(), new DateTimeImmutable('2026-12-05 13:00 UTC'));
    }

    public function testFewerSetsThanTheLimitExpireNothing(): void
    {
        $policy = new RetentionPolicy(keepLast: 10, keepDays: null);

        $this->assertSame([], $policy->expired($this->ids(), new DateTimeImmutable('2030-01-01 UTC')));
        $this->assertSame([], $policy->expired([], new DateTimeImmutable('2030-01-01 UTC')));
    }

    public function testAPolicyNeedsAtLeastOnePositiveLimit(): void
    {
        foreach ([[null, null], [0, null], [null, -1]] as [$keepLast, $keepDays]) {
            try {
                new RetentionPolicy($keepLast, $keepDays);
                $this->fail('Expected an InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
