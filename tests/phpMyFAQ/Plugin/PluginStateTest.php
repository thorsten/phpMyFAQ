<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PluginState::class)]
final class PluginStateTest extends TestCase
{
    public function testTheStatesAreStoredAsLowerCaseWords(): void
    {
        $this->assertSame(['installed', 'active', 'deactivated'], array_column(PluginState::cases(), 'value'));
        $this->assertNull(PluginState::tryFrom('Active'));
    }
}
