<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RefusalAftermath::class)]
#[UsesClass(InstalledPlugin::class)]
#[UsesClass(PluginTimestamps::class)]
#[UsesClass(Refusal::class)]
#[UsesClass(PluginRegistryUnreadable::class)]
#[UsesClass(PluginException::class)]
final class RefusalAftermathTest extends TestCase
{
    public function testAnUnchangedStateIsUnchanged(): void
    {
        $row = self::row(PluginState::Active);

        self::assertSame(RefusalAftermath::Unchanged, RefusalAftermath::of(
            PluginTransition::Deactivate,
            self::refusal(LifecycleStep::Hook),
            $row,
            $row,
        ));
    }

    public function testAPluginWithoutRowBeforeAndAfterIsUnchanged(): void
    {
        self::assertSame(RefusalAftermath::Unchanged, RefusalAftermath::of(
            PluginTransition::Install,
            self::refusal(LifecycleStep::Unknown),
            null,
            null,
        ));
    }

    /**
     * @return iterable<string, array{LifecycleStep}>
     */
    public static function hookNotRunProvider(): iterable
    {
        yield 'integrity' => [LifecycleStep::Integrity];
        yield 'hook' => [LifecycleStep::Hook];
    }

    #[DataProvider('hookNotRunProvider')]
    public function testARefusedDeactivationThatSwitchedThePluginOffSaysTheHookDidNotRun(LifecycleStep $step): void
    {
        self::assertSame(RefusalAftermath::DeactivatedWithoutHook, RefusalAftermath::of(
            PluginTransition::Deactivate,
            self::refusal($step),
            self::row(PluginState::Active),
            self::row(PluginState::Deactivated),
        ));
    }

    public function testARefusedUpdateThatSwitchedThePluginOffIsAChangedState(): void
    {
        self::assertSame(RefusalAftermath::StateChanged, RefusalAftermath::of(
            PluginTransition::Update,
            self::refusal(LifecycleStep::Migrations),
            self::row(PluginState::Active),
            self::row(PluginState::Deactivated),
        ));
    }

    public function testAnUninstallRefusedAtTheFilesLeavesTheDirectory(): void
    {
        self::assertSame(RefusalAftermath::UninstalledFilesLeft, RefusalAftermath::of(
            PluginTransition::Uninstall,
            self::refusal(LifecycleStep::Files),
            self::row(PluginState::Deactivated),
            null,
        ));
    }

    public function testAnUnreadableRegistryMakesTheStateUnknown(): void
    {
        $unreadable = new PluginRegistryUnreadable('faqplugins cannot be read');

        self::assertSame(RefusalAftermath::StateUnknown, RefusalAftermath::of(
            PluginTransition::Activate,
            self::refusal(LifecycleStep::Hook),
            $unreadable,
            null,
        ));
        self::assertSame(RefusalAftermath::StateUnknown, RefusalAftermath::of(
            PluginTransition::Activate,
            self::refusal(LifecycleStep::Hook),
            self::row(PluginState::Installed),
            $unreadable,
        ));
    }

    private static function refusal(LifecycleStep $step): Refusal
    {
        return new Refusal($step, 'detail');
    }

    private static function row(PluginState $state): InstalledPlugin
    {
        return new InstalledPlugin(
            'Sample',
            '1.0.0',
            $state,
            new PluginTimestamps('2026-12-13T10:00:00+00:00', '2026-12-13T10:00:00+00:00'),
            '',
            str_repeat('a', 64),
            0,
        );
    }
}
