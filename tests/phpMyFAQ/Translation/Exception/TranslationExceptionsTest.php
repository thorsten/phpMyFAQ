<?php

declare(strict_types=1);

namespace phpMyFAQ\Translation\Exception;

use Exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(TranslationException::class)]
#[CoversClass(ApiException::class)]
final class TranslationExceptionsTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string<TranslationException>}>
     */
    public static function specificExceptionProvider(): iterable
    {
        yield 'api' => [ApiException::class];
    }

    public function testBaseExceptionIsAPlainException(): void
    {
        $exception = new TranslationException('Translation failed', 7);

        $this->assertInstanceOf(Exception::class, $exception);
        $this->assertSame('Translation failed', $exception->getMessage());
        $this->assertSame(7, $exception->getCode());
    }

    #[DataProvider('specificExceptionProvider')]
    public function testSpecificExceptionsCanBeCaughtAsTranslationException(string $class): void
    {
        $exception = new $class('details');

        $this->assertInstanceOf(TranslationException::class, $exception);
        $this->assertSame('details', $exception->getMessage());
    }
}
