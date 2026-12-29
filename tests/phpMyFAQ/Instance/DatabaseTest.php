<?php

namespace phpMyFAQ\Instance;

use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database\DatabaseDriver;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class DatabaseTest extends TestCase
{
    private Configuration $configuration;

    /**
     * @throws \PHPUnit\Framework\MockObject\Exception
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->configuration = $this->createStub(Configuration::class);
    }

    public function testFactoryWithValidType(): void
    {
        $driver = Database::factory($this->configuration, 'mysqli');
        $this->assertInstanceOf(\phpMyFAQ\Instance\Database\DriverInterface::class, $driver);
    }

    public function testFactoryWithInvalidType(): void
    {
        $this->expectException(Exception::class);
        Database::factory($this->configuration, 'InvalidType');
    }

    public function testGetInstance(): void
    {
        // After factory() has been called, getInstance() returns the last created driver
        Database::factory($this->configuration, 'mysqli');
        $instance = Database::getInstance();
        $this->assertInstanceOf(Database\DriverInterface::class, $instance);
    }

    public function testCreateTenantDatabaseThrowsForInvalidDatabaseName(): void
    {
        $dbMock = $this->createMock(DatabaseDriver::class);
        $this->configuration->method('getDb')->willReturn($dbMock);
        $dbMock->expects($this->never())->method('query');

        $this->expectException(\InvalidArgumentException::class);

        Database::createTenantDatabase($this->configuration, 'pgsql', 'tenant-db');
    }

    public function testCreateTenantDatabaseCreatesPgsqlDatabaseWhenMissing(): void
    {
        $dbMock = $this->createMock(DatabaseDriver::class);
        $this->configuration->method('getDb')->willReturn($dbMock);

        $dbMock->method('escape')->willReturnArgument(0);
        $queryCall = 0;
        $dbMock
            ->expects($this->exactly(2))
            ->method('query')
            ->willReturnCallback(function (string $query) use (&$queryCall): mixed {
                if ($queryCall === 0) {
                    $this->assertStringContainsString('SELECT 1 FROM pg_database', $query);
                    $queryCall++;
                    return new \stdClass();
                }

                $this->assertStringContainsString('CREATE DATABASE "tenantdb"', $query);
                return true;
            });
        $dbMock->expects($this->once())->method('numRows')->willReturn(0);

        $result = Database::createTenantDatabase($this->configuration, 'pgsql', 'tenantdb');

        $this->assertTrue($result);
    }

    public function testCreateTenantDatabaseCreatesSqlServerDatabaseWhenMissing(): void
    {
        $dbMock = $this->createMock(DatabaseDriver::class);
        $this->configuration->method('getDb')->willReturn($dbMock);

        $dbMock->method('escape')->willReturnArgument(0);
        $dbMock
            ->expects($this->once())
            ->method('query')
            ->with($this->stringContains("IF DB_ID('tenantdb') IS NULL CREATE DATABASE [tenantdb]"))
            ->willReturn(true);

        $result = Database::createTenantDatabase($this->configuration, 'sqlsrv', 'tenantdb');

        $this->assertTrue($result);
    }

    public function testCreateTenantDatabaseReturnsTrueWhenPgsqlDatabaseAlreadyExists(): void
    {
        $dbMock = $this->createMock(DatabaseDriver::class);
        $this->configuration->method('getDb')->willReturn($dbMock);

        $dbMock->method('escape')->willReturnArgument(0);
        $dbMock
            ->expects($this->once())
            ->method('query')
            ->with($this->stringContains('SELECT 1 FROM pg_database'))
            ->willReturn(new \stdClass());
        $dbMock->expects($this->once())->method('numRows')->willReturn(1);

        $result = Database::createTenantDatabase($this->configuration, 'pgsql', 'existingdb');

        $this->assertTrue($result);
    }

    public function testCreateTenantDatabaseThrowsForUnsupportedDriver(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Database-per-tenant isolation is not supported for driver "mysqli"');

        Database::createTenantDatabase($this->configuration, 'mysqli', 'tenantdb');
    }

    public function testFactoryWithDifferentValidTypes(): void
    {
        $types = ['pdo_pgsql', 'pdo_mysql', 'pdo_sqlite', 'pdo_sqlsrv'];

        foreach ($types as $type) {
            $driver = Database::factory($this->configuration, $type);
            $this->assertInstanceOf(Database\DriverInterface::class, $driver);
        }
    }

    public function testResetForgetsTheInstance(): void
    {
        Database::factory($this->configuration, 'mysqli');
        $this->assertNotNull(Database::getInstance());

        Database::reset();

        $this->assertNull(Database::getInstance());
    }

    public function testConstructorIsPrivateAndKeepsTheConfiguration(): void
    {
        $reflection = new \ReflectionClass(Database::class);
        $constructor = $reflection->getConstructor();
        $this->assertInstanceOf(\ReflectionMethod::class, $constructor);
        $this->assertTrue($constructor->isPrivate());

        $database = $reflection->newInstanceWithoutConstructor();
        $constructor->invoke($database, $this->configuration);

        $this->assertSame($this->configuration, $reflection->getProperty('configuration')->getValue($database));
    }

    public function testGetInstanceReturnsSameDriverAfterFactory(): void
    {
        $driver = Database::factory($this->configuration, 'mysqli');
        $instance = Database::getInstance();
        $this->assertSame($driver, $instance);
    }
}
