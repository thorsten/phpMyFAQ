<?php

namespace phpMyFAQ\Queue\Runner;

use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(WebCronToken::class)]
#[UsesNamespace('phpMyFAQ')]
class WebCronTokenTest extends TestCase
{
    use TestDatabaseTrait;

    public function testRotateStoresANewRandomToken(): void
    {
        $token = new WebCronToken($this->createTestConfiguration());

        $first = $token->rotate();
        $second = $token->rotate();

        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $first);
        $this->assertNotSame($first, $second);
        $this->assertSame($second, $token->current());
        $this->assertTrue($token->matches($second));
        $this->assertFalse($token->matches($first));
    }

    public function testEmptyStoredTokenRejectsEveryRequest(): void
    {
        $configuration = $this->createTestConfiguration();
        $configuration->set('queue.webCronToken', '');
        $token = new WebCronToken($configuration);

        $this->assertFalse($token->matches(''));
        $this->assertFalse($token->matches('anything'));
    }

    public function testAnEmptyCandidateNeverMatches(): void
    {
        $token = new WebCronToken($this->createTestConfiguration());
        $token->rotate();

        $this->assertFalse($token->matches(''));
    }
}
