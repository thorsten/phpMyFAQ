<?php

declare(strict_types=1);

namespace phpMyFAQ\Attachment;

use phpMyFAQ\Attachment\Filesystem\File\EncryptedFile;
use phpseclib4\Crypt\AES;
use ReflectionClass;

/**
 * Builds stored attachment content the way phpMyFAQ 4.1.9 to 4.2.0-RC.3 wrote it: every chunk
 * encrypted on its own with an IV derived from the key, and no file header.
 */
trait LegacyEncryptedFileTrait
{
    private static function encryptWithKeyDerivedIv(string $key, string $plaintext): string
    {
        $delimiter = (string) new ReflectionClass(EncryptedFile::class)->getConstant('CHUNK_DELIMITER');

        $aes = new AES('cbc');
        $aes->setKey($key);
        $aes->setIV(substr(hash('sha256', $key, binary: true), offset: 0, length: 16));

        $stored = '';
        foreach (str_split($plaintext, 512) as $chunk) {
            $stored .= $aes->encrypt($chunk) . $delimiter;
        }

        return $stored;
    }
}
