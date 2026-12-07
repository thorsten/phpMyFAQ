<?php

namespace phpMyFAQ\Administration;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database\DatabaseDriver;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use stdClass;

#[AllowMockObjectsWithoutExpectations]
class SessionRepositoryTest extends TestCase
{
    private SessionRepository $repository;
    private Configuration $mockConfiguration;
    private DatabaseDriver $mockDb;

    protected function setUp(): void
    {
        $this->mockConfiguration = $this->createStub(Configuration::class);
        $this->mockDb = $this->createMock(DatabaseDriver::class);
        $this->mockConfiguration->method('getDb')->willReturn($this->mockDb);

        $this->repository = new SessionRepository($this->mockConfiguration);
    }

    public function testCountOnlineUsersFromFaqUserReturnsCount(): void
    {
        $minTimestamp = 1609459200;
        $expectedCount = 3;

        $resultMock = $this->createStub(stdClass::class);
        $resultMock->cnt = $expectedCount;

        $this->mockDb->method('query')->willReturn(true);
        $this->mockDb->method('fetchObject')->willReturn($resultMock);

        $actualCount = $this->repository->countOnlineUsersFromFaqUser($minTimestamp);

        $this->assertEquals($expectedCount, $actualCount);
    }

    public function testCountOnlineUsersFromFaqUserReturnsZeroWhenQueryFails(): void
    {
        $this->mockDb->method('query')->willReturn(false);
        $this->mockDb->expects($this->never())->method('fetchObject');

        $this->assertSame(0, $this->repository->countOnlineUsersFromFaqUser(1609459200));
    }

    public function testCountOnlineUsersFromFaqUserVerifiesQuery(): void
    {
        $minTimestamp = 1609459200;

        $this->mockDb
            ->expects($this->once())
            ->method('query')
            ->willReturnCallback(function ($query) {
                $this->assertStringContainsString('SELECT COUNT(*)', $query);
                $this->assertStringContainsString('faquser', $query);
                $this->assertStringContainsString('session_id IS NOT NULL', $query);
                $this->assertStringContainsString('session_timestamp >=', $query);
                $this->assertStringContainsString('success = 1', $query);
                return true;
            });

        $resultMock = $this->createStub(stdClass::class);
        $resultMock->cnt = 3;
        $this->mockDb->method('fetchObject')->willReturn($resultMock);

        $this->repository->countOnlineUsersFromFaqUser($minTimestamp);
    }
}
