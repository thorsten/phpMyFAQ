<?php

declare(strict_types=1);

namespace phpMyFAQ\Backup;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DatabaseFamily::class)]
#[UsesClass(BackupException::class)]
final class DatabaseFamilyTest extends TestCase
{
    #[DataProvider('driverTypes')]
    public function testDriverTypesMapToAFamily(string $driverType, DatabaseFamily $family, string $begin): void
    {
        $this->assertSame($family, DatabaseFamily::fromDriverType($driverType));
        $this->assertSame($begin, $family->beginTransaction());
    }

    /** @return iterable<string, array{string, DatabaseFamily, string}> */
    public static function driverTypes(): iterable
    {
        yield 'mysqli' => ['mysqli', DatabaseFamily::Mysql, 'START TRANSACTION'];
        yield 'pdo_mysql' => ['pdo_mysql', DatabaseFamily::Mysql, 'START TRANSACTION'];
        yield 'pgsql' => ['pgsql', DatabaseFamily::Pgsql, 'BEGIN'];
        yield 'pdo_pgsql' => ['pdo_pgsql', DatabaseFamily::Pgsql, 'BEGIN'];
        yield 'sqlite3' => ['sqlite3', DatabaseFamily::Sqlite, 'BEGIN'];
        yield 'pdo_sqlite' => ['pdo_sqlite', DatabaseFamily::Sqlite, 'BEGIN'];
        yield 'sqlsrv' => ['sqlsrv', DatabaseFamily::Sqlsrv, 'BEGIN TRANSACTION'];
        yield 'pdo_sqlsrv' => ['pdo_sqlsrv', DatabaseFamily::Sqlsrv, 'BEGIN TRANSACTION'];
    }

    public function testOnlyMysqlEscapesWithBackslashes(): void
    {
        $this->assertTrue(DatabaseFamily::Mysql->usesBackslashEscapes());
        $this->assertFalse(DatabaseFamily::Pgsql->usesBackslashEscapes());
    }

    public function testAnUnknownDriverTypeIsRejected(): void
    {
        $this->expectException(BackupException::class);
        DatabaseFamily::fromDriverType('oracle');
    }
}
