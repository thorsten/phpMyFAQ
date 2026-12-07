<?php

namespace phpMyFAQ\Administration;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database\DatabaseDriver;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class SessionTest extends TestCase
{
    private Configuration $configurationMock;
    private DatabaseDriver $databaseMock;
    private Session $session;

    /**
     * @throws Exception
     */
    protected function setUp(): void
    {
        $this->databaseMock = $this->createMock(DatabaseDriver::class);
        $this->configurationMock = $this->createStub(Configuration::class);
        $this->configurationMock->method('getDb')->willReturn($this->databaseMock);

        $this->session = new Session($this->configurationMock);
    }

    public function testGetNumberOfOnlineUsersCountsLoggedInUsers(): void
    {
        $this->databaseMock
            ->expects($this->once())
            ->method('query')
            ->with($this->stringContains('faquser'))
            ->willReturn(true);
        $this->databaseMock->method('fetchObject')->willReturn((object) ['cnt' => 2]);

        $this->assertSame(2, $this->session->getNumberOfOnlineUsers(300));
    }

    public function testGetNumberOfOnlineUsersReturnsZeroWhenTheQueryFails(): void
    {
        $this->databaseMock->method('query')->willThrowException(new \RuntimeException('database gone'));

        $this->assertSame(0, $this->session->getNumberOfOnlineUsers());
    }
}
