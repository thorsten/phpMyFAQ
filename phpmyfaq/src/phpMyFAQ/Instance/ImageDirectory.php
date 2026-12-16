<?php

/**
 * The directory in which an instance stores the images and videos uploaded in the editor.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Instance;

use phpMyFAQ\Attachment\AttachmentDirectoryResolver;

/**
 * Class ImageDirectory
 *
 * All instances of a multisite installation share one content directory. Without a
 * per-instance namespace, an editor of one client instance could list and delete the
 * uploaded images of every other instance. Client instances therefore get their own
 * sub-directory, named after their multisite configuration folder (the client hostname),
 * exactly like their attachments.
 *
 * @package phpMyFAQ\Instance
 */
final readonly class ImageDirectory
{
    /** Name of the sub-directory holding the directories of the client instances */
    public const string CLIENTS_DIRECTORY = 'multisite';

    private const string URL_PATH = 'content/user/images/';

    /** Absolute path of the image directory shared by all instances, without a trailing slash */
    public string $rootPath;

    /** Absolute path of the image directory of this instance, without a trailing slash */
    public string $path;

    /** Path of the image directory of this instance relative to the base URL, with a trailing slash */
    public string $urlPath;

    /**
     * @param string      $contentDir        Absolute content directory (PMF_CONTENT_DIR)
     * @param string|null $instanceConfigDir PMF_MULTI_INSTANCE_CONFIG_DIR of a client instance, null for the master
     */
    public function __construct(string $contentDir, ?string $instanceConfigDir = null)
    {
        $this->rootPath = rtrim($contentDir, characters: '/\\') . '/user/images';

        $namespace = AttachmentDirectoryResolver::instanceNamespace($instanceConfigDir);
        if (null === $namespace) {
            $this->path = $this->rootPath;
            $this->urlPath = self::URL_PATH;

            return;
        }

        $this->path = $this->rootPath . '/' . self::CLIENTS_DIRECTORY . '/' . $namespace;
        $this->urlPath = self::URL_PATH . self::CLIENTS_DIRECTORY . '/' . $namespace . '/';
    }

    /**
     * Path of an image of this instance relative to the base URL.
     *
     * Before client instances got their own directory, they stored their images in the shared
     * one. Such a file is still served from there until the client replaces it.
     */
    public function urlPathOf(string $fileName): string
    {
        if (
            $this->path !== $this->rootPath
            && !is_file($this->path . '/' . $fileName)
            && is_file($this->rootPath . '/' . $fileName)
        ) {
            return self::URL_PATH . $fileName;
        }

        return $this->urlPath . $fileName;
    }

    public static function ofCurrentInstance(): self
    {
        return new self(
            PMF_CONTENT_DIR,
            defined('PMF_MULTI_INSTANCE_CONFIG_DIR') ? (string) constant('PMF_MULTI_INSTANCE_CONFIG_DIR') : null,
        );
    }
}
