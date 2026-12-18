<?php

declare(strict_types=1);

namespace phpMyFAQ\Setup\Migration\Operations;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use phpMyFAQ\Configuration;

#[CoversClass(FileDeleteOperation::class)]
#[CoversClass(OperationRecorder::class)]
#[UsesClass(Configuration::class)]
class FileDeleteOperationTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir() . '/pmf-file-delete-' . uniqid('', more_entropy: true);
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $entry) {
            is_dir($entry) ? rmdir($entry) : unlink($entry);
        }

        rmdir($this->directory);

        parent::tearDown();
    }

    public function testDescribesItself(): void
    {
        $operation = new FileDeleteOperation($this->directory . '/tracking*');

        $this->assertSame('file_delete', $operation->getType());
        $this->assertSame($this->directory . '/tracking*', $operation->getPattern());
        $this->assertStringStartsWith('Delete files: ', $operation->getDescription());
        $this->assertSame(
            [
                'type' => 'file_delete',
                'description' => $operation->getDescription(),
                'pattern' => $this->directory . '/tracking*',
            ],
            $operation->toArray(),
        );
    }

    public function testDeletesOnlyTheMatchingFiles(): void
    {
        file_put_contents($this->directory . '/tracking01012026', 'a');
        file_put_contents($this->directory . '/tracking02012026', 'b');
        file_put_contents($this->directory . '/phpmyfaq.sqlite', 'c');

        $operation = new FileDeleteOperation($this->directory . '/tracking' . str_repeat('[0-9]', times: 8));

        $this->assertTrue($operation->execute());
        $this->assertFileDoesNotExist($this->directory . '/tracking01012026');
        $this->assertFileDoesNotExist($this->directory . '/tracking02012026');
        $this->assertFileExists($this->directory . '/phpmyfaq.sqlite');
    }

    public function testLeavesDirectoriesAlone(): void
    {
        mkdir($this->directory . '/tracking01012026');

        $this->assertTrue(new FileDeleteOperation($this->directory . '/tracking*')->execute());
        $this->assertDirectoryExists($this->directory . '/tracking01012026');
    }

    public function testNoMatchIsASuccess(): void
    {
        $this->assertTrue(new FileDeleteOperation($this->directory . '/tracking*')->execute());
    }

    public function testTheRecorderRecordsTheDeletion(): void
    {
        $recorder = new OperationRecorder($this->createStub(Configuration::class));

        $this->assertSame($recorder, $recorder->deleteFiles($this->directory . '/tracking*'));

        $operations = array_values($recorder->getOperationsByType('file_delete'));
        $this->assertCount(1, $operations);
        $this->assertInstanceOf(FileDeleteOperation::class, $operations[0]);
    }
}
