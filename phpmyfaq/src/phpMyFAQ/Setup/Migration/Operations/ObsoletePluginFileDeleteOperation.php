<?php

/**
 * Removes a file that an earlier phpMyFAQ release shipped with a bundled plugin and the current one no longer has.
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

namespace phpMyFAQ\Setup\Migration\Operations;

use phpMyFAQ\Plugin\NonThrowingLogger;
use Psr\Log\LoggerInterface;

/**
 * The updater copies the files of a release but removes none, and the integrity check refuses a plugin
 * directory that holds a file its plugin.json does not list. This operation removes one such file below the
 * plugin root of the installation, but only when its SHA-256 hash is the hash of a version phpMyFAQ released:
 * a file with other content was changed by the operator and is kept with a warning. A symbolic link (at the
 * path or as the plugin directory) and a directory are never touched. The operation never fails the
 * migration: a file that cannot be removed is logged, and the operation is safe to re-run.
 */
final readonly class ObsoletePluginFileDeleteOperation implements OperationInterface
{
    private LoggerInterface $logger;

    /**
     * @param list<string> $releasedHashes SHA-256 hashes (hex) of every released version of the file
     */
    public function __construct(
        LoggerInterface $logger,
        private string $pluginRoot,
        private string $plugin,
        private string $file,
        private array $releasedHashes,
    ) {
        // Monolog throws when it cannot write the log file; that must not fail the migration
        $this->logger = new NonThrowingLogger($logger);
    }

    public function getType(): string
    {
        return 'obsolete_file_delete';
    }

    public function getDescription(): string
    {
        return sprintf(
            'Remove the obsolete file %s/%s of the plugin %s if unchanged',
            $this->plugin,
            $this->file,
            $this->plugin,
        );
    }

    public function getPath(): string
    {
        return $this->pluginRoot . '/' . $this->plugin . '/' . $this->file;
    }

    public function execute(): bool
    {
        // Core\Error turns every PHP warning into an ErrorException; nothing here may stop the update
        set_error_handler(static fn(): bool => true);

        try {
            $this->removeIfShipped();
        } finally {
            restore_error_handler();
        }

        return true;
    }

    public function toArray(): array
    {
        return [
            'type' => $this->getType(),
            'description' => $this->getDescription(),
            'path' => $this->getPath(),
            'releasedHashes' => $this->releasedHashes,
        ];
    }

    private function removeIfShipped(): void
    {
        $path = $this->getPath();
        if (is_link($this->pluginRoot . '/' . $this->plugin) || is_link($path)) {
            $this->keep('is a symbolic link or lies in a linked plugin directory');
            return;
        }

        if (!file_exists($path)) {
            return;
        }

        if (!is_file($path)) {
            $this->keep('is not a regular file');
            return;
        }

        $hash = hash_file('sha256', $path);
        if ($hash === false) {
            $this->keep('cannot be read');
            return;
        }

        if (!in_array($hash, $this->releasedHashes, strict: true)) {
            $this->keep('differs from every version phpMyFAQ shipped');
            return;
        }

        if (!unlink($path)) {
            $this->keep('could not be deleted');
            return;
        }

        $this->logger->info(sprintf('Removed "%s": the plugin %s no longer has this file.', $path, $this->plugin));
    }

    private function keep(string $reason): void
    {
        $this->logger->warning(sprintf(
            'The update kept "%s" because it %s. The plugin %s no longer has this file: remove it before %s can be installed.',
            $this->getPath(),
            $reason,
            $this->plugin,
            $this->plugin,
        ));
    }
}
