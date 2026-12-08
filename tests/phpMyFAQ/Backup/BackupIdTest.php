<?php

declare(strict_types=1);

namespace phpMyFAQ\Backup;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(BackupId::class)]
#[UsesClass(BackupException::class)]
final class BackupIdTest extends TestCase
{
    public function testGeneratedIdsCarryTheUtcTimeAndDiffer(): void
    {
        $now = new DateTimeImmutable('2026-12-08 14:30:05', new DateTimeZone('Europe/Berlin'));

        $first = BackupId::generate($now);
        $second = BackupId::generate($now);

        $this->assertMatchesRegularExpression('/^20261208-133005-[a-f0-9]{8}$/', $first->value);
        $this->assertNotSame($first->value, $second->value);
        $this->assertSame('2026-12-08T13:30:05+00:00', $first->createdAt()->format(DATE_ATOM));
        $this->assertSame($first->value, (string) $first);
    }

    public function testFromStringAcceptsAValidId(): void
    {
        $this->assertSame('20261208-133005-0a1b2c3d', BackupId::fromString('20261208-133005-0a1b2c3d')->value);
    }

    #[DataProvider('invalidIds')]
    public function testFromStringRejectsAnythingElse(string $value): void
    {
        $this->expectException(BackupException::class);
        BackupId::fromString($value);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidIds(): iterable
    {
        yield 'empty' => [''];
        yield 'traversal' => ['../20261208-133005-0a1b2c3d'];
        yield 'uppercase hex' => ['20261208-133005-0A1B2C3D'];
        yield 'trailing newline' => ["20261208-133005-0a1b2c3d\n"];
        yield 'impossible date' => ['20261340-133005-0a1b2c3d'];
    }
}
