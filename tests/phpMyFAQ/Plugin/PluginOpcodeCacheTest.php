<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;

#[CoversClass(PluginOpcodeCache::class)]
#[UsesClass(PluginManifest::class)]
#[UsesClass(PluginCapability::class)]
#[UsesClass(VersionConstraint::class)]
#[UsesClass(NonThrowingLogger::class)]
final class PluginOpcodeCacheTest extends TestCase
{
    /** @var list<array{string, string}> level and message */
    private array $logged = [];

    private function logger(): AbstractLogger
    {
        $logged = &$this->logged;

        return new class($logged) extends AbstractLogger {
            /** @param list<array{string, string}> $logged */
            public function __construct(
                private array &$logged,
            ) {
            }

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->logged[] = [(string) $level, (string) $message . ' ' . json_encode($context)];
            }
        };
    }

    private function manifest(): PluginManifest
    {
        return PluginManifest::fromArray([
            'name' => 'ReadingTime',
            'version' => '2.0.0',
            'phpmyfaq' => '>=4.3',
            'entry' => 'phpMyFAQ\\Plugin\\ReadingTime\\ReadingTimePlugin',
            'files' => [
                'ReadingTimePlugin.php' => 'sha256:' . str_repeat('a', 64),
                'Sub/Helper.PHP' => 'sha256:' . str_repeat('b', 64),
                'assets/style.css' => 'sha256:' . str_repeat('c', 64),
                'templates/box.twig' => 'sha256:' . str_repeat('d', 64),
            ],
        ], '/srv/plugins/ReadingTime');
    }

    public function testInvalidatesEveryListedPhpFileOfThePlugin(): void
    {
        $invalidated = [];
        $cache = new PluginOpcodeCache($this->logger(), static function (string $file) use (&$invalidated): bool {
            $invalidated[] = $file;

            return true;
        });

        $cache->invalidate($this->manifest());

        $this->assertSame(
            [
                '/srv/plugins/ReadingTime/ReadingTimePlugin.php',
                '/srv/plugins/ReadingTime/Sub/Helper.PHP',
            ],
            $invalidated,
        );
        $this->assertSame([], $this->logged);
    }

    public function testAWarningOfTheFunctionIsSwallowedAndLoggedAtDebugLevel(): void
    {
        $cache = new PluginOpcodeCache($this->logger(), static function (string $file): bool {
            trigger_error('Zend OPcache API is restricted by "restrict_api" configuration directive', E_USER_WARNING);

            return false;
        });

        $cache->invalidate($this->manifest());

        $this->assertCount(2, $this->logged);
        $this->assertSame('debug', $this->logged[0][0]);
        $this->assertStringContainsString('restrict_api', $this->logged[0][1]);
        $this->assertStringContainsString('ReadingTimePlugin.php', $this->logged[0][1]);
    }

    public function testAnExceptionOfTheFunctionIsCaughtAndLogged(): void
    {
        $cache = new PluginOpcodeCache($this->logger(), static function (): bool {
            throw new RuntimeException('opcache is gone');
        });

        $cache->invalidate($this->manifest());

        $this->assertSame('debug', $this->logged[0][0] ?? null);
        $this->assertStringContainsString('opcache is gone', $this->logged[0][1]);
    }

    public function testAFalseResultWithoutAWarningIsNotAFailure(): void
    {
        // opcache_invalidate() returns false for a file that is not cached, or when OPcache is off
        $cache = new PluginOpcodeCache($this->logger(), static fn(): bool => false);

        $cache->invalidate($this->manifest());

        $this->assertSame([], $this->logged);
    }

    public function testTheDefaultNeverFailsWhetherOrNotOpcacheIsLoaded(): void
    {
        new PluginOpcodeCache($this->logger())->invalidate($this->manifest());

        $this->assertSame([], array_filter($this->logged, static fn(array $entry): bool => $entry[0] !== 'debug'));
    }
}
