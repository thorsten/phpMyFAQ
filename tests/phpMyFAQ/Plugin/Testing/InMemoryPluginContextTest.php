<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\Testing;

use InvalidArgumentException;
use phpMyFAQ\Plugin\PluginSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(InMemoryPluginContext::class)]
#[UsesClass(PluginSettings::class)]
final class InMemoryPluginContextTest extends TestCase
{
    public function testAnUnknownSettingIsNull(): void
    {
        $this->assertNull(new InMemoryPluginContext()->setting('missing'));
    }

    public function testItReturnsTheSettingsItWasBuiltWith(): void
    {
        $context = new InMemoryPluginContext(['wordsPerMinute' => '250']);

        $this->assertSame('250', $context->setting('wordsPerMinute'));
    }

    public function testASavedSettingIsReadBack(): void
    {
        $context = new InMemoryPluginContext();
        $context->saveSetting('showIcon', 'false');

        $this->assertSame('false', $context->setting('showIcon'));
        $this->assertSame(['showIcon' => 'false'], $context->settings());
    }

    public function testItExposesTheDirectoryAndTheLogger(): void
    {
        $logger = new NullLogger();
        $context = new InMemoryPluginContext([], '/tmp/SomePlugin', $logger);

        $this->assertSame('/tmp/SomePlugin', $context->directory());
        $this->assertSame($logger, $context->logger());
    }

    public function testItHasALoggerWhenNoneWasGiven(): void
    {
        $this->assertInstanceOf(NullLogger::class, new InMemoryPluginContext()->logger());
    }

    /** @return iterable<string, array{string}> */
    public static function invalidKeys(): iterable
    {
        yield 'empty' => [''];
        yield 'starts with a digit' => ['1key'];
        yield 'contains a slash' => ['a/b'];
        yield 'contains a space' => ['a b'];
        yield 'longer than 64 characters' => [str_repeat('a', 65)];
    }

    #[DataProvider('invalidKeys')]
    public function testItRefusesAnInvalidKeyWhenSaving(string $key): void
    {
        $this->expectException(InvalidArgumentException::class);
        new InMemoryPluginContext()->saveSetting($key, 'x');
    }

    #[DataProvider('invalidKeys')]
    public function testItRefusesAnInvalidKeyWhenReading(string $key): void
    {
        $this->expectException(InvalidArgumentException::class);
        new InMemoryPluginContext()->setting($key);
    }

    public function testItRefusesAnInvalidKeyItWasBuiltWith(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new InMemoryPluginContext(['1bad' => 'x']);
    }

    public function testItTrimsASavedValueAsTheRealContextDoes(): void
    {
        $context = new InMemoryPluginContext();
        $context->saveSetting('key', "  value \n");

        $this->assertSame('value', $context->setting('key'));
    }
}
