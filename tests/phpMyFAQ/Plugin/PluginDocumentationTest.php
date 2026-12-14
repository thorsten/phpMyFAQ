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

    public function testThePluginSystemIsNoLongerCalledExperimental(): void
    {
        $this->assertStringNotContainsStringIgnoringCase('experimental', self::documentation());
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
        $this->assertStringContainsString('`' . $capability . '`', self::documentation());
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
        $this->assertStringContainsString('`' . $method . '(', self::documentation());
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
        $this->assertArrayHasKey($heading, self::sections());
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
        $this->assertStringContainsString('`' . $point . '`', self::section('## 14.6 Template extension points'));
    }

    /**
     * The plugin commands bin/console registers. A new plugin command class in bin/console fails
     * this test until it is added here and documented.
     *
     * @return array<string, array{string}>
     */
    public static function consoleCommands(): array
    {
        $console = (string) file_get_contents(dirname(PMF_ROOT_DIR) . '/bin/console');
        preg_match_all('/new (Plugin\w*Command)\(/', $console, $matches);
        $registered = array_values(array_unique($matches[1]));
        sort($registered);
        self::assertSame(
            ['PluginCreateCommand', 'PluginHashCommand', 'PluginListCommand', 'PluginTransitionCommand'],
            $registered,
            'bin/console registers another plugin command class: add it to PluginDocumentationTest.',
        );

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
        $this->assertStringContainsString($command, self::documentation());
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
        $this->assertMatchesRegularExpression(
            '/^\\| `' . preg_quote($key, '/') . '` +\\|/m',
            self::section('## 14.2 The manifest'),
        );
    }

    public function testItStatesTheLimitsOfTheCode(): void
    {
        $documentation = self::documentation();

        $this->assertStringContainsString(number_format(PluginFileHashes::MAX_ENTRIES) . ' ', $documentation);
        $this->assertStringContainsString((PluginFileHashes::MAX_BYTES / 1_048_576) . ' MiB', $documentation);
        $this->assertStringContainsString(
            (PluginAssetController::MAX_ASSET_BYTES / 1_048_576) . ' MiB',
            $documentation,
        );
        $this->assertStringContainsString((PluginManifest::MAX_FILE_BYTES / 1024) . ' KiB', $documentation);
        $this->assertSame(
            3,
            PluginLoadFailures::MAX_LOAD_FAILURES,
            'Update "three times in a row" in docs/plugins.md.',
        );
        $this->assertStringContainsString('three times in a row', self::prose());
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
        $this->assertStringContainsString('`.' . $extension . '`', self::documentation());
    }

    public function testItTellsNginxUsersWhichRulesToAdd(): void
    {
        $this->assertStringContainsString('location ^~ /content/plugins/', self::documentation());
        $this->assertStringContainsString('location ~* ^/content/plugins(/|$)', self::documentation());
        $this->assertStringContainsString('location ^~ /plugin/', self::documentation());
    }

    public function testTranslationKeysAreDocumentedWithTheSlug(): void
    {
        $this->assertStringContainsString('plugin.<slug>.<key>', self::documentation());
        $this->assertDoesNotMatchRegularExpression('/plugin\.[A-Z][A-Za-z]+\.[a-z]/', self::documentation());
    }

    public function testItLinksTheEventCatalogue(): void
    {
        $this->assertStringContainsString('(events.md)', self::documentation());
        $this->assertFileExists(self::docsDirectory() . '/events.md');
    }

    public function testItStatesTheLimitOfChecksums(): void
    {
        $this->assertStringContainsString('do not protect against a malicious author', self::prose());
    }

    public function testTheBundledPluginsNamedInTheDocumentationExist(): void
    {
        foreach (['HelloWorld', 'ReadingTime', 'EnhancedExample'] as $plugin) {
            $this->assertStringContainsString($plugin, self::documentation());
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

            $this->assertStringNotContainsString($name, $text, sprintf('"%s" appears in "%s".', $name, $heading));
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
            $this->assertMatchesRegularExpression(
                '/^#{2,4} [\d.]+ ' . preg_quote($title, '/') . '$/m',
                self::documentation(),
                sprintf('The source code refers to the section "%s" of docs/plugins.md.', $title),
            );
        }
    }
}
