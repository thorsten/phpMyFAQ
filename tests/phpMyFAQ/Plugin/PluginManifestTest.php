<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(PluginManifest::class)]
#[CoversClass(InvalidManifest::class)]
#[CoversClass(PluginCapability::class)]
#[UsesClass(VersionConstraint::class)]
final class PluginManifestTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir() . '/pmf-manifest-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/ReadingTime', 0o777, true);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);

        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function data(array $overrides = []): array
    {
        return [
            'name' => 'ReadingTime',
            'version' => '2.0.0',
            'description' => 'Shows the estimated reading time of an FAQ.',
            'author' => 'phpMyFAQ Team',
            'phpmyfaq' => '>=4.3 <5.0',
            'entry' => 'phpMyFAQ\\Plugin\\ReadingTime\\ReadingTimePlugin',
            'requires' => ['OtherPlugin' => '^1.2'],
            'capabilities' => ['subscribers', 'settings'],
            'files' => ['ReadingTimePlugin.php' => 'sha256:' . str_repeat('a', 64)],
            ...$overrides,
        ];
    }

    private function directory(): string
    {
        return $this->root . '/ReadingTime';
    }

    /**
     * plugin.json is read for every active plugin in every request: the case check must stay
     * linear. Comparing every key with every earlier one takes seconds for the largest block.
     */
    public function testTheLargestFilesBlockIsCheckedInLinearTime(): void
    {
        $files = [];
        for ($i = 0; $i < 20_000; ++$i) {
            $files[sprintf('lib/dir%d/File%d.php', intdiv($i, 100), $i)] = 'sha256:' . str_repeat('a', 64);
        }

        $start = hrtime(true);
        $manifest = PluginManifest::fromArray(self::data(['files' => $files]), $this->directory());
        $seconds = (hrtime(true) - $start) / 1e9;

        $this->assertCount(20_000, $manifest->files);
        $this->assertLessThan(1.0, $seconds, 'The files block was not checked in linear time.');
    }

    public function testAValidManifestIsRead(): void
    {
        $manifest = PluginManifest::fromArray(self::data(), $this->directory() . '/');

        $this->assertSame('ReadingTime', $manifest->name);
        $this->assertSame('2.0.0', $manifest->version);
        $this->assertSame('Shows the estimated reading time of an FAQ.', $manifest->description);
        $this->assertSame('phpMyFAQ Team', $manifest->author);
        $this->assertSame('>=4.3 <5.0', $manifest->phpMyFaqRange);
        $this->assertSame('phpMyFAQ\\Plugin\\ReadingTime\\ReadingTimePlugin', $manifest->entry);
        $this->assertSame($this->directory(), $manifest->directory);
        $this->assertSame(['OtherPlugin' => '^1.2'], $manifest->requires);
        $this->assertSame([PluginCapability::Subscribers, PluginCapability::Settings], $manifest->capabilities);
        $this->assertSame(['ReadingTimePlugin.php' => 'sha256:' . str_repeat('a', 64)], $manifest->files);
    }

    public function testOptionalKeysDefaultToEmpty(): void
    {
        $data = self::data();
        unset($data['description'], $data['author'], $data['requires'], $data['capabilities'], $data['files']);

        $manifest = PluginManifest::fromArray($data, $this->directory());

        $this->assertSame('', $manifest->description);
        $this->assertSame('', $manifest->author);
        $this->assertSame([], $manifest->requires);
        $this->assertSame([], $manifest->capabilities);
        $this->assertSame([], $manifest->files);
    }

    public function testTheSlugIsTheNameInLowerKebabCase(): void
    {
        $this->assertSame('reading-time', PluginManifest::fromArray(self::data(), $this->directory())->slug());
        $this->assertSame('hello-world2', PluginManifest::slugOf('HelloWorld2'));
        $this->assertSame('faqtools', PluginManifest::slugOf('FAQTools'));
    }

    public function testItKnowsItsDeclaredCapabilities(): void
    {
        $manifest = PluginManifest::fromArray(self::data(), $this->directory());

        $this->assertTrue($manifest->declares(PluginCapability::Settings));
        $this->assertFalse($manifest->declares(PluginCapability::Routes));
    }

    public function testItKnowsWhichPhpMyFaqVersionsItSupports(): void
    {
        $manifest = PluginManifest::fromArray(self::data(), $this->directory());

        $this->assertTrue($manifest->supports('4.3.0-dev'));
        $this->assertTrue($manifest->supports('4.4.1'));
        $this->assertFalse($manifest->supports('4.2.5'));
        $this->assertFalse($manifest->supports('5.0.0'));
    }

    public function testItLocatesItsEntryFileAndNamespace(): void
    {
        $manifest = PluginManifest::fromArray(self::data(), $this->directory());

        $this->assertSame($this->directory() . '/ReadingTimePlugin.php', $manifest->entryFile());
        $this->assertSame('phpMyFAQ\\Plugin\\ReadingTime\\', $manifest->namespacePrefix());
    }

    /**
     * Review Focus 3: a manifest that is valid JSON but hostile must not become an object.
     *
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function refusedManifests(): iterable
    {
        yield 'name with a path' => [['name' => '../x'], 'name'];
        yield 'name in lower case' => [['name' => 'readingtime'], 'name'];
        yield 'version with a leading zero' => [['version' => '01.0.0'], 'version'];
        yield 'version segment with a leading zero' => [['version' => '1.00.0'], 'version'];
        yield 'version segment of ten digits' => [['version' => '1.0.1234567890'], 'version'];
        yield 'file with a newline in its name' => [['files' => ["a\nb.php" => 'sha256:' . str_repeat('a', 64)]], 'files'];
        yield 'file with a control character in its name' => [
            ['files' => ["a\x1bb.php" => 'sha256:' . str_repeat('a', 64)]],
            'files',
        ];
        yield 'file with a DEL in its name' => [['files' => ["a\x7fb.php" => 'sha256:' . str_repeat('a', 64)]], 'files'];
        yield 'the manifest listed in other case' => [['files' => ['PLUGIN.JSON' => 'sha256:' . str_repeat('a', 64)]], 'files'];
        yield 'name that is empty' => [['name' => ''], 'name'];
        yield 'name with a slash' => [['name' => 'Reading/Time'], 'name'];
        yield 'name with a dot' => [['name' => 'Reading.Time'], 'name'];
        yield 'name with a trailing newline' => [['name' => "ReadingTime\n"], 'name'];
        yield 'name with a NUL byte' => [['name' => "ReadingTime\0"], 'name'];
        yield 'name too long' => [['name' => 'R' . str_repeat('a', 64)], 'name'];
        yield 'name with a blank' => [['name' => 'Reading Time'], 'name'];
        yield 'name that is not a string' => [['name' => 7], 'name'];
        yield 'name that differs from the directory' => [['name' => 'OtherName'], 'directory'];
        yield 'version without patch level' => [['version' => '2.0'], 'version'];
        yield 'version that is a word' => [['version' => 'latest'], 'version'];
        // "plugin.reading-time.1.0.0-" is 26 characters; 25 more exceed the 50 of faqmigrations.version
        yield 'version too long for a migration record' => [
            ['version' => '1.0.0-' . str_repeat('a', 25)],
            'too long',
        ];
        yield 'missing range' => [['phpmyfaq' => ''], 'phpmyfaq'];
        yield 'range that cannot be evaluated' => [['phpmyfaq' => '>= 4.3'], 'phpmyfaq'];
        yield 'entry outside the plugin namespace' => [['entry' => 'phpMyFAQ\\Configuration'], 'entry'];
        yield 'entry in the namespace of another plugin' => [
            ['entry' => 'phpMyFAQ\\Plugin\\OtherPlugin\\OtherPlugin'],
            'entry',
        ];
        yield 'entry in a sub-namespace' => [['entry' => 'phpMyFAQ\\Plugin\\ReadingTime\\Sub\\Entry'], 'entry'];
        yield 'entry with a leading backslash' => [
            ['entry' => '\\phpMyFAQ\\Plugin\\ReadingTime\\ReadingTimePlugin'],
            'entry',
        ];
        yield 'entry with a trailing newline' => [
            ['entry' => "phpMyFAQ\\Plugin\\ReadingTime\\ReadingTimePlugin\n"],
            'entry',
        ];
        yield 'entry in the namespace of a name that only starts like the plugin' => [
            ['entry' => 'phpMyFAQ\\Plugin\\ReadingTimeEvil\\Entry'],
            'entry',
        ];
        yield 'entry in the global namespace' => [['entry' => 'ReadingTimePlugin'], 'entry'];
        yield 'entry that is empty' => [['entry' => ''], 'entry'];
        yield 'entry that is a path' => [['entry' => 'phpMyFAQ\\Plugin\\ReadingTime\\..\\x'], 'entry'];
        yield 'entry that is not a string' => [['entry' => ['x']], 'entry'];
        yield 'version that is not a string' => [['version' => 2], 'version'];
        yield 'version with a trailing newline' => [['version' => "2.0.0\n"], 'version'];
        yield 'range that is not a string' => [['phpmyfaq' => ['>=4.3']], 'phpmyfaq'];
        yield 'author that is not a string' => [['author' => 7], 'author'];
        yield 'requires that is a string' => [['requires' => 'OtherPlugin'], 'requires'];
        yield 'requires with a constraint that is not a string' => [['requires' => ['OtherPlugin' => 1]], 'requires'];
        yield 'capabilities that are a string' => [['capabilities' => 'routes'], 'capabilities'];
        yield 'capability that is not a string' => [['capabilities' => [1]], 'capabilities'];
        yield 'files that are a string' => [['files' => 'x.php'], 'files'];
        yield 'file that is empty' => [['files' => ['' => 'sha256:' . str_repeat('a', 64)]], 'files'];
        yield 'file with a NUL byte' => [['files' => ["x\0.php" => 'sha256:' . str_repeat('a', 64)]], 'files'];
        yield 'file with a numeric name' => [['files' => ['7' => 'sha256:' . str_repeat('a', 64)]], 'files'];
        yield 'hash that is not a string' => [['files' => ['x.php' => 1]], 'files'];
        yield 'hash with a trailing newline' => [['files' => ['x.php' => 'sha256:' . str_repeat('a', 64) . "\n"]], 'files'];
        yield 'hash that is too long' => [['files' => ['x.php' => 'sha256:' . str_repeat('a', 65)]], 'files'];
        yield 'description that is not a string' => [['description' => ['x']], 'description'];
        yield 'requires that is a list' => [['requires' => ['OtherPlugin']], 'requires'];
        yield 'requires with an invalid plugin name' => [['requires' => ['../x' => '^1.0']], 'requires'];
        yield 'requires itself' => [['requires' => ['ReadingTime' => '^1.0']], 'requires'];
        yield 'requires with an invalid constraint' => [['requires' => ['OtherPlugin' => 'any']], 'requires'];
        yield 'unknown capability' => [['capabilities' => ['subscribers', 'kernel']], 'capabilities'];
        yield 'capability listed twice' => [['capabilities' => ['routes', 'routes']], 'capabilities'];
        yield 'capabilities that are a map' => [['capabilities' => ['routes' => true]], 'capabilities'];
        yield 'file above the plugin directory' => [['files' => ['../x.php' => 'sha256:' . str_repeat('a', 64)]], 'files'];
        yield 'file with a parent segment inside' => [
            ['files' => ['src/../../x.php' => 'sha256:' . str_repeat('a', 64)]],
            'files',
        ];
        yield 'absolute file' => [['files' => ['/etc/passwd' => 'sha256:' . str_repeat('a', 64)]], 'files'];
        yield 'file with a backslash' => [['files' => ['src\\x.php' => 'sha256:' . str_repeat('a', 64)]], 'files'];
        yield 'file with a drive letter' => [['files' => ['C:/x.php' => 'sha256:' . str_repeat('a', 64)]], 'files'];
        yield 'file with an empty segment' => [['files' => ['src//x.php' => 'sha256:' . str_repeat('a', 64)]], 'files'];
        yield 'file with a current-directory segment' => [
            ['files' => ['./x.php' => 'sha256:' . str_repeat('a', 64)]],
            'files',
        ];
        yield 'the manifest lists itself' => [['files' => ['plugin.json' => 'sha256:' . str_repeat('a', 64)]], 'files'];
        yield 'hash with another algorithm' => [['files' => ['x.php' => 'md5:' . str_repeat('a', 32)]], 'files'];
        yield 'hash that is too short' => [['files' => ['x.php' => 'sha256:abc']], 'files'];
        yield 'hash in upper case' => [['files' => ['x.php' => 'sha256:' . str_repeat('A', 64)]], 'files'];
        yield 'files that are a list' => [['files' => ['x.php']], 'files'];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('refusedManifests')]
    public function testAHostileOrBrokenManifestIsRefused(array $overrides, string $namedKey): void
    {
        try {
            PluginManifest::fromArray(self::data($overrides), $this->directory());
            $this->fail('The manifest was accepted.');
        } catch (InvalidManifest $invalidManifest) {
            $message = $invalidManifest->getMessage();
            if (in_array($namedKey, self::FIELDS, strict: true)) {
                // the first manifest key a message quotes is the offending one
                $this->assertSame($namedKey, self::firstFieldIn($message), $message);
            } else {
                $this->assertStringContainsString($namedKey, $message);
            }
        }
    }

    private const array FIELDS = [
        'name', 'version', 'description', 'author', 'phpmyfaq', 'entry', 'requires', 'capabilities', 'files',
    ];

    private static function firstFieldIn(string $message): ?string
    {
        $matches = [];

        return preg_match('/"(' . implode('|', self::FIELDS) . ')"/', $message, $matches) === 1 ? $matches[1] : null;
    }

    public function testNameAndVersionMayFillAMigrationRecordExactly(): void
    {
        // "plugin.reading-time.1.0.0-" plus 24 characters is exactly 50
        $manifest = PluginManifest::fromArray(self::data(['version' => '1.0.0-' . str_repeat('a', 24)]), $this->directory());

        $this->assertSame(50, strlen('plugin.' . $manifest->slug() . '.' . $manifest->version));
    }

    public function testAVersionMayFillTheVersionColumnExactly(): void
    {
        mkdir($this->root . '/Ab');
        $version = '1.0.0-' . str_repeat('a', 26);

        $manifest = PluginManifest::fromArray(
            self::data(['name' => 'Ab', 'entry' => 'phpMyFAQ\\Plugin\\Ab\\AbPlugin', 'version' => $version]),
            $this->root . '/Ab',
        );

        $this->assertSame(PluginManifest::VERSION_MAX_LENGTH, strlen($manifest->version));
        $this->assertSame(32, PluginManifest::VERSION_MAX_LENGTH);
    }

    public function testAVersionLongerThanTheVersionColumnIsRefused(): void
    {
        mkdir($this->root . '/Ab');
        $version = '1.0.0-' . str_repeat('a', 27);

        $this->expectException(InvalidManifest::class);
        $this->expectExceptionMessage(sprintf(
            'Plugin "Ab": "version" has 33 characters; the plugin registry stores at most %d.',
            PluginManifest::VERSION_MAX_LENGTH,
        ));

        PluginManifest::fromArray(
            self::data(['name' => 'Ab', 'entry' => 'phpMyFAQ\\Plugin\\Ab\\AbPlugin', 'version' => $version]),
            $this->root . '/Ab',
        );
    }

    public function testARangeMayFillTheRangeLimitExactly(): void
    {
        $range = str_repeat('>=4.3 ', 21) . '<5';

        $manifest = PluginManifest::fromArray(
            self::data(['phpmyfaq' => $range, 'requires' => ['OtherPlugin' => $range]]),
            $this->directory(),
        );

        $this->assertSame(128, PluginManifest::RANGE_MAX_LENGTH);
        $this->assertSame(PluginManifest::RANGE_MAX_LENGTH, strlen($manifest->phpMyFaqRange));
        $this->assertSame($range, $manifest->requires['OtherPlugin']);
    }

    public function testARangeLongerThanTheLimitIsRefused(): void
    {
        $this->expectException(InvalidManifest::class);
        $this->expectExceptionMessage(sprintf(
            'Plugin "ReadingTime": "phpmyfaq" has 129 characters; a version constraint may have at most %d.',
            PluginManifest::RANGE_MAX_LENGTH,
        ));

        PluginManifest::fromArray(self::data(['phpmyfaq' => str_repeat('>=4.3 ', 21) . '<50']), $this->directory());
    }

    public function testARequiredRangeLongerThanTheLimitIsRefused(): void
    {
        $this->expectException(InvalidManifest::class);
        $this->expectExceptionMessage('"requires" has 129 characters');

        PluginManifest::fromArray(
            self::data(['requires' => ['OtherPlugin' => str_repeat('>=4.3 ', 21) . '<50']]),
            $this->directory(),
        );
    }

    public function testAManifestIsReadFromItsFile(): void
    {
        file_put_contents($this->directory() . '/plugin.json', json_encode(self::data(), JSON_THROW_ON_ERROR));

        $manifest = PluginManifest::fromFile($this->directory() . '/plugin.json');

        $this->assertSame('ReadingTime', $manifest->name);
        $this->assertSame($this->directory(), $manifest->directory);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function brokenFiles(): iterable
    {
        yield 'a JSON list' => ['["a", "b"]', 'JSON object'];
        yield 'an empty list' => ['[]', 'JSON object'];
        yield 'a number' => ['7', 'JSON object'];
        yield 'null' => ['null', 'JSON object'];
        yield 'an empty file' => ['', 'JSON'];
        yield 'broken JSON' => ['{"name": ', 'JSON'];
        yield 'nesting beyond the depth limit' => [str_repeat('[', 40) . str_repeat(']', 40), 'JSON'];
        yield 'a file beyond the size limit' => [
            '{"description": "' . str_repeat('x', PluginManifest::MAX_FILE_BYTES) . '"}',
            'too large',
        ];
    }

    #[DataProvider('brokenFiles')]
    public function testAFileThatIsNotAUsableManifestIsRefused(string $contents, string $namedProblem): void
    {
        file_put_contents($this->directory() . '/plugin.json', $contents);

        try {
            PluginManifest::fromFile($this->directory() . '/plugin.json');
            $this->fail('The file was accepted.');
        } catch (InvalidManifest $invalidManifest) {
            $this->assertStringContainsString($namedProblem, $invalidManifest->getMessage());
        }
    }

    public function testAManifestFileInAnotherDirectoryIsRefused(): void
    {
        mkdir($this->root . '/Other');
        file_put_contents($this->root . '/Other/plugin.json', json_encode(self::data(), JSON_THROW_ON_ERROR));

        $this->expectException(InvalidManifest::class);
        $this->expectExceptionMessage('directory');

        PluginManifest::fromFile($this->root . '/Other/plugin.json');
    }

    public function testTheRangesAreStoredNormalised(): void
    {
        $manifest = PluginManifest::fromArray(
            self::data(['phpmyfaq' => ">=4.3\n<5.0 ", 'requires' => ['OtherPlugin' => "  ^1.2\t"]]),
            $this->directory(),
        );

        $this->assertSame('>=4.3 <5.0', $manifest->phpMyFaqRange);
        $this->assertSame(['OtherPlugin' => '^1.2'], $manifest->requires);
    }

    public function testARefusalDoesNotEchoControlCharacters(): void
    {
        try {
            PluginManifest::fromArray(
                self::data(['files' => ["a\nb\x1b[31m.php" => 'sha256:' . str_repeat('a', 64)]]),
                $this->directory(),
            );
            $this->fail('The manifest was accepted.');
        } catch (InvalidManifest $invalidManifest) {
            $this->assertStringContainsString('"files"', $invalidManifest->getMessage());
            $this->assertStringContainsString('control character', $invalidManifest->getMessage());
            $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0a-\x1f\x7f]/', $invalidManifest->getMessage());
        }
    }

    public function testAFileThatIsNotNamedPluginJsonIsRefused(): void
    {
        file_put_contents($this->directory() . '/evil.txt', json_encode(self::data(), JSON_THROW_ON_ERROR));

        $this->expectException(InvalidManifest::class);
        $this->expectExceptionMessage('plugin.json');

        PluginManifest::fromFile($this->directory() . '/evil.txt');
    }

    public function testASerializedManifestCannotBeRevivedWithTamperedValues(): void
    {
        $manifest = PluginManifest::fromArray(self::data(), $this->directory());
        $tampered = str_replace('s:11:"ReadingTime"', 's:4:"../x"', serialize($manifest));
        $this->assertStringContainsString('../x', $tampered);

        $this->expectException(InvalidManifest::class);
        unserialize($tampered);
    }

    public function testAnUntamperedSerializedManifestIsRefusedToo(): void
    {
        $this->expectException(InvalidManifest::class);
        unserialize(serialize(PluginManifest::fromArray(self::data(), $this->directory())));
    }

    /**
     * Core\Error::errorHandler turns every warning into an ErrorException, so the read must not warn.
     *
     * @param callable(): void $body
     */
    private function withThrowingErrorHandler(callable $body): void
    {
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });

        try {
            $body();
        } finally {
            restore_error_handler();
        }
    }

    private function skipWhenRoot(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('chmod has no effect for root.');
        }
    }

    public function testAnUnreadableManifestFileIsRefusedWithoutAWarning(): void
    {
        $this->skipWhenRoot();
        $file = $this->directory() . '/plugin.json';
        file_put_contents($file, json_encode(self::data(), JSON_THROW_ON_ERROR));
        chmod($file, 0);

        try {
            $this->withThrowingErrorHandler(function () use ($file): void {
                try {
                    PluginManifest::fromFile($file);
                    $this->fail('The manifest was accepted.');
                } catch (InvalidManifest $invalidManifest) {
                    $this->assertStringContainsString('cannot be read', $invalidManifest->getMessage());
                }
            });
        } finally {
            chmod($file, 0o644);
        }
    }

    public function testADirectoryInPlaceOfTheManifestFileIsRefusedWithoutAWarning(): void
    {
        mkdir($this->directory() . '/plugin.json');

        $this->withThrowingErrorHandler(function (): void {
            $this->expectException(InvalidManifest::class);
            PluginManifest::fromFile($this->directory() . '/plugin.json');
        });
    }

    public function testAMissingFileIsRefusedWithoutAWarning(): void
    {
        $this->withThrowingErrorHandler(function (): void {
            $this->expectException(InvalidManifest::class);
            PluginManifest::fromFile($this->directory() . '/plugin.json');
        });
    }

    public function testTheHashOfAnUnreadableEntryFileRaisesNoWarning(): void
    {
        $this->skipWhenRoot();
        file_put_contents($this->directory() . '/plugin.json', json_encode(self::data(), JSON_THROW_ON_ERROR));
        $entry = $this->directory() . '/ReadingTimePlugin.php';
        file_put_contents($entry, '<?php // one');
        $manifest = PluginManifest::fromFile($this->directory() . '/plugin.json');
        chmod($entry, 0);

        try {
            $this->withThrowingErrorHandler(function () use ($manifest, $entry): void {
                $hash = $manifest->hash();
                chmod($entry, 0o644);
                unlink($entry);

                // an unreadable file counts as empty, like a missing one
                $this->assertSame($manifest->hash(), $hash);
            });
        } finally {
            if (is_file($entry)) {
                chmod($entry, 0o644);
            }
        }
    }

    public function testAMissingFileIsRefused(): void
    {
        $this->expectException(InvalidManifest::class);
        $this->expectExceptionMessage('not found');

        PluginManifest::fromFile($this->directory() . '/plugin.json');
    }

    public function testAFileThatIsNoJsonObjectIsRefused(): void
    {
        file_put_contents($this->directory() . '/plugin.json', '{"name": ');
        try {
            PluginManifest::fromFile($this->directory() . '/plugin.json');
            $this->fail('Broken JSON was accepted.');
        } catch (InvalidManifest $invalidManifest) {
            $this->assertStringContainsString('JSON', $invalidManifest->getMessage());
        }

        file_put_contents($this->directory() . '/plugin.json', '"a string"');
        $this->expectException(InvalidManifest::class);
        PluginManifest::fromFile($this->directory() . '/plugin.json');
    }

    public function testTheHashCoversTheManifestFileAndTheEntryFile(): void
    {
        file_put_contents($this->directory() . '/plugin.json', json_encode(self::data(), JSON_THROW_ON_ERROR));
        file_put_contents($this->directory() . '/ReadingTimePlugin.php', '<?php // one');
        $manifest = PluginManifest::fromFile($this->directory() . '/plugin.json');
        $hash = $manifest->hash();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
        $this->assertSame($hash, $manifest->hash());

        file_put_contents($this->directory() . '/ReadingTimePlugin.php', '<?php // two');
        $afterEntryChange = $manifest->hash();
        $this->assertNotSame($hash, $afterEntryChange);

        file_put_contents(
            $this->directory() . '/plugin.json',
            json_encode(self::data(['description' => 'changed']), JSON_THROW_ON_ERROR),
        );
        $this->assertNotSame(
            $afterEntryChange,
            PluginManifest::fromFile($this->directory() . '/plugin.json')->hash(),
        );
    }

    /**
     * Task 2.4 stored SHA-256 over the bytes of plugin.json, a NUL byte and the bytes of the entry
     * file. A different value would deactivate every installed plugin.
     */
    public function testTheHashIsComposedAsTheStoredHashesAre(): void
    {
        $json = json_encode(self::data(), JSON_THROW_ON_ERROR);
        file_put_contents($this->directory() . '/plugin.json', $json);
        file_put_contents($this->directory() . '/ReadingTimePlugin.php', '<?php // one');
        $expected = hash('sha256', $json . "\0" . '<?php // one');

        $this->assertSame($expected, PluginManifest::fromFile($this->directory() . '/plugin.json')->hash());
        $this->assertSame($expected, PluginManifest::fromArray(self::data(), $this->directory())->hash());
        $this->assertSame(
            $expected,
            PluginManifest::fromFile($this->directory() . '/plugin.json')->hashOfReadableFiles(),
        );
    }

    /**
     * plugin.json swapped after it was parsed must not change the hash: the stored hash vouches for
     * the "files" that were parsed, not for whatever lies on disk a moment later.
     */
    public function testTheHashCoversTheBytesOfPluginJsonThatWereParsed(): void
    {
        $json = json_encode(self::data(), JSON_THROW_ON_ERROR);
        file_put_contents($this->directory() . '/plugin.json', $json);
        file_put_contents($this->directory() . '/ReadingTimePlugin.php', '<?php // one');
        $manifest = PluginManifest::fromFile($this->directory() . '/plugin.json');

        file_put_contents(
            $this->directory() . '/plugin.json',
            json_encode(self::data(['description' => 'swapped']), JSON_THROW_ON_ERROR),
        );

        $this->assertSame(hash('sha256', $json . "\0" . '<?php // one'), $manifest->hash());
        $this->assertSame(hash('sha256', $json . "\0" . '<?php // one'), $manifest->hashOfReadableFiles());
    }

    public function testThereIsNoHashOfReadableFilesWhileTheEntryFileCannotBeRead(): void
    {
        file_put_contents($this->directory() . '/plugin.json', json_encode(self::data(), JSON_THROW_ON_ERROR));
        $manifest = PluginManifest::fromFile($this->directory() . '/plugin.json');

        $this->withThrowingErrorHandler(function () use ($manifest): void {
            $this->assertNull($manifest->hashOfReadableFiles());
            $this->assertNull(PluginManifest::fromArray(self::data(), $this->root . '/Gone/ReadingTime')->hashOfReadableFiles());
        });
    }

    public function testTheHashOfAManifestWithoutFilesOnDiskIsStillAHash(): void
    {
        $manifest = PluginManifest::fromArray(self::data(), $this->directory());

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $manifest->hash());
    }

    /**
     * phpMyFAQ\Plugin\Testing\ holds core classes (plugin API v2, Phase 5): no plugin may own it.
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['Testing'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['TESTING'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['Phpmyfaq'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['PHPMYFAQ'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['Help'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['HELP'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['List'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['LIST'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['Completion'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['COMPLETION'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['Core'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['CORE'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['Unknown'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['UNKNOWN'])]
    public function testAReservedNameIsRefused(string $name): void
    {
        $this->expectException(InvalidManifest::class);
        $this->expectExceptionMessage('reserved');

        PluginManifest::fromArray(
            self::data(['name' => $name, 'entry' => 'phpMyFAQ\\Plugin\\' . $name . '\\TestingPlugin']),
            $this->root . '/' . $name,
        );
    }
}
