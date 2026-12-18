<?php

declare(strict_types=1);

namespace phpMyFAQ\Setup\Migration\Operations;

use phpMyFAQ\Configuration;
use phpMyFAQ\Plugin\IntegrityResult;
use phpMyFAQ\Plugin\IntegrityViolation;
use phpMyFAQ\Plugin\NonThrowingLogger;
use phpMyFAQ\Plugin\PluginFileHashes;
use phpMyFAQ\Plugin\PluginIntegrity;
use phpMyFAQ\Plugin\PluginManifest;
use phpMyFAQ\Plugin\VersionConstraint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(ObsoletePluginFileDeleteOperation::class)]
#[CoversClass(OperationRecorder::class)]
#[UsesClass(Configuration::class)]
#[UsesClass(NonThrowingLogger::class)]
#[UsesClass(IntegrityResult::class)]
#[UsesClass(IntegrityViolation::class)]
#[UsesClass(PluginFileHashes::class)]
#[UsesClass(PluginIntegrity::class)]
#[UsesClass(PluginManifest::class)]
#[UsesClass(VersionConstraint::class)]
final class ObsoletePluginFileDeleteOperationTest extends TestCase
{
    /** The ReadingTimePluginConfiguration.php phpMyFAQ 4.1.0-RC.2 up to 4.2 shipped */
    private const string SHIPPED_FILE =
        __DIR__ . '/../../../../fixtures/obsolete-plugin-files/ReadingTimePluginConfiguration.php';

    private const string FILE_NAME = 'ReadingTimePluginConfiguration.php';

    private string $pluginRoot;

    /** @var list<array{string, string}> level and message */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->pluginRoot = sys_get_temp_dir() . '/pmf-obsolete-plugin-file-' . bin2hex(random_bytes(6));
        mkdir($this->pluginRoot . '/ReadingTime', 0o777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->pluginRoot . '/ReadingTime') && !is_link($this->pluginRoot . '/ReadingTime')) {
            chmod($this->pluginRoot . '/ReadingTime', 0o755);
        }

        new Filesystem()->remove($this->pluginRoot);

        parent::tearDown();
    }

    public function testDescribesItself(): void
    {
        $operation = $this->operation();

        $this->assertSame('obsolete_file_delete', $operation->getType());
        $this->assertSame($this->path(), $operation->getPath());
        $this->assertStringContainsString(self::FILE_NAME, $operation->getDescription());
        $this->assertSame(
            [
                'type' => 'obsolete_file_delete',
                'description' => $operation->getDescription(),
                'path' => $this->path(),
                'releasedHashes' => ['e1ee2548d5e0951e8e99a6d3ee1136bcfbb00534289e87b1bb94e45444be9d27'],
            ],
            $operation->toArray(),
        );
    }

    public function testTheShippedHashIsTheHashOfTheFixture(): void
    {
        $this->assertSame('e1ee2548d5e0951e8e99a6d3ee1136bcfbb00534289e87b1bb94e45444be9d27', hash_file(
            'sha256',
            self::SHIPPED_FILE,
        ));
    }

    public function testRemovesTheFileWhenItIsTheShippedOne(): void
    {
        copy(self::SHIPPED_FILE, $this->path());

        $this->assertTrue($this->operation()->execute());

        $this->assertFileDoesNotExist($this->path());
        $this->assertSame('info', $this->logged[0][0] ?? null);
        $this->assertStringContainsString($this->path(), $this->logged[0][1]);
    }

    public function testKeepsAnEditedFileAndSaysItMustBeRemoved(): void
    {
        file_put_contents($this->path(), file_get_contents(self::SHIPPED_FILE) . "\n// changed by the operator\n");

        $this->assertTrue($this->operation()->execute());

        $this->assertFileExists($this->path());
        $this->assertCount(1, $this->logged);
        $this->assertSame('warning', $this->logged[0][0]);
        $this->assertStringContainsString($this->path(), $this->logged[0][1]);
        $this->assertStringContainsString('ReadingTime can be installed', $this->logged[0][1]);
    }

    public function testAMissingFileIsANoOp(): void
    {
        $this->assertTrue($this->operation()->execute());
        $this->assertSame([], $this->logged);
    }

    public function testAMissingPluginDirectoryIsANoOp(): void
    {
        rmdir($this->pluginRoot . '/ReadingTime');

        $this->assertTrue($this->operation()->execute());
        $this->assertSame([], $this->logged);
    }

    public function testLeavesADirectoryAtThePathAlone(): void
    {
        mkdir($this->path());

        $this->assertTrue($this->operation()->execute());

        $this->assertDirectoryExists($this->path());
        $this->assertSame('warning', $this->logged[0][0] ?? null);
    }

    public function testLeavesASymbolicLinkAtThePathAlone(): void
    {
        $target = $this->pluginRoot . '/target.php';
        copy(self::SHIPPED_FILE, $target);
        symlink($target, $this->path());

        $this->assertTrue($this->operation()->execute());

        $this->assertTrue(is_link($this->path()));
        $this->assertFileExists($target);
        $this->assertSame('warning', $this->logged[0][0] ?? null);
    }

    public function testFollowsNoSymbolicLinkToThePluginDirectory(): void
    {
        rmdir($this->pluginRoot . '/ReadingTime');
        mkdir($this->pluginRoot . '/elsewhere');
        copy(self::SHIPPED_FILE, $this->pluginRoot . '/elsewhere/' . self::FILE_NAME);
        symlink($this->pluginRoot . '/elsewhere', $this->pluginRoot . '/ReadingTime');

        $this->assertTrue($this->operation()->execute());

        $this->assertFileExists($this->pluginRoot . '/elsewhere/' . self::FILE_NAME);
        $this->assertSame('warning', $this->logged[0][0] ?? null);
    }

    public function testAFailedDeletionIsLoggedAndNotFatal(): void
    {
        copy(self::SHIPPED_FILE, $this->path());
        chmod($this->pluginRoot . '/ReadingTime', 0o555);

        $this->assertTrue($this->operation()->execute());

        $this->assertFileExists($this->path());
        $this->assertSame('warning', $this->logged[0][0] ?? null);
        $this->assertStringContainsString($this->path(), $this->logged[0][1]);
    }

    public function testRunningTwiceIsSafe(): void
    {
        copy(self::SHIPPED_FILE, $this->path());

        $this->assertTrue($this->operation()->execute());
        $this->assertTrue($this->operation()->execute());
        $this->assertFileDoesNotExist($this->path());
    }

    public function testTheRecorderRecordsTheOperation(): void
    {
        $recorder = new OperationRecorder($this->createStub(Configuration::class));
        $recorder->deleteObsoletePluginFile($this->pluginRoot, 'ReadingTime', self::FILE_NAME, ['abc']);

        $operations = $recorder->getOperationsByType('obsolete_file_delete');
        $this->assertCount(1, $operations);
        $this->assertSame($this->path(), array_values($operations)[0]->toArray()['path']);
    }

    public function testTheBundledReadingTimeIsRefusedWithTheStaleFileAndAcceptedAfterTheStep(): void
    {
        new Filesystem()->mirror(PMF_ROOT_DIR . '/content/plugins/ReadingTime', $this->pluginRoot . '/ReadingTime');
        copy(self::SHIPPED_FILE, $this->path());
        $manifest = PluginManifest::fromFile($this->pluginRoot . '/ReadingTime/plugin.json');

        $before = new PluginIntegrity()->verify($manifest);
        $this->assertFalse($before->passed());
        $this->assertSame(
            ['The file "ReadingTimePluginConfiguration.php" is not listed in plugin.json.'],
            $before->violations(),
        );

        $this->assertTrue($this->operation()->execute());

        $this->assertTrue(
            new PluginIntegrity()
                ->verify($manifest)
                ->passed(),
        );
    }

    /**
     * @return array{string, string} the state of the file before and after the step
     */
    private function runWithAThrowingLogger(): array
    {
        $previous = ini_set('error_log', $this->pluginRoot . '/php-errors.log');

        try {
            $operation = new ObsoletePluginFileDeleteOperation(
                new class extends AbstractLogger {
                    public function log($level, string|Stringable $message, array $context = []): void
                    {
                        throw new \UnexpectedValueException('The stream could not be opened: Permission denied');
                    }
                },
                $this->pluginRoot,
                'ReadingTime',
                self::FILE_NAME,
                ['e1ee2548d5e0951e8e99a6d3ee1136bcfbb00534289e87b1bb94e45444be9d27'],
            );

            $this->assertTrue($operation->execute());
        } finally {
            ini_set('error_log', (string) $previous);
        }

        return [(string) file_get_contents($this->pluginRoot . '/php-errors.log'), $this->path()];
    }

    public function testALoggerThatThrowsNeverFailsTheStepForAnEditedFile(): void
    {
        file_put_contents($this->path(), 'edited');

        [$errors] = $this->runWithAThrowingLogger();

        $this->assertSame('edited', file_get_contents($this->path()));
        $this->assertStringContainsString('Permission denied', $errors);
    }

    public function testALoggerThatThrowsNeverFailsTheStepForAShippedFile(): void
    {
        copy(self::SHIPPED_FILE, $this->path());

        $this->runWithAThrowingLogger();

        $this->assertFileDoesNotExist($this->path());
    }

    public function testALoggerThatThrowsNeverFailsTheStepForASymbolicLink(): void
    {
        $target = $this->pluginRoot . '/target.php';
        copy(self::SHIPPED_FILE, $target);
        symlink($target, $this->path());

        $this->runWithAThrowingLogger();

        $this->assertTrue(is_link($this->path()));
        $this->assertFileExists($target);
    }

    public function testAnUnreadableFileIsKeptAndLoggedAsUnreadable(): void
    {
        copy(self::SHIPPED_FILE, $this->path());
        chmod($this->path(), 0o000);
        if (is_readable($this->path())) {
            chmod($this->path(), 0o644);
            $this->markTestSkipped('The file stays readable for this user (root).');
        }

        try {
            $this->assertTrue($this->operation()->execute());
        } finally {
            chmod($this->path(), 0o644);
        }

        $this->assertFileExists($this->path());
        $this->assertSame('warning', $this->logged[0][0] ?? null);
        $this->assertStringContainsString('cannot be read', $this->logged[0][1]);
    }

    private function path(): string
    {
        return $this->pluginRoot . '/ReadingTime/' . self::FILE_NAME;
    }

    private function operation(): ObsoletePluginFileDeleteOperation
    {
        $logged = &$this->logged;

        return new ObsoletePluginFileDeleteOperation(
            new class($logged) extends AbstractLogger {
                /** @param list<array{string, string}> $logged */
                public function __construct(
                    private array &$logged,
                ) {
                }

                public function log($level, string|Stringable $message, array $context = []): void
                {
                    $this->logged[] = [(string) $level, (string) $message];
                }
            },
            $this->pluginRoot,
            'ReadingTime',
            self::FILE_NAME,
            ['e1ee2548d5e0951e8e99a6d3ee1136bcfbb00534289e87b1bb94e45444be9d27'],
        );
    }
}
