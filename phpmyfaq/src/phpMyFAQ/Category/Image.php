<?php

/**
 * The category image class.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2016-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2016-09-08
 */

declare(strict_types=1);

namespace phpMyFAQ\Category;

use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Instance\ImageDirectory;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Class CategoryImage
 *
 * @package phpMyFAQ\Category
 */
class Image
{
    private bool $isUpload = false;

    private UploadedFile $uploadedFile;

    private string $fileName = '';

    /**
     * Directory of the current instance, with a trailing slash. The file name of a category
     * image ("category-<id>-<language>") is only unique within one instance, so a directory
     * shared by all instances of a multisite installation would let one instance overwrite
     * and delete the images of the others.
     */
    private readonly string $uploadDirectory;

    /**
     * Constructor.
     *
     * @param Configuration       $configuration  Configuration object
     * @param ImageDirectory|null $imageDirectory Image directory, the one of the current instance by default
     */
    public function __construct(
        private readonly Configuration $configuration,
        ?ImageDirectory $imageDirectory = null,
    ) {
        $this->uploadDirectory = ($imageDirectory ?? ImageDirectory::ofCurrentInstance())->path . '/';
    }

    /**
     * Sets the uploaded file
     */
    public function setUploadedFile(UploadedFile $uploadedFile): Image
    {
        if ($uploadedFile->isValid()) {
            $this->isUpload = true;
        }

        $this->uploadedFile = $uploadedFile;

        return $this;
    }

    /**
     * Returns the filename for the given category ID and language.
     */
    public function getFileName(int $categoryId, string $categoryName): string
    {
        if ($this->isUpload) {
            $this->setFileName(sprintf(
                'category-%d-%s.%s',
                $categoryId,
                $categoryName,
                $this->getFileExtension((string) $this->uploadedFile->getMimeType()),
            ));
        }

        return $this->fileName;
    }

    /**
     * Returns the filename.
     */
    public function setFileName(string $fileName): Image
    {
        $this->fileName = $fileName;

        return $this;
    }

    /**
     * Returns the image file extension from a given MIME type.
     */
    private function getFileExtension(string $mimeType): string
    {
        $mapping = [
            'image/gif' => 'gif',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        ];

        return $mapping[$mimeType] ?? 'png';
    }

    /**
     * Checks for valid image MIME types, returns true if valid
     */
    private function isValidMimeType(string $contentType): bool
    {
        $types = ['image/jpeg', 'image/gif', 'image/png', 'image/webp'];
        return in_array($contentType, $types, strict: true);
    }

    /**
     * Uploads the current file and moves it into the images/ folder.
     *
     * @throws Exception
     */
    public function upload(): bool
    {
        if (
            $this->isUpload
            && $this->uploadedFile->isValid()
            && (int) $this->uploadedFile->getSize() < (int) $this->configuration->get(item: 'records.maxAttachmentSize')
        ) {
            if (false === $this->uploadedFile->getSize()) {
                throw new Exception('Cannot detect image size');
            }

            if (!$this->isValidMimeType($this->uploadedFile->getClientMimeType())) {
                throw new Exception('Image MIME type validation failed.');
            }

            // Ensure destination directory exists
            /* @mago-expect lint:no-error-control-operator - mkdir may race a concurrent request; the re-check handles it */
            if (
                !is_dir($this->uploadDirectory)
                && (
                    !@mkdir($this->uploadDirectory, permissions: 0o775, recursive: true)
                    && !is_dir($this->uploadDirectory)
                )
            ) {
                throw new Exception('Upload directory does not exist and could not be created: '
                . $this->uploadDirectory);
            }

            $this->uploadedFile->move(rtrim($this->uploadDirectory, characters: '/'), $this->fileName);

            // move() has consumed the PHP upload temp file. phpMyFAQ rebuilds
            // the request from globals in many places via
            // Request::createFromGlobals(); each rebuild reconstructs an
            // UploadedFile from $_FILES, and Symfony's File constructor throws
            // FileNotFoundException once that temp file no longer exists.
            // Drop the consumed entry so later rebuilds in this process stay
            // valid.
            unset($_FILES['image']);

            return true;
        }

        throw new Exception('Uploaded image is too big');
    }

    /**
     * Deletes the current file, returns true if no file is available.
     *
     * The stored file name is treated as untrusted: only a plain file name
     * located directly inside the upload directory of the current instance
     * may be removed. Any value containing path separators or traversal
     * sequences (e.g. "../") is rejected to prevent deleting arbitrary files
     * outside that directory.
     */
    public function delete(): bool
    {
        if ($this->fileName === '') {
            return true;
        }

        // Reject anything that is not a bare file name (no directories, no "..").
        if (basename($this->fileName) !== $this->fileName) {
            return false;
        }

        if (is_file($this->uploadDirectory . $this->fileName)) {
            return unlink($this->uploadDirectory . $this->fileName);
        }

        return true;
    }
}
