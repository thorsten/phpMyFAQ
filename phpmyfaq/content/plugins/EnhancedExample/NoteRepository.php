<?php

/**
 * Stores the notes of the Enhanced Example plugin. All SQL of the plugin lives here.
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

namespace phpMyFAQ\Plugin\EnhancedExample;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database;

/**
 * The table is created by Migration\CreateNotesTable and dropped when the plugin is uninstalled.
 * Like every repository of phpMyFAQ it runs portable SQL through the database driver: the table
 * prefix in front of the name, strings through escape(), integers through %d.
 *
 * A failed statement is never reported as an empty result. The default SQLite3 driver returns
 * false where the other drivers throw: a read turns false into NotesUnavailable, a write returns
 * false. Every method may also pass on what the driver throws.
 */
final readonly class NoteRepository
{
    public const string TABLE = 'faqplugin_enhanced_example_notes';

    /** Length of the note column. */
    public const int NOTE_MAX_LENGTH = 255;

    public function __construct(
        private Configuration $configuration,
    ) {
    }

    /**
     * @return bool false when the database refused the statement
     */
    public function add(string $note, int $created): bool
    {
        $db = $this->configuration->getDb();

        return (bool) $db->query(sprintf(
            "INSERT INTO %s (id, note, created) VALUES (%d, '%s', %d)",
            $this->table(),
            $db->nextId($this->table(), 'id'),
            $db->escape(mb_substr($note, 0, self::NOTE_MAX_LENGTH)),
            $created,
        ));
    }

    /**
     * @throws NotesUnavailable when the notes cannot be read
     */
    public function count(): int
    {
        $db = $this->configuration->getDb();
        $result = $db->query(sprintf('SELECT COUNT(id) AS amount FROM %s', $this->table()));
        $row = $result === false ? null : $db->fetchObject($result);
        if (!is_object($row)) {
            throw NotesUnavailable::table($this->table());
        }

        return (int) ($row->amount ?? 0);
    }

    /**
     * @return list<array{note: string, created: int}> newest first
     * @throws NotesUnavailable when the notes cannot be read
     */
    public function latest(int $limit): array
    {
        $db = $this->configuration->getDb();
        $result = $db->query(
            sprintf('SELECT note, created FROM %s ORDER BY created DESC, id DESC', $this->table()),
            0,
            $limit,
        );
        if ($result === false) {
            throw NotesUnavailable::table($this->table());
        }

        $notes = [];
        while (is_object($row = $db->fetchObject($result))) {
            $notes[] = ['note' => (string) $row->note, 'created' => (int) $row->created];
        }

        return $notes;
    }

    /**
     * @return bool false when the database refused the statement
     */
    public function deleteOlderThan(int $timestamp): bool
    {
        return (bool) $this->configuration
            ->getDb()
            ->query(sprintf('DELETE FROM %s WHERE created < %d', $this->table(), $timestamp));
    }

    private function table(): string
    {
        return Database::getTablePrefix() . self::TABLE;
    }
}
