<?php

declare(strict_types=1);

namespace phpMyFAQ\Enums;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PageType::class)]
final class PageTypeTest extends TestCase
{
    public function testNewsIsStoredAsNews(): void
    {
        $this->assertSame(PageType::News, PageType::from('news'));
    }

    public function testAnUnknownTypeIsRejected(): void
    {
        $this->assertNull(PageType::tryFrom('blog'));
    }

    public function testThereAreExactlyTwoTypes(): void
    {
        $this->assertCount(2, PageType::cases());
    }
}
