<?php

namespace phpMyFAQ\Queue\Message;

use InvalidArgumentException;
use phpMyFAQ\Enums\BackupType;
use phpMyFAQ\Queue\RetryPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(BackupMessage::class)]
#[UsesClass(RetryPolicy::class)]
class BackupMessageTest extends TestCase
{
    public function testRoundTrip(): void
    {
        $message = BackupMessage::create(BackupType::BACKUP_TYPE_DATA);

        $copy = BackupMessage::fromArray($message->toArray());

        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $message->token);
        $this->assertEquals($message, $copy);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidPayloads(): array
    {
        return [
            'missing token' => [['type' => BackupType::BACKUP_TYPE_DATA->value]],
            'path traversal' => [['type' => BackupType::BACKUP_TYPE_DATA->value, 'token' => '../../etc/passwd']],
            'unknown type' => [['type' => 'everything', 'token' => str_repeat('a', 32)]],
            'content type is not implemented' => [[
                'type' => BackupType::BACKUP_TYPE_CONTENT->value,
                'token' => str_repeat('a', 32),
            ]],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('invalidPayloads')]
    public function testRejectsInvalidPayloads(array $payload): void
    {
        $this->expectException(InvalidArgumentException::class);

        BackupMessage::fromArray($payload);
    }

    public function testRetriesQuicklyBecauseAnAdminMayBeWaiting(): void
    {
        $policy = BackupMessage::create(BackupType::BACKUP_TYPE_LOGS)->retryPolicy();

        $this->assertSame(3, $policy->maxAttempts);
        $this->assertSame(5, $policy->delayAfter(1));
    }
}
