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
use phpMyFAQ\Instance\ImageDirectoryResolver;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Class CategoryImage
 *
 * All instances of a multisite installation share one content directory and
 * category IDs restart at 1 in every instance. Category images are therefore
 * written to and deleted from the image directory of the current instance
 * only, so a client instance cannot overwrite or delete the images of the
 * master instance or of other clients.
 *
 * @package phpMyFAQ\Category
 */
class Image
{
    private bool $isUpload = false;

    private UploadedFile $uploadedFile;

    private string $fileName = '';

    /**
     * Constructor.
     *
     * @param Configuration $configuration Configuration object
     */
    public function __construct(
        private readonly Configuration $configuration,
    ) {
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
                $this->getFileExtension($this->uploadedFile->getMimeType()),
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
     * Returns the file name to keep for a category that gets no new upload.
     *
     * The submitted name is only a signal: a non-empty value keeps the image
     * already stored for the category, an empty value resets it. The submitted
     * name itself is never stored, otherwise a category could be pointed at a
     * file it does not own and remove it via delete().
     */
    public static function keptFileName(?string $submittedFileName, ?string $storedFileName): string
    {
        if (null === $submittedFileName || '' === $submittedFileName) {
            return '';
        }

        return basename((string) $storedFileName);
    }

    /**
     * Returns the path of a category image relative to the base URL of the current instance.
     *
     * Images a client instance stored before it got its own image directory
     * stay in the shared directory and are still served from there.
     */
    public static function urlPath(string $fileName): string
    {
        $fileName = basename($fileName);
        $instanceConfigDir = ImageDirectoryResolver::currentInstanceConfigDir();

        if (
            null !== $instanceConfigDir
            && !is_file(ImageDirectoryResolver::directory(PMF_CONTENT_DIR, $instanceConfigDir) . '/' . $fileName)
            && is_file(ImageDirectoryResolver::directory(PMF_CONTENT_DIR) . '/' . $fileName)
        ) {
            return ImageDirectoryResolver::urlPath() . $fileName;
        }

        return ImageDirectoryResolver::urlPath($instanceConfigDir) . $fileName;
    }

    /**
     * Returns the absolute image directory of the current instance, with a trailing slash.
     */
    private function uploadDir(): string
    {
        return (
            ImageDirectoryResolver::directory(PMF_CONTENT_DIR, ImageDirectoryResolver::currentInstanceConfigDir()) . '/'
        );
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
        return in_array($contentType, $types);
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
            && $this->uploadedFile->getSize() < $this->configuration->get(item: 'records.maxAttachmentSize')
        ) {
            if (false === $this->uploadedFile->getSize()) {
                throw new Exception('Cannot detect image size');
            }

            if (!$this->isValidMimeType($this->uploadedFile->getClientMimeType())) {
                throw new Exception('Image MIME type validation failed.');
            }

            // Ensure destination directory exists
            $uploadDir = $this->uploadDir();
            if (!is_dir($uploadDir)) {
                if (!@mkdir($uploadDir, 0o775, true) && !is_dir($uploadDir)) {
                    throw new Exception('Upload directory does not exist and could not be created: ' . $uploadDir);
                }
            }

            $this->uploadedFile->move($uploadDir, $this->fileName);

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
     * located directly inside the image directory of the current instance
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

        $file = $this->uploadDir() . $this->fileName;
        if (is_file($file)) {
            return unlink($file);
        }

        return true;
    }
}
