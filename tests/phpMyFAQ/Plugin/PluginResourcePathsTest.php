<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

#[CoversClass(PluginResourcePaths::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginResourcePathsTest extends TestCase
{
    use PluginFixtures;

    /** @var list<string> */
    private array $warnings = [];

    private function paths(): PluginResourcePaths
    {
        $warnings = &$this->warnings;

        return new PluginResourcePaths(new class($warnings) extends AbstractLogger {
            /** @param list<string> $warnings */
            public function __construct(
                private array &$warnings,
            ) {}

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->warnings[] = (string) $message;
            }
        });
    }

    private function manifestWithFiles(): PluginManifest
    {
        $manifest = $this->writePlugin('FaqTools');
        mkdir($manifest->directory . '/templates');
        mkdir($manifest->directory . '/assets');
        file_put_contents($manifest->directory . '/assets/style.css', 'a{}');
        file_put_contents($manifest->directory . '/assets/odd name.css', 'a{}');

        return $manifest;
    }

    public function testThePluginThatCameFirstKeepsASlugAndLaterOnesAreSkippedWithALogEntry(): void
    {
        $first = $this->writePlugin('FaqTools');
        $second = $this->writePlugin('FaqTOOLS');
        $other = $this->writePlugin('Other');
        $registrations = [
            'FaqTools' => new PluginRegistrations($first),
            'FaqTOOLS' => new PluginRegistrations($second),
            'Other' => new PluginRegistrations($other),
        ];

        $owners = $this->paths()->ownersOfTheirSlug($registrations);

        $this->assertSame(['FaqTools', 'Other'], array_keys($owners));
        $this->assertCount(1, $this->warnings);
        $this->assertStringContainsString('Plugin "FaqTOOLS"', $this->warnings[0]);
        $this->assertStringContainsString('its slug is already used by plugin "FaqTools"', $this->warnings[0]);
    }

    public function testADirectoryIsResolvedFromARelativeOrAnAbsoluteStoredPath(): void
    {
        $manifest = $this->manifestWithFiles();
        $real = (string) realpath($manifest->directory . '/templates');

        $this->assertSame($real, $this->paths()->directory($manifest, 'templates'));
        $this->assertSame($real, $this->paths()->directory($manifest, $real));
        $this->assertSame([], $this->warnings);
    }

    public function testADirectoryThatIsGoneOrOutsideThePluginIsSkippedWithALogEntry(): void
    {
        $manifest = $this->manifestWithFiles();
        mkdir($this->pluginRoot . '/elsewhere');

        $this->assertNull($this->paths()->directory($manifest, 'gone'));
        $this->assertNull($this->paths()->directory($manifest, $this->pluginRoot . '/elsewhere'));
        $this->assertNull($this->paths()->directory($manifest, '../elsewhere'));

        $this->assertCount(3, $this->warnings);
        $this->assertStringContainsString('the path is not below the plugin directory', $this->warnings[1]);
    }

    public function testAFileIsReturnedRelativeToThePluginDirectory(): void
    {
        $manifest = $this->manifestWithFiles();

        $this->assertSame('assets/style.css', $this->paths()->file($manifest, 'assets/style.css', '.css'));
        $this->assertSame(
            'assets/style.css',
            $this->paths()->file($manifest, (string) realpath($manifest->directory) . '/assets/style.css', '.css'),
        );
    }

    public function testAFileWithAnotherExtensionOrAMissingFileIsSkipped(): void
    {
        $manifest = $this->manifestWithFiles();

        $this->assertNull($this->paths()->file($manifest, 'assets/style.css', '.js'));
        $this->assertNull($this->paths()->file($manifest, 'assets/missing.css', '.css'));

        $this->assertCount(2, $this->warnings);
        $this->assertStringContainsString('must end in ".js"', $this->warnings[0]);
    }

    public function testAFileNameWithACharacterThatDoesNotBelongInAUrlIsSkipped(): void
    {
        $manifest = $this->manifestWithFiles();

        $this->assertNull($this->paths()->file($manifest, 'assets/odd name.css', '.css'));

        $this->assertCount(1, $this->warnings);
        $this->assertStringContainsString('the path holds a character other than letters, digits', $this->warnings[0]);
    }

    public function testARefusalIsLoggedWithThePluginAndThePath(): void
    {
        $manifest = $this->manifestWithFiles();

        $this->paths()->refuse($manifest, 'x.css', 'because');

        $this->assertSame(['Plugin "FaqTools" resource "x.css" was skipped: because'], $this->warnings);
    }
}
