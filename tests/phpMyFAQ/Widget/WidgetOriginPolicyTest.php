<?php

declare(strict_types=1);

namespace phpMyFAQ\Widget;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(WidgetOriginPolicy::class)]
#[CoversClass(OriginDecision::class)]
#[UsesClass(WidgetOrigin::class)]
#[UsesClass(AllowedOrigins::class)]
final class WidgetOriginPolicyTest extends TestCase
{
    private function policy(bool $enabled = true, string $allowed = 'https://shop.example.com'): WidgetOriginPolicy
    {
        return new WidgetOriginPolicy(
            $enabled,
            AllowedOrigins::fromStoredValue($allowed),
            WidgetOrigin::ofUrl('https://faq.example.com/support/'),
        );
    }

    public function testADisabledWidgetIsNotFoundEvenForAnAllowedOrigin(): void
    {
        $decision = $this->policy(enabled: false)->decide('https://shop.example.com', 'cross-site');

        $this->assertSame(OriginVerdict::NotFound, $decision->verdict);
        $this->assertNull($decision->corsOrigin);
    }

    public function testAnAllowedOriginIsEchoedInItsNormalisedForm(): void
    {
        $decision = $this->policy()->decide('https://Shop.Example.com:443', 'cross-site');

        $this->assertSame(OriginVerdict::Allowed, $decision->verdict);
        $this->assertSame('https://shop.example.com', $decision->corsOrigin);
    }

    public function testTheOwnOriginIsAllowedWithoutAListEntry(): void
    {
        $decision = $this->policy(allowed: '')->decide('https://faq.example.com', 'same-origin');

        $this->assertSame(OriginVerdict::Allowed, $decision->verdict);
        $this->assertSame('https://faq.example.com', $decision->corsOrigin);
    }

    public function testASameOriginRequestWithoutOriginHeaderIsAllowedWithoutCorsHeader(): void
    {
        $decision = $this->policy()->decide(null, 'same-origin');

        $this->assertSame(OriginVerdict::Allowed, $decision->verdict);
        $this->assertNull($decision->corsOrigin);
    }

    public function testAForeignOriginIsRefused(): void
    {
        $this->assertSame(
            OriginVerdict::Refused,
            $this->policy()->decide('https://evil.example.com', 'cross-site')->verdict,
        );
    }

    public function testNoOriginWithoutSameOriginFetchMetadataIsRefused(): void
    {
        $this->assertSame(OriginVerdict::Refused, $this->policy()->decide(null, null)->verdict);
        $this->assertSame(OriginVerdict::Refused, $this->policy()->decide(null, 'cross-site')->verdict);
        $this->assertSame(OriginVerdict::Refused, $this->policy()->decide('', 'none')->verdict);
    }

    public function testAnOpaqueOrMalformedOriginIsRefused(): void
    {
        $this->assertSame(OriginVerdict::Refused, $this->policy()->decide('null', 'cross-site')->verdict);
        $this->assertSame(OriginVerdict::Refused, $this->policy()->decide('not an origin', null)->verdict);
    }
}
