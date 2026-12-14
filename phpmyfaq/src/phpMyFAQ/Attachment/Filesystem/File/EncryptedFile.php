<?php

/**
 * Encrypted file handler class.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ\Attachment\Filesystem\File
 * @author    Anatoliy Belsky <ab@php.net>
 * @copyright 2009-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2009-08-21
 */

declare(strict_types=1);

namespace phpMyFAQ\Attachment\Filesystem\File;

use phpMyFAQ\Attachment\Filesystem\AbstractFile;
use phpseclib4\Crypt\AES;

/**
 * Class Encrypted
 *
 * @package phpMyFAQ\Attachment\Filesystem\File
 */
class EncryptedFile extends AbstractFile
{
    /**
     * Chunk delimiter.
     */
    private const string CHUNK_DELIMITER = 'ฒૐᥤ';

    /**
     * First bytes of a file whose chunks each carry their own random IV. Files without it were
     * written by phpMyFAQ 4.1.9 to 4.2.0-RC.3 with an IV derived from the key.
     */
    private const string FORMAT_MARKER = 'PMFENC02';

    private const int IV_LENGTH = 16;

    /**
     * AES instance.
     */
    protected AES $aes;

    /**
     * Whether the chunks of the open file carry their own IV; null until the file is first read or written.
     */
    private ?bool $chunksCarryIv = null;

    public function __construct(
        string $filepath,
        string $mode,
        private readonly string $key,
    ) {
        $this->aes = new AES('cbc');
        $this->aes->setKey($key);

        parent::__construct($filepath, $mode);
    }

    /**
     * Whether the file was written by phpMyFAQ 4.1.9 to 4.2.0-RC.3, which encrypted identical
     * chunks to identical ciphertext. An empty file has no chunks and is not one of them.
     */
    public static function isStoredWithKeyDerivedIv(string $filepath): bool
    {
        $storedMarker = self::readMarker($filepath);

        return $storedMarker !== '' && $storedMarker !== self::FORMAT_MARKER;
    }

    public function setMode($mode): bool
    {
        // Reopening may truncate the file, so its format has to be determined again.
        $this->chunksCarryIv = null;

        return parent::setMode($mode);
    }

    public function putChunk(string $chunk): int|false
    {
        $this->chunksCarryIv ??= $this->startOrContinueWriting();

        if (!$this->chunksCarryIv) {
            // Appending to a file in the former format: a mixed file could not be read back.
            $this->aes->setIV($this->keyDerivedIv());

            return fwrite($this->handle, $this->aes->encrypt($chunk) . self::CHUNK_DELIMITER);
        }

        $iv = random_bytes(self::IV_LENGTH);
        $this->aes->setIV($iv);

        return fwrite($this->handle, $iv . $this->aes->encrypt($chunk) . self::CHUNK_DELIMITER);
    }

    /**
     * @throws FileException
     */
    public function copyTo(object|string $entry): bool
    {
        $return = false;

        if (is_string($entry)) {
            $entry = new VanillaFile($entry, AbstractFile::MODE_WRITE);
        }

        if (!$entry instanceof AbstractFile) {
            throw new FileException('copyTo() expects a file path or an AbstractFile instance.');
        }

        $entry->setMode(AbstractFile::MODE_WRITE);

        if ($entry->isOk()) {
            while (!$this->eof()) {
                $entry->putChunk($this->getChunk());
            }

            $return = true;
        }

        return $return;
    }

    public function getChunk(): string
    {
        $this->chunksCarryIv ??= $this->startReading();

        $readEnd = false;
        $chunk = '';
        $chunkDelimLen = strlen(self::CHUNK_DELIMITER);

        while (!$readEnd && !$this->eof()) {
            $chunk .= (string) fread($this->handle, length: 1);
            $readEnd = self::CHUNK_DELIMITER === substr($chunk, -$chunkDelimLen);
        }

        $chunk = substr($chunk, offset: 0, length: -$chunkDelimLen);

        if ($chunk === '' || $chunk === '0') {
            return '';
        }

        if (!$this->chunksCarryIv) {
            $this->aes->setIV($this->keyDerivedIv());

            return $this->aes->decrypt($chunk);
        }

        $this->aes->setIV(substr($chunk, offset: 0, length: self::IV_LENGTH));

        return $this->aes->decrypt(substr($chunk, offset: self::IV_LENGTH));
    }

    /**
     * Writes the format marker into an empty file; a file that already has content keeps its format.
     */
    private function startOrContinueWriting(): bool
    {
        $storedMarker = self::readMarker($this->path);
        if ($storedMarker !== '') {
            return $storedMarker === self::FORMAT_MARKER;
        }

        fwrite($this->handle, self::FORMAT_MARKER);

        return true;
    }

    /**
     * Moves the read position behind the format marker, if the file has one.
     */
    private function startReading(): bool
    {
        if (self::readMarker($this->path) !== self::FORMAT_MARKER) {
            return false;
        }

        fseek($this->handle, strlen(self::FORMAT_MARKER));

        return true;
    }

    private static function readMarker(string $filepath): string
    {
        return (string) file_get_contents($filepath, length: strlen(self::FORMAT_MARKER));
    }

    private function keyDerivedIv(): string
    {
        return substr(hash('sha256', $this->key, binary: true), offset: 0, length: self::IV_LENGTH);
    }
}
