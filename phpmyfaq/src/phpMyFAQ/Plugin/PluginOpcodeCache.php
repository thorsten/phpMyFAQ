<?php

/**
 * Drops the cached opcodes of a plugin's PHP files after a lifecycle transition.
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
 * @since     2026-12-14
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use Closure;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * With opcache.validate_timestamps=0 a replaced plugin file passes the hash check while PHP keeps running
 * the old opcodes. After an install, update, activation or uninstallation the opcodes of every PHP file
 * plugin.json lists are invalidated in this process's OPcache. Best effort, like Upgrade::resetOpcache():
 * opcache.restrict_api makes the call warn (Core\Error turns a warning into an ErrorException), so the call
 * runs under an error handler of its own; a failure is logged at debug level and never reaches the
 * transition.
 */
final readonly class PluginOpcodeCache
{
    /** @var Closure(string): bool */
    private Closure $invalidate;

    private LoggerInterface $logger;

    /**
     * @param (Closure(string): bool)|null $invalidate opcache_invalidate() with force; a seam for tests
     */
    public function __construct(LoggerInterface $logger, ?Closure $invalidate = null)
    {
        $this->logger = new NonThrowingLogger($logger);
        $this->invalidate =
            $invalidate
            ?? static fn(string $file): bool => (
                function_exists('opcache_invalidate') && opcache_invalidate($file, force: true)
            );
    }

    public function invalidate(PluginManifest $manifest): void
    {
        foreach (array_keys($manifest->files) as $relativePath) {
            if (!str_ends_with(strtolower($relativePath), '.php')) {
                continue;
            }

            $this->invalidateFile($manifest->directory . '/' . $relativePath);
        }
    }

    private function invalidateFile(string $file): void
    {
        $warning = null;
        set_error_handler(static function (int $level, string $message) use (&$warning): bool {
            $warning = $message;

            return true;
        });

        try {
            ($this->invalidate)($file);
        } catch (Throwable $throwable) {
            $warning = $throwable->getMessage();
        } finally {
            restore_error_handler();
        }

        if ($warning === null) {
            return;
        }

        $this->logger->debug('The cached opcodes of a plugin file could not be invalidated.', [
            'file' => $file,
            'error' => $warning,
        ]);
    }
}
