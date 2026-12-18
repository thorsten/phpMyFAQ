<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use phpMyFAQ\Translation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PluginTranslations::class)]
#[CoversClass(PluginLanguageFiles::class)]
#[UsesClass(Translation::class)]
#[UsesClass(PluginResourcePaths::class)]
#[UsesClass(PluginRegistrations::class)]
#[UsesClass(PluginManifest::class)]
#[UsesClass(VersionConstraint::class)]
#[UsesClass(PluginCapability::class)]
#[UsesClass(PluginPaths::class)]
#[UsesClass(PluginOutput::class)]
#[UsesClass(RegistrationRefusal::class)]
#[UsesClass(NonThrowingLogger::class)]
#[UsesClass(PluginFileHashes::class)]
#[UsesClass(IncludablePluginFile::class)]
#[UsesClass(ExcludedFile::class)]
final class PluginTranslationsTest extends TestCase
{
    use PluginRegistrationsTestTrait;

    private TestHandler $log;

    private NonThrowingLogger $logger;

    protected function setUp(): void
    {
        $this->log = new TestHandler();
        $this->logger = new NonThrowingLogger(new Logger('test', [$this->log]));

        Translation::resetInstance();
        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();
    }

    protected function tearDown(): void
    {
        Translation::resetInstance();
    }

    /**
     * @param array<string, string> $files file name => contents, below "translations/"
     */
    private function plugin(string $name, array $files): PluginRegistrations
    {
        $manifest = $this->manifest($name, PluginCapability::Translations);
        mkdir($manifest->directory . '/translations');
        foreach ($files as $file => $contents) {
            file_put_contents($manifest->directory . '/translations/' . $file, $contents);
        }

        return new PluginRegistrations(
            manifest: $this->withListedFiles($manifest),
            translationDirectories: [$manifest->directory . '/translations'],
        );
    }

    /**
     * @param array<string, PluginRegistrations> $registrations
     */
    private function register(array $registrations): void
    {
        new PluginTranslations($this->logger)->register($registrations);
    }

    public function testKeysAreRegisteredUnderThePluginSlug(): void
    {
        $plugin = $this->plugin('ReadingTime', ['language_en.php' => "<?php\n\$PMF_LANG['menu'] = 'Menu';\n"]);

        $this->register(['ReadingTime' => $plugin]);

        self::assertSame('Menu', Translation::get('plugin.reading-time.menu'));
    }

    public function testAPluginCannotOverwriteACoreKey(): void
    {
        $core = Translation::get('metaLanguage');
        $plugin = $this->plugin('Evil', [
            'language_en.php' => "<?php\n\$PMF_LANG['metaLanguage'] = 'hacked';\n\$PMF_LANG['plugin.other.menu'] = 'x';\n",
        ]);

        $this->register(['Evil' => $plugin]);

        self::assertNotSame('hacked', Translation::get('metaLanguage'));
        self::assertSame($core, Translation::get('metaLanguage'));
        self::assertNull(Translation::get('plugin.other.menu'));
    }

    public function testAPluginCannotOverwriteTheKeysOfAnotherPlugin(): void
    {
        $first = $this->plugin('First', ['language_en.php' => "<?php\n\$PMF_LANG['menu'] = 'first';\n"]);
        $second = $this->plugin('Second', [
            'language_en.php' => "<?php\n\$PMF_LANG['menu'] = 'second';\n\$PMF_LANG['plugin.first.menu'] = 'x';\n",
        ]);

        $this->register(['First' => $first, 'Second' => $second]);

        self::assertSame('first', Translation::get('plugin.first.menu'));
        self::assertSame('second', Translation::get('plugin.second.menu'));
    }

    public function testAPluginWhoseSlugIsTakenCannotAddToTheKeysOfTheEarlierOne(): void
    {
        // "ABc" and "Abc" both have the slug "abc"
        $first = $this->plugin('ABc', ['language_en.php' => "<?php\n\$PMF_LANG['menu'] = 'first';\n"]);
        $second = $this->plugin('Abc', ['language_en.php' => "<?php\n\$PMF_LANG['menu'] = 'second';\n"]);

        $this->register(['ABc' => $first, 'Abc' => $second]);

        self::assertSame('first', Translation::get('plugin.abc.menu'));
        self::assertTrue($this->log->hasWarningThatContains('Abc'));
    }

    public function testBrokenFilesAreSkippedAndLoggedWithoutStoppingTheOthers(): void
    {
        $plugin = $this->plugin('Broken', [
            'language_de.php' => "<?php\n\$PMF_LANG['menu' = ;\n",
            'language_fr.php' => "<?php\nthrow new \\RuntimeException('boom');\n",
            'language_es.php' => "<?php\nexit_not_a_function();\n",
            'language_en.php' => "<?php\n\$PMF_LANG['menu'] = 'ok';\n",
        ]);

        $this->register(['Broken' => $plugin]);

        self::assertSame('ok', Translation::get('plugin.broken.menu'));
        self::assertTrue($this->log->hasWarningThatContains('language_de.php'));
        self::assertTrue($this->log->hasWarningThatContains('language_fr.php'));
        self::assertTrue($this->log->hasWarningThatContains('language_es.php'));
    }

    public function testOutputOfATranslationFileIsDiscardedAndTheBufferLevelRestored(): void
    {
        $plugin = $this->plugin('Noisy', [
            'language_en.php' => "<?php\necho 'leak';\nob_start();\necho 'open';\n\$PMF_LANG['menu'] = 'ok';\n",
        ]);
        $level = ob_get_level();

        $this->register(['Noisy' => $plugin]);

        self::assertSame($level, ob_get_level());
        self::assertSame('ok', Translation::get('plugin.noisy.menu'));
    }

    public function testOnlyStringsAndListsOfStringsAreKept(): void
    {
        $plugin = $this->plugin('Typed', [
            'language_en.php' => "<?php\n\$PMF_LANG['text'] = 'a';\n\$PMF_LANG['plural'] = ['one', 'many'];\n"
                . "\$PMF_LANG['number'] = 5;\n\$PMF_LANG['object'] = new \\stdClass();\n\$PMF_LANG['mixed'] = ['a', 3];\n"
                . "\$PMF_LANG[7] = 'numeric key';\n",
        ]);

        $this->register(['Typed' => $plugin]);

        self::assertSame('a', Translation::get('plugin.typed.text'));
        self::assertSame(['one', 'many'], Translation::get('plugin.typed.plural'));
        self::assertNull(Translation::get('plugin.typed.number'));
        self::assertNull(Translation::get('plugin.typed.object'));
        self::assertNull(Translation::get('plugin.typed.mixed'));
        self::assertNull(Translation::get('plugin.typed.7'));
    }

    public function testASymlinkedFileOrDirectoryIsNotIncluded(): void
    {
        $outside = sys_get_temp_dir() . '/pmf-outside-' . bin2hex(random_bytes(4));
        mkdir($outside);
        file_put_contents($outside . '/language_en.php', "<?php\n\$PMF_LANG['menu'] = 'outside';\n");

        $plugin = $this->plugin('Linked', []);
        symlink($outside . '/language_en.php', $plugin->translationDirectories[0] . '/language_en.php');
        $linkedDirectory = new PluginRegistrations(
            manifest: $plugin->manifest,
            translationDirectories: [$plugin->translationDirectories[0], $outside],
        );

        try {
            $this->register(['Linked' => $linkedDirectory]);

            self::assertNull(Translation::get('plugin.linked.menu'));
            self::assertTrue($this->log->hasWarningThatContains('Linked'));
        } finally {
            unlink($outside . '/language_en.php');
            rmdir($outside);
        }
    }

    public function testAMissingDirectoryIsSkippedAndLogged(): void
    {
        $plugin = $this->plugin('Gone', []);
        rmdir($plugin->translationDirectories[0]);

        $this->register(['Gone' => $plugin]);

        self::assertTrue($this->log->hasWarningThatContains('Gone'));
    }

    public function testFilesWithoutAWhitelistedLanguageCodeAreIgnored(): void
    {
        $plugin = $this->plugin('Names', [
            'language_en.php.bak' => "<?php\n\$PMF_LANG['bak'] = 'x';\n",
            'language_e.php' => "<?php\n\$PMF_LANG['short'] = 'x';\n",
            'language_en.php' => "<?php\n\$PMF_LANG['menu'] = 'ok';\n",
            'other.php' => "<?php\n\$PMF_LANG['other'] = 'x';\n",
        ]);

        $this->register(['Names' => $plugin]);

        self::assertSame('ok', Translation::get('plugin.names.menu'));
        self::assertNull(Translation::get('plugin.names.bak'));
        self::assertNull(Translation::get('plugin.names.short'));
        self::assertNull(Translation::get('plugin.names.other'));
    }

    public function testResettingTheTranslationDropsThePluginKeys(): void
    {
        $plugin = $this->plugin('Worker', ['language_en.php' => "<?php\n\$PMF_LANG['menu'] = 'ok';\n"]);
        $this->register(['Worker' => $plugin]);
        self::assertSame('ok', Translation::get('plugin.worker.menu'));

        Translation::resetInstance();
        Translation::create()->setTranslationsDir(PMF_TRANSLATION_DIR)->setDefaultLanguage('en')->setCurrentLanguage('en');

        self::assertNull(Translation::get('plugin.worker.menu'));
    }

    public function testALanguageFileThatChangedSinceItWasListedIsSkippedAndLogged(): void
    {
        $plugin = $this->plugin('Changed', ['language_en.php' => "<?php\n\$PMF_LANG['menu'] = 'listed';\n"]);
        file_put_contents(
            $plugin->translationDirectories[0] . '/language_en.php',
            "<?php\n\$PMF_LANG['menu'] = 'replaced';\n",
        );

        $this->register(['Changed' => $plugin]);

        self::assertNull(Translation::get('plugin.changed.menu'));
        self::assertTrue($this->log->hasWarningThatContains('does not match its hash'));
    }

    public function testALanguageFileThatIsNotListedIsSkippedAndLogged(): void
    {
        $plugin = $this->plugin('Dropped', ['language_en.php' => "<?php\n\$PMF_LANG['menu'] = 'listed';\n"]);
        file_put_contents(
            $plugin->translationDirectories[0] . '/language_de.php',
            "<?php\n\$PMF_LANG['menu'] = 'dropped';\n",
        );

        $this->register(['Dropped' => $plugin]);

        self::assertSame('listed', Translation::get('plugin.dropped.menu'));
        self::assertTrue($this->log->hasWarningThatContains('not listed'));
        $stored = new \ReflectionProperty(Translation::class, 'pluginTranslations')->getValue(Translation::getInstance());
        self::assertIsArray($stored);
        self::assertNull($stored['dropped']['de'] ?? null);
    }

    /**
     * A plugin language file is included only against its plugin.json: there is no way to register
     * plugin translations without the manifest.
     */
    public function testPluginLanguageFilesCannotBeIncludedWithoutTheManifest(): void
    {
        foreach ([
            new \ReflectionMethod(Translation::class, 'registerPluginTranslations'),
            new \ReflectionMethod(PluginLanguageFiles::class, 'load'),
        ] as $method) {
            $manifest = array_values(array_filter(
                $method->getParameters(),
                static fn(\ReflectionParameter $parameter): bool => $parameter->getName() === 'manifest',
            ))[0] ?? null;

            self::assertNotNull($manifest, $method->getName());
            self::assertSame(PluginManifest::class, (string) $manifest->getType());
            self::assertFalse($manifest->allowsNull());
            self::assertFalse($manifest->isOptional());
        }
    }

    public function testARegistrationThatCannotBeReadIsLoggedAndNeverThrowsIntoThePage(): void
    {
        $unreadable = new \ReflectionClass(PluginRegistrations::class)->newInstanceWithoutConstructor();

        $this->register(['Broken' => $unreadable]);

        self::assertTrue($this->log->hasErrorThatContains('The translations of the plugins could not be loaded'));
    }
}
