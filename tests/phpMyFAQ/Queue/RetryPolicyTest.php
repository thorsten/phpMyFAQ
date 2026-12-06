<?php

namespace phpMyFAQ\Queue;

use InvalidArgumentException;
use phpMyFAQ\Queue\Message\HasRetryPolicy;
use phpMyFAQ\Queue\Message\QueueMessageInterface;
use phpMyFAQ\Queue\Message\SendMailMessage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RetryPolicy::class)]
#[UsesClass(SendMailMessage::class)]
class RetryPolicyTest extends TestCase
{
    public function testDefaultMatchesThe42Behaviour(): void
    {
        $policy = RetryPolicy::default();

        $this->assertSame(3, $policy->maxAttempts);
        $this->assertSame(60, $policy->delayAfter(1));
        $this->assertSame(60, $policy->delayAfter(2));
        $this->assertFalse($policy->isExhausted(2));
        $this->assertTrue($policy->isExhausted(3));
    }

    public function testBackoffGrowsWithTheMultiplier(): void
    {
        $policy = new RetryPolicy(maxAttempts: 5, backoffSeconds: 10, multiplier: 2.0);

        $this->assertSame(10, $policy->delayAfter(1));
        $this->assertSame(20, $policy->delayAfter(2));
        $this->assertSame(40, $policy->delayAfter(3));
    }

    public function testDelayIsCappedAtOneDay(): void
    {
        $policy = new RetryPolicy(maxAttempts: 50, backoffSeconds: 3600, multiplier: 10.0);

        $this->assertSame(86_400, $policy->delayAfter(40));
    }

    /**
     * @return array<string, array{int, int, float}>
     */
    public static function invalidArguments(): array
    {
        return [
            'no attempts' => [0, 60, 1.0],
            'negative backoff' => [3, -1, 1.0],
            'shrinking multiplier' => [3, 60, 0.5],
        ];
    }

    #[DataProvider('invalidArguments')]
    public function testRejectsInvalidArguments(int $maxAttempts, int $backoffSeconds, float $multiplier): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RetryPolicy($maxAttempts, $backoffSeconds, $multiplier);
    }

    public function testMessagesWithoutAPolicyGetTheDefault(): void
    {
        $message = new SendMailMessage('user@example.org', 'Subject', 'Body');

        $this->assertEquals(RetryPolicy::default(), RetryPolicy::for($message));
    }

    public function testMessagesMayBringTheirOwnPolicy(): void
    {
        $message = new class implements QueueMessageInterface, HasRetryPolicy {
            public function toArray(): array
            {
                return [];
            }

            public static function fromArray(array $payload): self
            {
                return new self();
            }

            public function retryPolicy(): RetryPolicy
            {
                return new RetryPolicy(maxAttempts: 8, backoffSeconds: 5);
            }
        };

        $this->assertSame(8, RetryPolicy::for($message)->maxAttempts);
    }
}
