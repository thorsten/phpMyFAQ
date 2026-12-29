<?php

namespace phpMyFAQ\Enums;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TenantIsolationMode::class)]
class TenantIsolationModeTest extends TestCase
{
    public function testEnumValues(): void
    {
        $this->assertSame('prefix', TenantIsolationMode::PREFIX->value);
        $this->assertSame('schema', TenantIsolationMode::SCHEMA->value);
        $this->assertSame('database', TenantIsolationMode::DATABASE->value);
    }

    public function testTryFromValidValues(): void
    {
        $this->assertSame(TenantIsolationMode::PREFIX, TenantIsolationMode::tryFrom('prefix'));
        $this->assertSame(TenantIsolationMode::SCHEMA, TenantIsolationMode::tryFrom('schema'));
        $this->assertSame(TenantIsolationMode::DATABASE, TenantIsolationMode::tryFrom('database'));
    }

    public function testTryFromInvalidValueReturnsNull(): void
    {
        $this->assertNull(TenantIsolationMode::tryFrom('invalid'));
    }
}
