<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use phpMyFAQ\Configuration;
use phpMyFAQ\Configuration\ConfigurationRepository;
use phpMyFAQ\Database\PdoSqlite;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(PluginSettings::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginSettingsTest extends TestCase
{
    use PluginRegistrationsTestTrait;
    use TestDatabaseTrait;

    private function registrations(): PluginRegistrations
    {
        return new PluginRegistrations(
            manifest: $this->manifest('DemoPlugin', PluginCapability::Settings),
            settings: [
                new PluginSetting('wordsPerMinute', '200', 'plugin.demo-plugin.wordsPerMinute', PluginSettingType::Number),
                new PluginSetting('showBadge', 'true', 'plugin.demo-plugin.showBadge', PluginSettingType::Toggle),
            ],
        );
    }

    /**
     * @return list<string> the stored configuration keys of the demo plugin, read from the database
     */
    private function storedKeys(Configuration $configuration): array
    {
        $names = array_map(
            static fn(\stdClass $row): string => (string) $row->config_name,
            new ConfigurationRepository($configuration)->fetchAll(),
        );

        return array_values(array_filter(
            $names,
            static fn(string $name): bool => str_starts_with($name, 'plugin.demo-plugin.'),
        ));
    }

    /**
     * @return list<string> every stored configuration key
     */
    private function allStoredKeys(Configuration $configuration): array
    {
        $keys = array_map(
            static fn(\stdClass $row): string => (string) $row->config_name,
            new ConfigurationRepository($configuration)->fetchAll(),
        );
        sort($keys);

        return $keys;
    }

    private function throwingConfiguration(): Configuration
    {
        $configuration = new Configuration($this->connectToTestDatabaseCopy(new PdoSqlite()));
        $configuration->getAll();

        return $configuration;
    }

    private function blockWrites(Configuration $configuration, string $event): void
    {
        $configuration->getDb()->query(sprintf(
            "CREATE TRIGGER block_%s BEFORE %s ON faqconfig BEGIN SELECT RAISE(ABORT, 'blocked by the test'); END",
            strtolower($event),
            $event,
        ));
    }

    public function testStorageKeyCarriesThePluginPrefix(): void
    {
        self::assertSame('plugin.demo-plugin.wordsPerMinute', PluginSettings::storageKey('demo-plugin', 'wordsPerMinute'));
    }

    public function testDefaultsAreWrittenOnInstall(): void
    {
        $configuration = $this->createTestConfiguration();
        $settings = new PluginSettings($configuration);

        self::assertTrue($settings->installDefaults($this->registrations()));

        self::assertSame('200', $settings->get('demo-plugin', 'wordsPerMinute'));
        self::assertSame('true', $settings->get('demo-plugin', 'showBadge'));
        self::assertEqualsCanonicalizing(
            ['plugin.demo-plugin.wordsPerMinute', 'plugin.demo-plugin.showBadge'],
            $this->storedKeys($configuration),
        );
    }

    public function testInstallingAgainKeepsAValueTheAdministratorChanged(): void
    {
        $configuration = $this->createTestConfiguration();
        $settings = new PluginSettings($configuration);
        $settings->installDefaults($this->registrations());

        self::assertTrue($settings->save('demo-plugin', 'wordsPerMinute', '350'));
        self::assertTrue($settings->installDefaults($this->registrations()));

        self::assertSame('350', $settings->get('demo-plugin', 'wordsPerMinute'));
    }

    public function testInstallingAgainKeepsAnEmptyValueTheAdministratorSaved(): void
    {
        $configuration = $this->createTestConfiguration();
        $settings = new PluginSettings($configuration);
        $settings->installDefaults($this->registrations());
        $settings->save('demo-plugin', 'wordsPerMinute', '');

        self::assertTrue($settings->installDefaults($this->registrations()));

        self::assertSame('', $settings->get('demo-plugin', 'wordsPerMinute'));
        self::assertSame('', new PluginSettings(new Configuration($configuration->getDb()))->get(
            'demo-plugin',
            'wordsPerMinute',
        ));
    }

    public function testSaveCreatesASettingThatWasNeverInstalled(): void
    {
        $configuration = $this->createTestConfiguration();
        $settings = new PluginSettings($configuration);

        self::assertNull($settings->get('demo-plugin', 'lastRun'));
        self::assertTrue($settings->save('demo-plugin', 'lastRun', '2026-12-13'));
        self::assertSame('2026-12-13', $settings->get('demo-plugin', 'lastRun'));
        self::assertSame('2026-12-13', new PluginSettings(new Configuration($configuration->getDb()))->get(
            'demo-plugin',
            'lastRun',
        ));
    }

    public function testAToggleIsReturnedAsAStringNotAsABoolean(): void
    {
        $configuration = $this->createTestConfiguration();
        $settings = new PluginSettings($configuration);
        $settings->save('demo-plugin', 'showBadge', 'false');

        self::assertSame('false', $settings->get('demo-plugin', 'showBadge'));
    }

    public function testValuesAreTrimmedLikeThePluginContextDoes(): void
    {
        $configuration = $this->createTestConfiguration();
        $settings = new PluginSettings($configuration);
        $manifest = $this->manifest('DemoPlugin', PluginCapability::Settings);
        $context = new DatabasePluginContext($configuration, $manifest, new \Monolog\Logger('test'));

        $settings->save('demo-plugin', 'a', "  padded \n");
        $context->saveSetting('b', "  padded \n");
        $settings->save('demo-plugin', 'a', "  again \n");

        self::assertSame('padded', $context->setting('b'));
        self::assertSame($context->setting('b'), $settings->get('demo-plugin', 'b'));
        self::assertSame('again', $settings->get('demo-plugin', 'a'));
        self::assertSame('again', new PluginSettings(new Configuration($configuration->getDb()))->get(
            'demo-plugin',
            'a',
        ));
    }

    public function testADefaultIsTrimmedWhenItIsWritten(): void
    {
        $configuration = $this->createTestConfiguration();
        $settings = new PluginSettings($configuration);

        $settings->installDefaults(new PluginRegistrations(
            manifest: $this->manifest('DemoPlugin', PluginCapability::Settings),
            settings: [new PluginSetting('padded', "  5 \n", 'plugin.demo-plugin.padded')],
        ));

        self::assertSame('5', $settings->get('demo-plugin', 'padded'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function hostileNames(): iterable
    {
        yield 'core key as plugin slug' => ['main.administrationMail', 'x'];
        yield 'core key as key' => ['demo-plugin', '../main.administrationMail'];
        yield 'dotted slug reaches a neighbour' => ['demo.plugin', 'x'];
        yield 'empty slug' => ['', 'x'];
        yield 'empty key' => ['demo-plugin', ''];
        yield 'key starting with a digit' => ['demo-plugin', '1x'];
        yield 'key with a quote' => ['demo-plugin', "x'; DROP TABLE faqconfig; --"];
        yield 'key with a line break' => ['demo-plugin', "x\n"];
        yield 'key of 65 characters' => ['demo-plugin', 'a' . str_repeat('b', 64)];
        yield 'upper-case slug' => ['DemoPlugin', 'x'];
        yield 'slug of 130 characters' => [str_repeat('a', 130), 'x'];
        yield 'slug with a space' => ['demo plugin', 'x'];
    }

    #[DataProvider('hostileNames')]
    public function testAnInvalidSlugOrKeyNeverReadsOrWrites(string $slug, string $key): void
    {
        $configuration = $this->createTestConfiguration();
        $settings = new PluginSettings($configuration);
        $before = $this->allStoredKeys($configuration);
        $mail = $configuration->get('main.administrationMail');

        self::assertNull($settings->get($slug, $key));
        self::assertFalse($settings->save($slug, $key, 'pwned'));
        self::assertSame($mail, $configuration->get('main.administrationMail'));
        self::assertSame($before, $this->allStoredKeys($configuration));
    }

    public function testNoCallReachesACoreKeyOrAnotherPluginsKey(): void
    {
        $configuration = $this->createTestConfiguration();
        $settings = new PluginSettings($configuration);
        $settings->save('other-plugin', 'secret', 'theirs');
        $mail = $configuration->get('main.administrationMail');

        // The prefix "plugin." is always put in front: a core key can only be named by a plugin
        // that has the slug "main" and a key below it.
        self::assertNull($settings->get('main', 'administrationMail'));
        self::assertTrue($settings->save('main', 'administrationMail', 'pwned'));

        self::assertSame($mail, $configuration->get('main.administrationMail'));
        self::assertSame('pwned', $configuration->get('plugin.main.administrationMail'));
        self::assertNull($settings->get('demo-plugin', 'secret'));
        self::assertSame('theirs', $settings->get('other-plugin', 'secret'));
    }

    public function testAFailingInsertReturnsFalseAndDoesNotThrow(): void
    {
        $configuration = $this->throwingConfiguration();
        $this->blockWrites($configuration, 'INSERT');
        $settings = new PluginSettings($configuration);

        self::assertFalse($settings->save('demo-plugin', 'x', '1'));
        self::assertFalse($settings->installDefaults($this->registrations()));
        self::assertNull($settings->get('demo-plugin', 'x'));
    }

    public function testAFailingUpdateReturnsFalseAndKeepsTheStoredValue(): void
    {
        $configuration = $this->throwingConfiguration();
        $settings = new PluginSettings($configuration);
        $settings->save('demo-plugin', 'x', '1');
        $this->blockWrites($configuration, 'UPDATE');

        self::assertFalse($settings->save('demo-plugin', 'x', '2'));
        self::assertSame('1', new PluginSettings(new Configuration($configuration->getDb()))->get('demo-plugin', 'x'));
    }

    public function testAFailureWritesTheRemainingDefaultsOnTheNextRun(): void
    {
        $configuration = $this->throwingConfiguration();
        $settings = new PluginSettings($configuration);
        $settings->save('demo-plugin', 'wordsPerMinute', '300');
        $configuration->getDb()->query(
            "CREATE TRIGGER block_badge BEFORE INSERT ON faqconfig WHEN NEW.config_name = 'plugin.demo-plugin.showBadge' BEGIN SELECT RAISE(ABORT, 'blocked by the test'); END",
        );

        self::assertFalse($settings->installDefaults($this->registrations()));
        self::assertNull($settings->get('demo-plugin', 'showBadge'));

        $configuration->getDb()->query('DROP TRIGGER block_badge');

        self::assertTrue($settings->installDefaults($this->registrations()));
        self::assertSame('300', $settings->get('demo-plugin', 'wordsPerMinute'));
        self::assertSame('true', $settings->get('demo-plugin', 'showBadge'));
    }

    /**
     * @return iterable<string, array{mixed, string|null}>
     */
    public static function storedValues(): iterable
    {
        yield 'never written' => [null, null];
        yield 'a string' => ['200', '200'];
        yield 'a number' => [200, '200'];
        yield 'true' => [true, 'true'];
        yield 'false' => [false, 'false'];
        yield 'a list' => [['a'], null];
    }

    #[DataProvider('storedValues')]
    public function testAValueIsReturnedAsTheStringThePluginStored(mixed $stored, ?string $expected): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('get')->willReturn($stored);

        $this->assertSame($expected, new PluginSettings($configuration)->get('demo-plugin', 'words'));
    }

    public function testAReadThatThrowsIsNullAndNeverThrows(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('get')->willThrowException(new \RuntimeException('database is gone'));

        $this->assertNull(new PluginSettings($configuration)->get('demo-plugin', 'words'));
    }
}
