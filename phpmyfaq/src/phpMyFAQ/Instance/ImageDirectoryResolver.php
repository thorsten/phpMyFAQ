<?php

/**
 * Resolves the directory in which uploaded images and videos are stored.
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
 * Class ImageDirectoryResolver
 *
 * All instances of a multisite installation share one content directory.
 * Without a per-instance namespace, an editor of one client instance could
 * list and delete the uploaded media of every other instance. Client instances
 * therefore get their own sub-directory, named after their multisite
 * configuration folder (the client hostname).
 *
 * @package phpMyFAQ\Instance
 */
final class ImageDirectoryResolver
{
    private const string IMAGES_PATH = 'user/images';

    private const string CLIENTS_FOLDER = 'multisite';

    /**
     * Returns the absolute image directory of an instance, without a trailing slash.
     *
     * @param string      $contentDir        Absolute content directory (PMF_CONTENT_DIR)
     * @param string|null $instanceConfigDir PMF_MULTI_INSTANCE_CONFIG_DIR of a client instance, null for the master
     */
    public static function directory(string $contentDir, ?string $instanceConfigDir = null): string
    {
        $imagesDir = rtrim($contentDir, characters: '/\\') . '/' . self::IMAGES_PATH;

        $namespace = AttachmentDirectoryResolver::instanceNamespace($instanceConfigDir);
        if (null !== $namespace) {
            $imagesDir .= '/' . self::CLIENTS_FOLDER . '/' . $namespace;
        }

        return $imagesDir;
    }

    /**
     * Returns the image path relative to the base URL of an instance, with a trailing slash.
     *
     * @param string|null $instanceConfigDir PMF_MULTI_INSTANCE_CONFIG_DIR of a client instance, null for the master
     */
    public static function urlPath(?string $instanceConfigDir = null): string
    {
        $urlPath = 'content/' . self::IMAGES_PATH . '/';

        $namespace = AttachmentDirectoryResolver::instanceNamespace($instanceConfigDir);
        if (null !== $namespace) {
            $urlPath .= self::CLIENTS_FOLDER . '/' . $namespace . '/';
        }

        return $urlPath;
    }

    /**
     * Returns the absolute directory that holds the image directories of all client instances.
     */
    public static function clientDirectoriesRoot(string $contentDir): string
    {
        return rtrim($contentDir, characters: '/\\') . '/' . self::IMAGES_PATH . '/' . self::CLIENTS_FOLDER;
    }

    /**
     * Returns the multisite configuration folder of the current instance, null for the master instance.
     */
    public static function currentInstanceConfigDir(): ?string
    {
        return defined('PMF_MULTI_INSTANCE_CONFIG_DIR') ? (string) constant('PMF_MULTI_INSTANCE_CONFIG_DIR') : null;
    }
}
