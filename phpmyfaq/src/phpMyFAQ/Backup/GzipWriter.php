<?php

/**
 * Writes a gzip file and reports every write that does not reach the disk.
 *
 * The compress.zlib:// wrapper hides a full disk: fwrite() returns a short count and fclose()
 * still succeeds. This writer compresses in memory and writes the compressed bytes to a plain
 * stream, where a short write can be seen.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-08
 */

declare(strict_types=1);

namespace phpMyFAQ\Backup;

use DeflateContext;

final class GzipWriter
{
    /** @var resource|null null once the file is closed */
    private mixed $stream;

    /**
     * @param resource $stream
     */
    private function __construct(
        private readonly string $file,
        mixed $stream,
        private readonly DeflateContext $deflate,
    ) {
        $this->stream = $stream;
    }

    public static function open(string $file): self
    {
        $stream = fopen($file, mode: 'wb');
        if ($stream === false) {
            throw BackupException::temporaryFileFailed($file . ' cannot be opened.');
        }

        $deflate = deflate_init(ZLIB_ENCODING_GZIP);
        if ($deflate === false) {
            fclose($stream);
            throw BackupException::temporaryFileFailed($file . ': the zlib compressor cannot be started.');
        }

        return new self($file, $stream, $deflate);
    }

    public function write(string $text): void
    {
        $this->writeCompressed(deflate_add($this->deflate, $text, ZLIB_NO_FLUSH));
    }

    /**
     * Writes the end of the gzip stream and closes the file; throws when anything did not reach the disk.
     */
    public function finish(): void
    {
        $this->writeCompressed(deflate_add($this->deflate, data: '', flush_mode: ZLIB_FINISH));

        $stream = $this->openStream();
        $this->stream = null;
        $flushed = fflush($stream);
        if (!fclose($stream) || !$flushed) {
            throw $this->writeFailed();
        }
    }

    /**
     * Closes the file without checking; for the error path, where the first failure is the one to report.
     */
    public function close(): void
    {
        if ($this->stream !== null) {
            fclose($this->stream);
            $this->stream = null;
        }
    }

    private function writeCompressed(string|false $bytes): void
    {
        if ($bytes === false) {
            throw BackupException::temporaryFileFailed($this->file . ': the database dump cannot be compressed.');
        }

        if ($bytes !== '' && fwrite($this->openStream(), $bytes) !== strlen($bytes)) {
            throw $this->writeFailed();
        }
    }

    /**
     * @return resource
     */
    private function openStream(): mixed
    {
        return $this->stream ?? throw BackupException::temporaryFileFailed($this->file . ' is already closed.');
    }

    private function writeFailed(): BackupException
    {
        return BackupException::temporaryFileFailed(sprintf(
            '%s was not written completely. Is the disk full? Free space in the temporary directory and try again.',
            $this->file,
        ));
    }
}
