<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use FilesystemIterator;
use ParseError;
use phpMyFAQ\Command\PluginCreateCommand;
use phpMyFAQ\Command\PluginHashCommand;
use phpMyFAQ\Command\PluginListCommand;
use phpMyFAQ\Command\PluginTransitionCommand;
use phpMyFAQ\Controller\Frontend\PluginAssetController;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use SplFileInfo;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * docs/plugins.md is the contract for plugin authors and operators: it must name every capability,
 * every registrar method, every template extension point, every plugin console command and every
 * manifest key, its links must resolve, its PHP examples must parse, nothing of the plugin API v1
 * may be left outside the migration guide, and it must not call the plugin system experimental.
 */
#[CoversNothing]
final class PluginDocumentationTest extends TestCase
{
    private const string MIGRATION_SECTION = '## 14.11 Migrating a plugin from API v1';

    /** Names of the plugin API v1 that may only appear in the migration guide. */
    private const array V1_NAMES = [
        'PluginInterface',
        'PluginConfigurationInterface',
        'registerEvents',
        'getPluginVersion',
        'getTranslationsPath',
        'getStylesheets',
        'getScripts',
        'getDependencies',
        'scheduler.register_tasks',
        'RegisterTasksEvent',
    ];

    private static function docsDirectory(): string
    {
        return dirname(PMF_ROOT_DIR) . '/docs';
    }

    private static function documentation(): string
    {
        return (string) file_get_contents(self::docsDirectory() . '/plugins.md');
    }

    /** The document with every run of white space as one blank, so a phrase may wrap. */
    private static function prose(): string
    {
        return (string) preg_replace('/\s+/', ' ', self::documentation());
    }

    /**
     * The document split at its level-two headings: heading line => text up to the next one.
     *
     * @return array<string, string>
     */
    private static function sections(): array
    {
        $parts = preg_split('/^(?=## )/m', self::documentation());
        $sections = [];
        foreach ($parts === false ? [] : $parts as $part) {
            $heading = strtok($part, "\n");
            $sections[$heading === false ? '' : $heading] = $part;
        }

        return $sections;
    }

    private static function section(string $heading): string
    {
        return self::sections()[$heading] ?? '';
    }

    /**
     * The anchor MkDocs (Python-Markdown's toc extension) gives a heading.
     */
    private static function anchorOf(string $heading): string
    {
        $text = (string) preg_replace('/`([^`]*)`/', '$1', $heading);
        $text = strtolower(trim((string) preg_replace('/[^\w\s-]/', '', $text)));

        return (string) preg_replace('/[-\s]+/', '-', $text);
    }

    /**
     * @return list<string>
     */
    private static function anchorsOf(string $markdown): array
    {
        $anchors = [];
        // Headings inside fenced code blocks are no headings
        $withoutCode = (string) preg_replace('/^```.*?^```/ms', '', $markdown);
        preg_match_all('/^#{1,6} (.+)$/m', $withoutCode, $matches);
        foreach ($matches[1] as $heading) {
            $anchors[] = self::anchorOf($heading);
        }

        return $anchors;
    }

    /**
     * Fails with a message that names what is missing instead of dumping the whole document.
     */
    private function assertMentions(string $needle, string $text, string $message): void
    {
        $this->assertStringContainsString($needle, $text, $message);
    }

    public function testThePluginSystemIsNoLongerCalledExperimental(): void
    {
        $this->assertStringNotContainsString(
            'experimental',
            strtolower(self::documentation()),
            'docs/plugins.md calls something "experimental"; the plugin system is stable since 4.3.',
        );
    }

    /** @return array<string, array{string}> */
    public static function capabilities(): array
    {
        $capabilities = [];
        foreach (PluginCapability::cases() as $capability) {
            $capabilities[$capability->value] = [$capability->value];
        }

        return $capabilities;
    }

    #[DataProvider('capabilities')]
    public function testEveryCapabilityIsDocumented(string $capability): void
    {
        $this->assertMentions(
            '`' . $capability . '`',
            self::documentation(),
            sprintf('The capability `%s` is not documented: add it to the table of section 14.3.', $capability),
        );
    }

    /** @return array<string, array{string}> */
    public static function registrarMethods(): array
    {
        $methods = [];
        foreach (new ReflectionClass(PluginRegistrar::class)->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (!$method->isConstructor()) {
                $methods[$method->getName()] = [$method->getName()];
            }
        }

        return $methods;
    }

    #[DataProvider('registrarMethods')]
    public function testEveryRegistrarMethodIsDocumented(string $method): void
    {
        $this->assertMentions(
            '`' . $method . '(',
            self::documentation(),
            sprintf('PluginRegistrar::%s() is not documented: add it to section 14.3.', $method),
        );
    }

    /** @return array<string, array{string}> */
    public static function requiredSections(): array
    {
        return [
            'manifest' => ['## 14.2 The manifest'],
            'lifecycle' => ['## 14.4 Lifecycle'],
            'template points' => ['## 14.6 Template extension points'],
            'security' => ['## 14.8 Security model'],
            'migration guide' => [self::MIGRATION_SECTION],
        ];
    }

    #[DataProvider('requiredSections')]
    public function testARequiredSectionExists(string $heading): void
    {
        $this->assertArrayHasKey($heading, self::sections(), sprintf('The heading "%s" is missing.', $heading));
    }

    /** @return array<string, array{string}> */
    public static function templateExtensionPoints(): array
    {
        $points = [];
        foreach (TemplateExtensionPoint::cases() as $point) {
            $points[$point->value] = [$point->value];
        }

        return $points;
    }

    #[DataProvider('templateExtensionPoints')]
    public function testEveryTemplateExtensionPointIsDocumented(string $point): void
    {
        $this->assertMentions(
            '`' . $point . '`',
            self::section('## 14.6 Template extension points'),
            sprintf('The template extension point `%s` is missing in the table of section 14.6.', $point),
        );
    }

    /**
     * A new plugin command class in bin/console fails this test until it is added to
     * consoleCommands() and documented.
     */
    public function testBinConsoleRegistersOnlyTheKnownPluginCommandClasses(): void
    {
        $console = (string) file_get_contents(dirname(PMF_ROOT_DIR) . '/bin/console');
        preg_match_all('/new (Plugin\w*Command)\(/', $console, $matches);
        $registered = array_values(array_unique($matches[1]));
        sort($registered);

        $this->assertSame(
            ['PluginCreateCommand', 'PluginHashCommand', 'PluginListCommand', 'PluginTransitionCommand'],
            $registered,
            'bin/console registers another plugin command class: add it to consoleCommands() of this test and to section 14.1.2.',
        );
    }

    /**
     * The names of the plugin commands bin/console registers.
     *
     * @return array<string, array{string}>
     */
    public static function consoleCommands(): array
    {
        $names = [];
        foreach ([PluginCreateCommand::class, PluginHashCommand::class, PluginListCommand::class] as $class) {
            foreach (new ReflectionClass($class)->getAttributes(AsCommand::class) as $attribute) {
                $names[] = $attribute->newInstance()->name;
            }
        }

        foreach (PluginTransition::cases() as $transition) {
            $names[] = 'phpmyfaq:plugin:' . $transition->value;
        }

        $commands = [];
        foreach ($names as $name) {
            $commands[$name] = [$name];
        }

        return $commands;
    }

    #[DataProvider('consoleCommands')]
    public function testEveryPluginConsoleCommandIsDocumented(string $command): void
    {
        $this->assertStringStartsWith('phpmyfaq:plugin:', $command);
        $this->assertMentions(
            $command,
            self::section('## 14.1 Installing and managing plugins'),
            sprintf('The command %s is missing in the table of section 14.1.2.', $command),
        );
    }

    /**
     * Every key the generator writes and every key of a bundled plugin.json.
     *
     * @return array<string, array{string}>
     */
    public static function manifestKeys(): array
    {
        /** @var array<string, mixed> $generated */
        $generated = json_decode(PluginSkeleton::forName('Example')->manifest([]), associative: true);
        $keys = array_keys($generated);
        foreach (['HelloWorld', 'ReadingTime', 'EnhancedExample'] as $plugin) {
            $file = PMF_ROOT_DIR . '/content/plugins/' . $plugin . '/plugin.json';
            /** @var array<string, mixed> $bundled */
            $bundled = json_decode((string) file_get_contents($file), associative: true);
            $keys = [...$keys, ...array_keys($bundled)];
        }

        $data = [];
        foreach (array_unique($keys) as $key) {
            $data[$key] = [$key];
        }

        return $data;
    }

    #[DataProvider('manifestKeys')]
    public function testEveryManifestKeyIsDocumented(string $key): void
    {
        $this->assertSame(
            1,
            preg_match('/^\\| `' . preg_quote($key, '/') . '` +\\|/m', self::section('## 14.2 The manifest')),
            sprintf('The manifest key `%s` has no row in the table of section 14.2.', $key),
        );
    }

    /**
     * Each size limit is stated once, so no second mention can go stale; every size in the
     * document is one of these limits.
     */
    public function testItStatesEachSizeLimitOnceWithTheValueOfTheCode(): void
    {
        $expected = [
            (PluginFileHashes::MAX_BYTES / 1_048_576) . ' MiB',
            (PluginAssetController::MAX_ASSET_BYTES / 1_048_576) . ' MiB',
            (PluginManifest::MAX_FILE_BYTES / 1024) . ' KiB',
        ];
        preg_match_all('/\b\d[\d,.]* [KMG]iB\b/', self::prose(), $matches);
        $stated = $matches[0];
        sort($expected);
        sort($stated);

        $this->assertSame(
            $expected,
            $stated,
            'docs/plugins.md states other sizes than PluginFileHashes::MAX_BYTES, '
            . 'PluginAssetController::MAX_ASSET_BYTES and PluginManifest::MAX_FILE_BYTES, each once.',
        );
    }

    public function testTheManifestTableStatesTheVersionLimitOfTheCode(): void
    {
        $this->assertSame(
            1,
            preg_match(
                '/^\\| `version` +\\|[^\n]*\bat most ' . PluginManifest::VERSION_MAX_LENGTH . ' characters\b/m',
                self::section('## 14.2 The manifest'),
            ),
            sprintf(
                'The row of `version` in section 14.2 must say "at most %d characters" (PluginManifest::VERSION_MAX_LENGTH).',
                PluginManifest::VERSION_MAX_LENGTH,
            ),
        );
    }

    public function testTheManifestTableStatesTheRangeLimitOfTheCode(): void
    {
        foreach (['phpmyfaq', 'requires'] as $key) {
            $this->assertSame(
                1,
                preg_match(
                    '/^\\| `' . $key . '` +\\|[^\n]*\bat most ' . PluginManifest::RANGE_MAX_LENGTH . ' characters\b/m',
                    self::section('## 14.2 The manifest'),
                ),
                sprintf(
                    'The row of `%s` in section 14.2 must say "at most %d characters" (PluginManifest::RANGE_MAX_LENGTH).',
                    $key,
                    PluginManifest::RANGE_MAX_LENGTH,
                ),
            );
        }
    }

    public function testItStatesTheEntryLimitOnceWithTheValueOfTheCode(): void
    {
        $this->assertSame(
            1,
            substr_count(self::prose(), number_format(PluginFileHashes::MAX_ENTRIES) . ' files and directories'),
            sprintf(
                'State "%s files and directories" once, in section 14.2.',
                number_format(PluginFileHashes::MAX_ENTRIES),
            ),
        );
        preg_match_all('/\b\d{1,3}(?:,\d{3})+\b/', self::prose(), $matches);
        $this->assertSame(
            [number_format(PluginFileHashes::MAX_ENTRIES)],
            array_values(array_unique($matches[0])),
            'Another large number than PluginFileHashes::MAX_ENTRIES is stated in docs/plugins.md.',
        );
    }

    public function testEveryCountOfLoadFailuresIsTheValueOfTheCode(): void
    {
        $this->assertSame(
            3,
            PluginLoadFailures::MAX_LOAD_FAILURES,
            'Update every "three ... in a row" in docs/plugins.md.',
        );
        preg_match_all('/\b(\w+) (?:times|failures) in a row\b/', self::prose(), $matches);

        $this->assertNotSame(
            [],
            $matches[1],
            'docs/plugins.md does not say after how many load failures a plugin is deactivated.',
        );
        foreach ($matches[1] as $count) {
            $this->assertSame('three', $count, 'docs/plugins.md states another number of load failures than three.');
        }
    }

    /** @return array<string, array{string}> */
    public static function assetExtensions(): array
    {
        $extensions = [];
        foreach (array_keys(PluginAssetPath::CONTENT_TYPES) as $extension) {
            $extensions[$extension] = [$extension];
        }

        return $extensions;
    }

    #[DataProvider('assetExtensions')]
    public function testEveryServedAssetTypeIsDocumented(string $extension): void
    {
        $this->assertMentions(
            '`.' . $extension . '`',
            self::section('## 14.3 The entry class and the registrar'),
            sprintf('The served asset type `.%s` is missing in section 14.3.4.', $extension),
        );
    }

    public function testItTellsNginxUsersWhichRulesToAdd(): void
    {
        foreach ([
            'location ^~ /content/plugins/',
            'location ~* ^/content/(core|upgrades|plugins|user/attachments)(/|$)',
            'location ^~ /plugin/',
        ] as $rule) {
            $this->assertMentions(
                $rule,
                self::documentation(),
                sprintf('The nginx rule "%s" is missing in section 14.1.4.', $rule),
            );
        }
    }

    public function testTranslationKeysAreDocumentedWithTheSlug(): void
    {
        $this->assertMentions(
            'plugin.<slug>.<key>',
            self::documentation(),
            'The key format plugin.<slug>.<key> is not documented.',
        );
        preg_match_all('/plugin\.[A-Z][A-Za-z]+\.[a-z]\w*/', self::documentation(), $matches);
        $this->assertSame([], $matches[0], 'Translation keys use the slug, not the plugin name.');
    }

    public function testItLinksTheEventCatalogue(): void
    {
        $this->assertMentions(
            '(events.md)',
            self::documentation(),
            'Section 14.5 has to link the event catalogue (events.md).',
        );
        $this->assertFileExists(self::docsDirectory() . '/events.md');
    }

    public function testItStatesTheLimitOfChecksums(): void
    {
        $this->assertMentions(
            'do not protect against a malicious author',
            self::prose(),
            'Section 14.8 has to state that the checksums do not protect against a malicious author.',
        );
    }

    public function testTheBundledPluginsNamedInTheDocumentationExist(): void
    {
        foreach (['HelloWorld', 'ReadingTime', 'EnhancedExample'] as $plugin) {
            $this->assertMentions(
                $plugin,
                self::documentation(),
                sprintf('The bundled plugin %s is not named.', $plugin),
            );
            $this->assertFileExists(PMF_ROOT_DIR . '/content/plugins/' . $plugin . '/plugin.json');
        }
    }

    /** @return array<string, array{string}> */
    public static function v1Names(): array
    {
        $names = [];
        foreach (self::V1_NAMES as $name) {
            $names[$name] = [$name];
        }

        return $names;
    }

    #[DataProvider('v1Names')]
    public function testNamesOfTheApiV1AppearOnlyInTheMigrationGuide(string $name): void
    {
        foreach (self::sections() as $heading => $text) {
            if ($heading === self::MIGRATION_SECTION) {
                continue;
            }

            $this->assertStringNotContainsString(
                $name,
                $text,
                sprintf('The API v1 name "%s" appears in "%s"; move it into the migration guide.', $name, $heading),
            );
        }
    }

    /** @return array<string, array{string}> */
    public static function phpExamples(): array
    {
        preg_match_all('/^```php\n(.*?)^```/ms', self::documentation(), $matches);

        $examples = [];
        foreach ($matches[1] as $index => $code) {
            $examples['example ' . ($index + 1)] = [$code];
        }

        return $examples;
    }

    /**
     * An example is a file, a list of statements or the members of a class.
     */
    #[DataProvider('phpExamples')]
    public function testEveryPhpExampleParses(string $code): void
    {
        $candidates = str_starts_with($code, '<?php')
            ? [$code]
            : ["<?php\n" . $code, "<?php\nclass DocumentationExample\n{\n" . $code . "\n}\n"];

        $errors = [];
        foreach ($candidates as $candidate) {
            try {
                token_get_all($candidate, TOKEN_PARSE);

                $this->addToAssertionCount(1);

                return;
            } catch (ParseError $parseError) {
                $errors[] = $parseError->getMessage() . ' on line ' . $parseError->getLine();
            }
        }

        $this->fail("The example does not parse:\n" . $code . "\n" . implode("\n", $errors));
    }

    /**
     * Links of docs/plugins.md to its own headings and to other chapters.
     *
     * @return array<string, array{string}>
     */
    public static function outgoingLinks(): array
    {
        preg_match_all('/\]\(([^)\s]+)\)/', self::documentation(), $matches);

        $links = [];
        foreach (array_unique($matches[1]) as $link) {
            if (preg_match('/^(https?:|mailto:)/', $link) !== 1) {
                $links[$link] = [$link];
            }
        }

        return $links;
    }

    #[DataProvider('outgoingLinks')]
    public function testEveryLinkResolves(string $link): void
    {
        [$file, $anchor] = array_pad(explode('#', $link, 2), 2, '');
        $target = $file === '' ? self::docsDirectory() . '/plugins.md' : self::docsDirectory() . '/' . $file;

        $this->assertFileExists($target);
        if ($anchor !== '') {
            $this->assertContains($anchor, self::anchorsOf((string) file_get_contents($target)), $link);
        }
    }

    /**
     * Links of the other chapters to a heading of docs/plugins.md.
     *
     * @return array<string, array{string, string}>
     */
    public static function incomingLinks(): array
    {
        $links = [];
        foreach (glob(self::docsDirectory() . '/*.md') ?: [] as $file) {
            preg_match_all('/\]\(plugins\.md#([^)\s]+)\)/', (string) file_get_contents($file), $matches);
            foreach ($matches[1] as $anchor) {
                $links[basename($file) . ' -> #' . $anchor] = [basename($file), $anchor];
            }
        }

        return $links;
    }

    #[DataProvider('incomingLinks')]
    public function testEveryLinkIntoTheChapterResolves(string $file, string $anchor): void
    {
        $this->assertContains($anchor, self::anchorsOf(self::documentation()), $file);
    }

    public function testTheSectionsTheSourceCodeRefersToExist(): void
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            PMF_ROOT_DIR . '/src/phpMyFAQ',
            FilesystemIterator::SKIP_DOTS,
        ));

        $titles = [];
        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            preg_match_all(
                '/"([^"]+)" in docs\/plugins\.md/',
                (string) file_get_contents($file->getPathname()),
                $matches,
            );
            $titles = [...$titles, ...$matches[1]];
        }

        $this->assertNotSame([], $titles);
        foreach (array_unique($titles) as $title) {
            $this->assertSame(
                1,
                preg_match('/^#{2,4} [\d.]+ ' . preg_quote($title, '/') . '$/m', self::documentation()),
                sprintf(
                    'The source code refers to the section "%s" of docs/plugins.md, which has no such heading.',
                    $title,
                ),
            );
        }
    }
}
