<?php

/**
 * A plugin migration under the tracking key of its plugin.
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
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use InvalidArgumentException;
use phpMyFAQ\Setup\Migration\MigrationInterface;
use phpMyFAQ\Setup\Migration\Operations\OperationRecorder;

/**
 * faqmigrations tracks core migrations by their phpMyFAQ version. A plugin migration is tracked as
 * "plugin.<slug>.<version>", so it can never be mistaken for a core migration or for a migration of
 * another plugin.
 */
final readonly class ScopedPluginMigration implements MigrationInterface
{
    /** Length of the faqmigrations.version column. */
    private const int KEY_MAX_LENGTH = 50;

    /** Letters, digits, ".", "_" and "-", starting with a letter or digit: no quote, no wildcard, no newline. */
    private const string VERSION_PATTERN = '/^[0-9A-Za-z][0-9A-Za-z._-]*$/D';

    private string $key;

    /**
     * @throws InvalidArgumentException when the version is no plain version or the key gets too long
     */
    public function __construct(
        string $slug,
        private MigrationInterface $migration,
    ) {
        $version = $migration->getVersion();
        if (preg_match(self::VERSION_PATTERN, $version) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'A migration of plugin "%s" has the version "%s"; a migration version consists of letters, digits, ".", "_" and "-" and starts with a letter or digit.',
                $slug,
                addcslashes($version, characters: "\0..\37"),
            ));
        }

        $this->key = 'plugin.' . $slug . '.' . $version;
        if (strlen($this->key) > self::KEY_MAX_LENGTH) {
            throw new InvalidArgumentException(sprintf(
                'The migration key "%s" is longer than %d characters; shorten the version of the migration.',
                $this->key,
                self::KEY_MAX_LENGTH,
            ));
        }
    }

    public function getVersion(): string
    {
        return $this->key;
    }

    public function getDependencies(): array
    {
        return [];
    }

    public function getDescription(): string
    {
        return $this->migration->getDescription();
    }

    public function up(OperationRecorder $recorder): void
    {
        $this->migration->up($recorder);
    }

    public function down(OperationRecorder $recorder): void
    {
        $this->migration->down($recorder);
    }

    public function isReversible(): bool
    {
        return $this->migration->isReversible();
    }
}
