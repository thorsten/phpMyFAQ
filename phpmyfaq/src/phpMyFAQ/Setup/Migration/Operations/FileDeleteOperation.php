<?php

/**
 * File delete operation for migrations.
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
 * @since     2026-12-07
 */

declare(strict_types=1);

namespace phpMyFAQ\Setup\Migration\Operations;

/**
 * Deletes the files matching a glob pattern. No match is a success, so the operation is safe to re-run.
 */
readonly class FileDeleteOperation implements OperationInterface
{
    public function __construct(
        private string $pattern,
    ) {
    }

    public function getType(): string
    {
        return 'file_delete';
    }

    public function getDescription(): string
    {
        return sprintf('Delete files: %s', $this->shortenPath($this->pattern));
    }

    public function getPattern(): string
    {
        return $this->pattern;
    }

    public function execute(): bool
    {
        $files = glob($this->pattern);
        if ($files === false) {
            return false;
        }

        $deletedAll = true;
        foreach ($files as $file) {
            if (!is_file($file)) {
                continue;
            }

            if (!unlink($file)) {
                $deletedAll = false;
            }
        }

        return $deletedAll;
    }

    public function toArray(): array
    {
        return [
            'type' => $this->getType(),
            'description' => $this->getDescription(),
            'pattern' => $this->pattern,
        ];
    }

    private function shortenPath(string $path): string
    {
        // Remove common prefixes to shorten the path for display
        if (defined('PMF_ROOT_DIR')) {
            $path = str_replace(search: (string) PMF_ROOT_DIR, replace: '', subject: $path);
        }

        return $path;
    }
}
