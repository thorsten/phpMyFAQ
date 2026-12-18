<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use InvalidArgumentException;
use phpMyFAQ\Setup\Migration\MigrationInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(PluginRegistrar::class)]
#[CoversClass(PluginRegistrations::class)]
#[CoversClass(PluginPermission::class)]
#[CoversClass(PluginSetting::class)]
#[CoversClass(PluginSettingType::class)]
#[CoversClass(UndeclaredCapability::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginRegistrarTest extends TestCase
{
    /**
     * @param list<string> $capabilities
     */
    private function registrar(array $capabilities): PluginRegistrar
    {
        return new PluginRegistrar(PluginManifest::fromArray([
            'name' => 'ReadingTime',
            'version' => '2.0.0',
            'phpmyfaq' => '>=4.3',
            'entry' => 'phpMyFAQ\\Plugin\\ReadingTime\\ReadingTimePlugin',
            'capabilities' => $capabilities,
        ], '/srv/plugins/ReadingTime'), $this->createStub(PluginContext::class));
    }

    public function testItKeepsTheManifestAndTheContextOfItsPlugin(): void
    {
        $manifest = PluginManifest::fromArray([
            'name' => 'ReadingTime',
            'version' => '2.0.0',
            'phpmyfaq' => '>=4.3',
            'entry' => 'phpMyFAQ\\Plugin\\ReadingTime\\ReadingTimePlugin',
        ], '/srv/plugins/ReadingTime');
        $context = $this->createStub(PluginContext::class);

        $registrar = new PluginRegistrar($manifest, $context);

        $this->assertSame($context, $registrar->context());
        $this->assertSame($manifest, $registrar->registrations()->manifest);
    }

    public function testNothingIsRegisteredAtFirst(): void
    {
        $registrations = $this->registrar([])->registrations();

        $this->assertSame([], $registrations->migrations);
        $this->assertSame([], $registrations->permissions);
        $this->assertSame([], $registrations->settings);
    }

    public function testDeclaredRegistrationsAreCollectedInOrder(): void
    {
        $registrar = $this->registrar(['migrations', 'permissions', 'settings']);
        $first = $this->createStub(MigrationInterface::class);
        $second = $this->createStub(MigrationInterface::class);
        $permission = new PluginPermission('reading-time', 'manage', 'Manage the reading time');
        $setting = new PluginSetting('wordsPerMinute', '200', 'readingTimeWordsPerMinute', PluginSettingType::Number);

        $registrar->addMigration($first);
        $registrar->addMigration($second);
        $registrar->addPermission($permission);
        $registrar->addSetting($setting);
        $registrations = $registrar->registrations();

        $this->assertSame([$first, $second], $registrations->migrations);
        $this->assertSame([$permission], $registrations->permissions);
        $this->assertSame([$setting], $registrations->settings);
    }

    public function testASnapshotDoesNotChangeAfterwards(): void
    {
        $registrar = $this->registrar(['settings']);
        $snapshot = $registrar->registrations();

        try {
            $registrar->addSetting(new PluginSetting('wordsPerMinute', '200', 'readingTimeWordsPerMinute'));
            $this->fail('A late registration was accepted.');
        } catch (PluginException) {
            $this->assertSame([], $snapshot->settings);
            $this->assertSame([], $registrar->registrations()->settings);
        }
    }

    /**
     * @return iterable<string, array{callable(PluginRegistrar): void, string}>
     */
    public static function undeclaredCalls(): iterable
    {
        yield 'migration' => [
            static function (PluginRegistrar $registrar): void {
                $registrar->addMigration(new class implements MigrationInterface {
                    public function getVersion(): string
                    {
                        return '1.0.0';
                    }

                    public function getDependencies(): array
                    {
                        return [];
                    }

                    public function getDescription(): string
                    {
                        return '';
                    }

                    public function up(\phpMyFAQ\Setup\Migration\Operations\OperationRecorder $recorder): void {}

                    public function down(\phpMyFAQ\Setup\Migration\Operations\OperationRecorder $recorder): void {}

                    public function isReversible(): bool
                    {
                        return true;
                    }
                });
            },
            'migrations',
        ];
        yield 'permission' => [
            static fn(PluginRegistrar $registrar) => $registrar->addPermission(new PluginPermission(
                'reading-time',
                'manage',
            )),
            'permissions',
        ];
        yield 'setting' => [
            static fn(PluginRegistrar $registrar) => $registrar->addSetting(new PluginSetting(
                'wordsPerMinute',
                '200',
                'readingTimeWordsPerMinute',
            )),
            'settings',
        ];
    }

    /**
     * @param callable(PluginRegistrar): void $call
     */
    #[DataProvider('undeclaredCalls')]
    public function testACallForAnUndeclaredCapabilityIsRefused(callable $call, string $capability): void
    {
        $registrar = $this->registrar([]);

        try {
            $call($registrar);
            $this->fail('The registration was accepted.');
        } catch (UndeclaredCapability $undeclaredCapability) {
            $this->assertStringContainsString('"ReadingTime"', $undeclaredCapability->getMessage());
            $this->assertStringContainsString('"' . $capability . '"', $undeclaredCapability->getMessage());
        }

        $this->assertEquals(
            new PluginRegistrations($registrar->registrations()->manifest),
            $registrar->registrations(),
        );
    }

    public function testAPermissionOfAnotherPluginIsRefused(): void
    {
        $this->expectException(PluginException::class);
        $this->expectExceptionMessage('plugin.other.manage');

        $this->registrar(['permissions'])->addPermission(new PluginPermission('other', 'manage'));
    }

    /**
     * "reading-time-pro" starts with "reading-time" but is another plugin's namespace.
     */
    public function testAPermissionOfAPluginWithALongerSlugIsRefused(): void
    {
        $this->expectException(PluginException::class);
        $this->expectExceptionMessage('plugin.reading-time-pro.manage');

        $this->registrar(['permissions'])->addPermission(new PluginPermission('reading-time-pro', 'manage'));
    }

    public function testTheSamePermissionOrSettingCannotBeRegisteredTwice(): void
    {
        $registrar = $this->registrar(['permissions', 'settings']);
        $registrar->addPermission(new PluginPermission('reading-time', 'manage'));
        $registrar->addSetting(new PluginSetting('wordsPerMinute', '200', 'readingTimeWordsPerMinute'));

        try {
            $registrar->addPermission(new PluginPermission('reading-time', 'manage'));
            $this->fail('The permission was accepted twice.');
        } catch (PluginException $pluginException) {
            $this->assertStringContainsString('plugin.reading-time.manage', $pluginException->getMessage());
        }

        $this->expectException(PluginException::class);
        $this->expectExceptionMessage('wordsPerMinute');
        $registrar->addSetting(new PluginSetting('wordsPerMinute', '250', 'readingTimeWordsPerMinute'));
    }

    public function testAPermissionKnowsItsRightName(): void
    {
        $permission = new PluginPermission('reading-time', 'manage', 'Manage the reading time');

        $this->assertSame('plugin.reading-time.manage', $permission->rightName());
        $this->assertSame('Manage the reading time', $permission->description);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidPermissions(): iterable
    {
        yield 'plugin in camel case' => ['ReadingTime', 'manage'];
        yield 'plugin with a dot' => ['reading.time', 'manage'];
        yield 'plugin with a trailing newline' => ["reading-time\n", 'manage'];
        yield 'empty key' => ['reading-time', ''];
        yield 'key with a dot' => ['reading-time', 'faq.edit'];
        yield 'key in upper case' => ['reading-time', 'Manage'];
        yield 'key with a trailing newline' => ['reading-time', "manage\n"];
        yield 'right name longer than the column' => ['reading-time', str_repeat('k', 40)];
    }

    #[DataProvider('invalidPermissions')]
    public function testAnInvalidPermissionCannotBeBuilt(string $plugin, string $key): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PluginPermission($plugin, $key);
    }

    public function testASettingDefaultsToText(): void
    {
        $setting = new PluginSetting('greeting', 'Hello', 'helloWorldGreeting');

        $this->assertSame(PluginSettingType::Text, $setting->type);
        $this->assertSame('greeting', $setting->key);
        $this->assertSame('Hello', $setting->default);
        $this->assertSame('helloWorldGreeting', $setting->labelKey);
    }

    public function testASettingWithAnInvalidKeyOrLabelCannotBeBuilt(): void
    {
        try {
            new PluginSetting('words per minute', '200', 'readingTimeWordsPerMinute');
            $this->fail('The key was accepted.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->assertStringContainsString('words per minute', $invalidArgumentException->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        new PluginSetting('wordsPerMinute', '200', '');
    }

    public function testASettingKeyWithATrailingNewlineCannotBeBuilt(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PluginSetting("wordsPerMinute\n", '200', 'readingTimeWordsPerMinute');
    }
}
