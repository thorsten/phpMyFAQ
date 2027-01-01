<?php

/**
 * Creates the notes table of the Enhanced Example plugin.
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

namespace phpMyFAQ\Plugin\EnhancedExample\Migration;

use phpMyFAQ\Plugin\EnhancedExample\NoteRepository;
use phpMyFAQ\Setup\Migration\AbstractMigration;
use phpMyFAQ\Setup\Migration\Operations\OperationRecorder;
use phpMyFAQ\Setup\Migration\QueryBuilder\DialectFactory;
use Throwable;

/**
 * phpMyFAQ runs up() when the plugin is installed or updated and records the migration as
 * "plugin.enhanced-example.2.0.0" in faqmigrations; uninstalling the plugin runs down().
 */
final readonly class CreateNotesTable extends AbstractMigration
{
    public function getVersion(): string
    {
        return '2.0.0';
    }

    public function getDescription(): string
    {
        return 'Notes table of the Enhanced Example plugin';
    }

    public function up(OperationRecorder $recorder): void
    {
        // Guarded, so an interrupted installation can be repeated
        if ($this->notesTableExists()) {
            return;
        }

        $recorder->addSql(
            sprintf(
                'CREATE TABLE %s (id %s NOT NULL, note %s NOT NULL, created %s NOT NULL, PRIMARY KEY (id))%s',
                $this->table(NoteRepository::TABLE),
                $this->integerType(),
                $this->varcharType(NoteRepository::NOTE_MAX_LENGTH),
                // A Unix timestamp: 64 bits, so it does not overflow in 2038
                DialectFactory::createForType($this->dbType)->bigInteger(),
                $this->isMySql() ? ' DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB' : '',
            ),
            'Create ' . NoteRepository::TABLE,
        );
    }

    public function isReversible(): bool
    {
        return true;
    }

    public function down(OperationRecorder $recorder): void
    {
        // dropTableIfExists() adds the table prefix itself
        $recorder->addSql($this->dropTableIfExists(NoteRepository::TABLE), 'Drop ' . NoteRepository::TABLE);
    }

    /**
     * Some drivers throw on a missing table, others return an empty result.
     */
    private function notesTableExists(): bool
    {
        try {
            return $this->columnExists(NoteRepository::TABLE, 'id');
        } catch (Throwable) {
            return false;
        }
    }
}
