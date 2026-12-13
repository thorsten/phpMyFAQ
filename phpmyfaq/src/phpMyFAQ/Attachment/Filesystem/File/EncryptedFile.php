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
use phpseclib3\Crypt\AES;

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
     * Marker at the start of files that carry a random IV per chunk.
     * Files without it were written with the legacy key-derived IV.
     */
    private const string FORMAT_MARKER = "PMFENC\x02\x00";

    /**
     * Length of the AES-CBC initialization vector (in bytes).
     */
    private const int IV_LENGTH = 16;

    /**
     * AES instance.
     */
    protected AES $aes;

    /**
     * IV used by files written before the random IV was introduced. It is
     * only kept to read those files, never to encrypt new ones.
     */
    private readonly string $legacyIv;

    /**
     * Whether the opened file uses the legacy format; null until detected.
     */
    private ?bool $legacyFormat = null;

    /**
     * @param string $filepath Path to the file in the filesystem
     * @param string $mode     Mode for fopen()
     * @param string $key      Encryption key
     * @throws FileException
     */
    public function __construct(string $filepath, string $mode, string $key)
    {
        // The AES cipher mode is fixed and independent of the fopen() mode.
        $this->aes = new AES('cbc');
        $this->aes->setKey($key);
        $this->legacyIv = substr(hash('sha256', $key, binary: true), offset: 0, length: self::IV_LENGTH);

        parent::__construct($filepath, $mode);
    }

    /**
     * @inheritdoc
     */
    public function setMode($mode): bool
    {
        // The file is reopened (and truncated in write mode), so the format
        // has to be detected again.
        $this->legacyFormat = null;

        return parent::setMode($mode);
    }

    public function putChunk(string $chunk): int|false
    {
        if ($this->legacyFormat === null && !$this->initializeWrite()) {
            return false;
        }

        if ($this->legacyFormat) {
            // Appending to a legacy file: keep its format, so it stays readable.
            $this->aes->setIV($this->legacyIv);

            return fwrite($this->handle, $this->aes->encrypt($chunk) . self::CHUNK_DELIMITER);
        }

        // A fresh random IV per chunk, stored in front of its ciphertext, so
        // identical plaintext never results in identical ciphertext.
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
        } else {
            $entry->setMode(AbstractFile::MODE_WRITE);
        }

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
        if ($this->legacyFormat === null) {
            $this->initializeRead();
        }

        $readEnd = false;
        $chunk = '';
        $chunkDelimLen = strlen(self::CHUNK_DELIMITER);

        while (!$readEnd && !$this->eof()) {
            $chunk .= fread($this->handle, 1);
            $readEnd = self::CHUNK_DELIMITER === substr($chunk, -$chunkDelimLen);
        }

        $chunk = substr($chunk, 0, -$chunkDelimLen);

        if ($chunk === '' || $chunk === '0') {
            return '';
        }

        if ($this->legacyFormat) {
            $this->aes->setIV($this->legacyIv);

            return $this->aes->decrypt($chunk);
        }

        if (strlen($chunk) <= self::IV_LENGTH) {
            return '';
        }

        $this->aes->setIV(substr($chunk, offset: 0, length: self::IV_LENGTH));

        return $this->aes->decrypt(substr($chunk, offset: self::IV_LENGTH));
    }

    /**
     * Detects the format of the file opened for reading and positions the
     * handle on the first chunk.
     */
    private function initializeRead(): void
    {
        $marker = fread($this->handle, strlen(self::FORMAT_MARKER));
        $this->legacyFormat = $marker !== self::FORMAT_MARKER;

        if ($this->legacyFormat) {
            rewind($this->handle);
        }
    }

    /**
     * Writes the format marker to a new file, or detects the format of an
     * existing file that is appended to.
     */
    private function initializeWrite(): bool
    {
        $stat = fstat($this->handle);

        if (is_array($stat) && $stat['size'] > 0) {
            $marker = file_get_contents($this->path, length: strlen(self::FORMAT_MARKER));
            $this->legacyFormat = $marker !== self::FORMAT_MARKER;

            return true;
        }

        if (fwrite($this->handle, self::FORMAT_MARKER) === false) {
            return false;
        }

        $this->legacyFormat = false;

        return true;
    }
}
