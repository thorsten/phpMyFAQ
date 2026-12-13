<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(OfferedTransitions::class)]
#[UsesNamespace('phpMyFAQ')]
final class OfferedTransitionsTest extends TestCase
{
    public function testAnAvailablePluginCanBeInstalled(): void
    {
        $entry = new PluginCatalogueEntry('Sample', PluginStatus::Available, self::manifest());

        self::assertSame([PluginTransition::Install], OfferedTransitions::of($entry));
        self::assertFalse(OfferedTransitions::hasSettingsPage($entry));
    }

    /**
     * @return iterable<string, array{PluginStatus, PluginState, list<PluginTransition>}>
     */
    public static function installedProvider(): iterable
    {
        yield 'installed' => [
            PluginStatus::Installed,
            PluginState::Installed,
            [PluginTransition::Activate, PluginTransition::Uninstall],
        ];
        yield 'active' => [PluginStatus::Active, PluginState::Active, [PluginTransition::Deactivate]];
        yield 'deactivated' => [
            PluginStatus::Deactivated,
            PluginState::Deactivated,
            [PluginTransition::Activate, PluginTransition::Uninstall],
        ];
    }

    /**
     * @param list<PluginTransition> $expected
     */
    #[DataProvider('installedProvider')]
    public function testARegisteredPluginOffersWhatItsStateAllows(
        PluginStatus $status,
        PluginState $state,
        array $expected,
    ): void {
        $entry = new PluginCatalogueEntry('Sample', $status, self::manifest(), self::row($state));

        self::assertSame($expected, OfferedTransitions::of($entry));
    }

    /**
     * @param list<PluginTransition> $expected
     */
    #[DataProvider('installedProvider')]
    public function testNewerFilesOfferTheUpdateFirst(PluginStatus $status, PluginState $state, array $expected): void
    {
        $entry = new PluginCatalogueEntry('Sample', $status, self::manifest('1.1.0'), self::row($state, '1.0.0'));

        self::assertSame([PluginTransition::Update, ...$expected], OfferedTransitions::of($entry));
    }

    public function testOlderFilesOfferNoUpdate(): void
    {
        $entry = new PluginCatalogueEntry(
            'Sample',
            PluginStatus::Active,
            self::manifest('0.9.0'),
            self::row(PluginState::Active, '1.0.0'),
        );

        self::assertSame([PluginTransition::Deactivate], OfferedTransitions::of($entry));
    }

    /**
     * @return iterable<string, array{PluginStatus}>
     */
    public static function unreadableProvider(): iterable
    {
        yield 'no plugin.json' => [PluginStatus::NeedsMigration];
        yield 'refused plugin.json' => [PluginStatus::Invalid];
    }

    #[DataProvider('unreadableProvider')]
    public function testADirectoryPhpMyFaqCannotReadOffersNothing(PluginStatus $status): void
    {
        self::assertSame([], OfferedTransitions::of(new PluginCatalogueEntry('Sample', $status)));
    }

    /**
     * A plugin that was installed and whose plugin.json was removed or broken afterwards can
     * still be removed.
     */
    #[DataProvider('unreadableProvider')]
    public function testAnUnreadableDirectoryWithARowCanBeUninstalled(PluginStatus $status): void
    {
        $entry = new PluginCatalogueEntry('Sample', $status, installed: self::row(PluginState::Deactivated));

        self::assertSame([PluginTransition::Uninstall], OfferedTransitions::of($entry));
    }

    /**
     * Review Focus 5: the directory of a registered plugin was deleted by hand. The only thing
     * left to do is to remove the row and the data.
     */
    public function testARowWithoutDirectoryCanOnlyBeUninstalled(): void
    {
        $entry = new PluginCatalogueEntry(
            'Gone',
            PluginStatus::MissingFiles,
            installed: self::row(PluginState::Active),
        );

        self::assertSame([PluginTransition::Uninstall], OfferedTransitions::of($entry));
        self::assertFalse(OfferedTransitions::hasSettingsPage($entry));
    }

    public function testOnlyAnActivePluginThatDeclaresSettingsHasASettingsPage(): void
    {
        $withSettings = self::manifest(capabilities: ['settings']);
        $active = self::row(PluginState::Active);

        self::assertTrue(OfferedTransitions::hasSettingsPage(
            new PluginCatalogueEntry('Sample', PluginStatus::Active, $withSettings, $active),
        ));
        self::assertFalse(OfferedTransitions::hasSettingsPage(
            new PluginCatalogueEntry('Sample', PluginStatus::Active, self::manifest(), $active),
        ));
        self::assertFalse(OfferedTransitions::hasSettingsPage(
            new PluginCatalogueEntry(
                'Sample',
                PluginStatus::Installed,
                $withSettings,
                self::row(PluginState::Installed),
            ),
        ));
    }

    /**
     * @param list<string> $capabilities
     */
    private static function manifest(string $version = '1.0.0', array $capabilities = []): PluginManifest
    {
        return PluginManifest::fromArray([
            'name' => 'Sample',
            'version' => $version,
            'phpmyfaq' => '>=4.3',
            'entry' => 'phpMyFAQ\\Plugin\\Sample\\SamplePlugin',
            'capabilities' => $capabilities,
        ], '/srv/plugins/Sample');
    }

    private static function row(PluginState $state, string $version = '1.0.0'): InstalledPlugin
    {
        return new InstalledPlugin(
            'Sample',
            $version,
            $state,
            new PluginTimestamps('2026-12-13T10:00:00+00:00', '2026-12-13T10:00:00+00:00'),
            '',
            str_repeat('a', 64),
            0,
        );
    }
}
