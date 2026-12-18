<?php

declare(strict_types=1);

namespace phpMyFAQ\Backup;

use DeflateContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GzipWriter::class)]
#[UsesClass(BackupException::class)]
final class GzipWriterTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'pmf-gzip-');
    }

    protected function tearDown(): void
    {
        FullDiskStream::unregister();
        unlink($this->file);
    }

    public function testWrittenTextComesBackFromTheGzipFile(): void
    {
        $writer = GzipWriter::open($this->file);
        $writer->write("first line\n");
        $writer->write(str_repeat('ä€𝄞', 10_000));
        $writer->finish();

        $this->assertSame(
            "first line\n" . str_repeat('ä€𝄞', 10_000),
            file_get_contents('compress.zlib://' . $this->file),
        );
    }

    public function testAFileThatCannotBeOpenedIsReported(): void
    {
        $file = sys_get_temp_dir() . '/pmf-gzip-missing-' . bin2hex(random_bytes(4)) . '/dump.gz';

        // fopen() warns about the missing directory; the writer reports it as an exception.
        set_error_handler(static fn(): bool => true);
        try {
            GzipWriter::open($file);
            $this->fail('Expected a BackupException.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString($file . ' cannot be opened.', $exception->getMessage());
        } finally {
            restore_error_handler();
        }
    }

    public function testAFinishedWriterRefusesFurtherWrites(): void
    {
        $writer = GzipWriter::open($this->file);
        $writer->write('text');
        $writer->finish();

        try {
            $writer->finish();
            $this->fail('Expected a BackupException.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString($this->file . ' is already closed.', $exception->getMessage());
        }
    }

    public function testClosingTwiceIsHarmless(): void
    {
        $writer = GzipWriter::open($this->file);
        $writer->close();
        $writer->close();

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('is already closed.');
        $writer->write('text');
    }

    public function testADiskThatFillsUpIsReported(): void
    {
        FullDiskStream::register(capacity: 10);
        $writer = GzipWriter::open(FullDiskStream::PROTOCOL . '://dump');

        try {
            $writer->write(random_bytes(100_000));
            $writer->finish();
            $this->fail('Expected a BackupException.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('Is the disk full?', $exception->getMessage());
        } finally {
            $writer->close();
        }
    }

    public function testAFailedFlushIsReported(): void
    {
        FullDiskStream::register(capacity: 1_000_000, flushFails: true);
        $writer = GzipWriter::open(FullDiskStream::PROTOCOL . '://dump');
        $writer->write('text');

        try {
            $writer->finish();
            $this->fail('Expected a BackupException.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString(FullDiskStream::PROTOCOL . '://dump was not written completely', $exception->getMessage());
        }
    }

    /**
     * zlib does not fail on demand, so deflate_init() of this namespace is replaced below (PHP prefers
     * it to the global one) by a stand-in that fails while armed. The separate process makes sure the
     * writer has not resolved the global function before.
     */
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testACompressorThatCannotBeStartedIsReported(): void
    {
        FailingZlib::$start = true;

        try {
            GzipWriter::open($this->file);
            $this->fail('Expected a BackupException.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString(
                $this->file . ': the zlib compressor cannot be started.',
                $exception->getMessage(),
            );
        } finally {
            FailingZlib::$start = false;
        }
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testTextThatCannotBeCompressedIsReported(): void
    {
        $writer = GzipWriter::open($this->file);
        FailingZlib::$compress = true;

        try {
            $writer->write('text');
            $this->fail('Expected a BackupException.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString(
                $this->file . ': the database dump cannot be compressed.',
                $exception->getMessage(),
            );
        } finally {
            FailingZlib::$compress = false;
            $writer->close();
        }
    }
}

/**
 * Which step of the stand-ins for the zlib functions fails.
 */
final class FailingZlib
{
    public static bool $start = false;

    public static bool $compress = false;
}

function deflate_init(int $encoding): DeflateContext|false
{
    return FailingZlib::$start ? false : \deflate_init($encoding);
}

function deflate_add(DeflateContext $context, string $data, int $flush_mode = ZLIB_SYNC_FLUSH): string|false
{
    return FailingZlib::$compress ? false : \deflate_add($context, $data, $flush_mode);
}
