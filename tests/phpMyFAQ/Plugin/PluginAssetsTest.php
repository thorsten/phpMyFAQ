<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PluginAssets::class)]
#[CoversClass(PluginResourcePaths::class)]
#[UsesClass(PluginAssetPath::class)]
#[UsesClass(PluginRegistrations::class)]
#[UsesClass(PluginManifest::class)]
#[UsesClass(VersionConstraint::class)]
#[UsesClass(PluginCapability::class)]
#[UsesClass(PluginPaths::class)]
#[UsesClass(RegistrationRefusal::class)]
#[UsesClass(NonThrowingLogger::class)]
final class PluginAssetsTest extends TestCase
{
    use PluginRegistrationsTestTrait;

    private TestHandler $log;

    private NonThrowingLogger $logger;

    protected function setUp(): void
    {
        $this->log = new TestHandler();
        $this->logger = new NonThrowingLogger(new Logger('test', [$this->log]));
    }

    private function withFiles(PluginManifest $manifest, string ...$files): PluginManifest
    {
        foreach ($files as $file) {
            if (!is_dir(dirname($manifest->directory . '/' . $file))) {
                mkdir(dirname($manifest->directory . '/' . $file), 0o755, true);
            }

            file_put_contents($manifest->directory . '/' . $file, 'x');
        }

        return $manifest;
    }

    public function testAssetsOfAllPluginsAreWebPathsInRegistrationOrderWithoutDuplicates(): void
    {
        $first = $this->withFiles(
            $this->manifest('FirstPlugin', PluginCapability::Assets),
            'assets/a.css',
            'assets/a.js',
        );
        $second = $this->withFiles($this->manifest('SecondPlugin', PluginCapability::Assets), 'b.css');
        $registrations = [
            'FirstPlugin' => new PluginRegistrations(
                manifest: $first,
                stylesheets: ['assets/a.css', 'assets/a.css'],
                scripts: ['assets/a.js'],
            ),
            'SecondPlugin' => new PluginRegistrations(manifest: $second, stylesheets: ['b.css']),
        ];

        self::assertSame(
            ['plugin/' . PluginManifest::slugOf('FirstPlugin') . '/assets/assets/a.css', 'plugin/' . PluginManifest::slugOf('SecondPlugin') . '/assets/b.css'],
            PluginAssets::stylesheets($registrations),
        );
        self::assertSame(['plugin/' . PluginManifest::slugOf('FirstPlugin') . '/assets/assets/a.js'], PluginAssets::scripts($registrations));
    }

    public function testNoPluginsMeansNoAssets(): void
    {
        self::assertSame([], PluginAssets::stylesheets([]));
        self::assertSame([], PluginAssets::scripts([]));
    }

    public function testAFileThatVanishedIsSkippedAndLogged(): void
    {
        $manifest = $this->manifest('GonePlugin', PluginCapability::Assets);
        $registrations = ['GonePlugin' => new PluginRegistrations(manifest: $manifest, stylesheets: ['gone.css'])];

        self::assertSame([], PluginAssets::stylesheets($registrations, $this->logger));
        self::assertTrue($this->log->hasWarningThatContains('GonePlugin'));
        self::assertTrue($this->log->hasWarningThatContains('gone.css'));
    }

    public function testASymlinkedAssetIsSkipped(): void
    {
        $manifest = $this->withFiles($this->manifest('LinkPlugin', PluginCapability::Assets), 'real.css');
        symlink($manifest->directory . '/real.css', $manifest->directory . '/link.css');
        $registrations = [
            'LinkPlugin' => new PluginRegistrations(manifest: $manifest, stylesheets: ['link.css', 'real.css']),
        ];

        self::assertSame(['plugin/' . PluginManifest::slugOf('LinkPlugin') . '/assets/real.css'], PluginAssets::stylesheets($registrations, $this->logger));
        self::assertTrue($this->log->hasWarningThatContains('link.css'));
    }

    public function testAnAssetTheAssetRouteWouldNeverServeIsSkippedAndLogged(): void
    {
        $manifest = $this->withFiles($this->manifest('DotPlugin', PluginCapability::Assets), '.hidden/a.css', 'ok.css');
        $registrations = [
            'DotPlugin' => new PluginRegistrations(manifest: $manifest, stylesheets: ['.hidden/a.css', 'ok.css']),
        ];

        self::assertSame(
            ['plugin/' . PluginManifest::slugOf('DotPlugin') . '/assets/ok.css'],
            PluginAssets::stylesheets($registrations, $this->logger),
        );
        self::assertTrue($this->log->hasWarningThatContains('would never serve'));
    }

    public function testAnAssetThatLeftThePluginDirectoryIsSkipped(): void
    {
        $manifest = $this->manifest('EscapePlugin', PluginCapability::Assets);
        $outside = dirname($manifest->directory) . '/outside.css';
        file_put_contents($outside, 'x');
        $registrations = [
            'EscapePlugin' => new PluginRegistrations(manifest: $manifest, stylesheets: ['../outside.css']),
        ];

        self::assertSame([], PluginAssets::stylesheets($registrations, $this->logger));
        self::assertNotSame([], $this->log->getRecords());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsafeNames(): array
    {
        return [
            'double quote' => ['a"onload="x.css'],
            'single quote' => ["a'b.css"],
            'angle bracket' => ['a<b>.css'],
            'question mark' => ['a?b.css'],
            'hash' => ['a#b.css'],
            'percent' => ['a%2e.css'],
            'space' => ['a b.css'],
            'ampersand' => ['a&b.css'],
        ];
    }

    #[DataProvider('unsafeNames')]
    public function testACharacterThatBreaksAnAttributeOrTheUrlIsNeverEmitted(string $name): void
    {
        $manifest = $this->withFiles($this->manifest('QuotePlugin', PluginCapability::Assets), $name);
        $registrations = ['QuotePlugin' => new PluginRegistrations(manifest: $manifest, stylesheets: [$name])];

        self::assertSame([], PluginAssets::stylesheets($registrations, $this->logger));
        self::assertTrue($this->log->hasWarningThatContains('QuotePlugin'));
    }

    public function testOnlyCssIsEmittedAsStylesheetAndOnlyJsAsScript(): void
    {
        $manifest = $this->withFiles($this->manifest('MixPlugin', PluginCapability::Assets), 'a.js', 'a.css');
        $registrations = [
            'MixPlugin' => new PluginRegistrations(
                manifest: $manifest,
                stylesheets: ['a.js', 'a.css'],
                scripts: ['a.css', 'a.js'],
            ),
        ];

        self::assertSame(['plugin/' . PluginManifest::slugOf('MixPlugin') . '/assets/a.css'], PluginAssets::stylesheets($registrations, $this->logger));
        self::assertSame(['plugin/' . PluginManifest::slugOf('MixPlugin') . '/assets/a.js'], PluginAssets::scripts($registrations, $this->logger));
    }
}
