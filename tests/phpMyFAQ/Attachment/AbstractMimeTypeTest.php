<?php

namespace phpMyFAQ\Attachment;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class AbstractMimeTypeTest extends TestCase
{
    public function testGuessByExt(): void
    {
        $this->assertSame('application/andrew-inset', AbstractMimeType::guessByExt('ez'));
        $this->assertSame('application/mac-binhex40', AbstractMimeType::guessByExt('hqx'));
        $this->assertSame('application/octet-stream', AbstractMimeType::guessByExt('extension'));
    }
}
