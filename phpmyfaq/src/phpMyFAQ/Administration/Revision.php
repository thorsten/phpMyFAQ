<?php

/**
 * The FAQ revisions class.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2020-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2020-11-01
 */

declare(strict_types=1);

namespace phpMyFAQ\Administration;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database;

/**
 * Class Revision
 *
 * @package phpMyFAQ
 */
readonly class Revision
{
    /**
     * Revision constructor.
     */
    public function __construct(
        private Configuration $configuration,
    ) {
    }

    /**
     * Adds a new revision from a given FAQ ID and FAQ language
     */
    public function create(int $faqId, string $faqLanguage): bool
    {
        // The destination column list is required, not cosmetic: without it, values bind to
        // %sfaqdata_revisions by physical column position, and a fresh install does not agree
        // with an upgraded install on where every column physically sits (ALTER TABLE ADD
        // COLUMN appends a column at the end on every dialect, while a fresh install places it
        // wherever DatabaseSchema declares it).
        $query = sprintf(
            "
            INSERT INTO
                %sfaqdata_revisions
                (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content, author,
                email, comment, updated, date_start, date_end, created, notes, sticky_order)
            SELECT
                id, lang, solution_id, revision_id + 1, status, sticky, keywords, thema, content, author,
                email, comment, updated, date_start, date_end, created, notes, sticky_order
            FROM
                %sfaqdata
            WHERE
                id = %d
              AND
                lang = '%s'",
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            $faqId,
            $this->configuration->getDb()->escape($faqLanguage),
        );

        $copied = $this->configuration->getDb()->query($query);

        // The copy is written first, and only a stored copy discards anything: should the
        // discarding fail the FAQ keeps more history than configured, and a copy that never
        // arrived must not cost the FAQ its oldest revision either.
        if ($copied !== false) {
            $this->discardRevisionsAboveMaximum($faqId, $faqLanguage);
        }

        return true;
    }

    /**
     * Keeps the newest records.numberMaxStoredRevisions revisions of this FAQ and language and
     * discards the older ones. A value below one, and a configuration that does not carry the
     * setting at all, keep every revision.
     */
    private function discardRevisionsAboveMaximum(int $faqId, string $faqLanguage): void
    {
        $maximum = (int) $this->configuration->get(item: 'records.numberMaxStoredRevisions');
        if ($maximum < 1) {
            return;
        }

        $database = $this->configuration->getDb();
        $language = $database->escape($faqLanguage);

        $result = $database->query(sprintf(
            "SELECT revision_id FROM %sfaqdata_revisions
            WHERE id = %d AND lang = '%s' ORDER BY revision_id DESC",
            Database::getTablePrefix(),
            $faqId,
            $language,
        ));

        $revisionIds = [];
        while (true) {
            $row = $database->fetchObject($result);
            if ($row === false || $row === null) {
                break;
            }

            $revisionIds[] = (int) $row->revision_id;
        }

        // The ids to drop are listed one by one: a LIMIT inside the sub-query of a DELETE is
        // not portable across the databases phpMyFAQ supports.
        $obsolete = array_slice($revisionIds, $maximum);
        if ($obsolete === []) {
            return;
        }

        $database->query(sprintf(
            "DELETE FROM %sfaqdata_revisions WHERE id = %d AND lang = '%s' AND revision_id IN (%s)",
            Database::getTablePrefix(),
            $faqId,
            $language,
            implode(separator: ', ', array: $obsolete),
        ));
    }

    /**
     * Gets all revisions from a given FAQ ID and FAQ language
     *
     * @return list<array{revision_id: int, updated: string, author: string}>
     */
    public function get(int $faqId, string $faqLanguage, string $faqAuthor): array
    {
        $revisionData = [];

        $query = sprintf(
            "SELECT 
                revision_id, updated, author FROM %sfaqdata_revisions
            WHERE
                id = %d
            AND
                lang = '%s'
            ORDER BY 
                revision_id",
            Database::getTablePrefix(),
            $faqId,
            $this->configuration->getDb()->escape($faqLanguage),
        );

        $result = $this->configuration->getDb()->query($query);

        if ($this->configuration->getDb()->numRows($result) > 0) {
            while (true) {
                $row = $this->configuration->getDb()->fetchObject($result);
                if ($row === false || $row === null) {
                    break;
                }

                $revisionData[] = [
                    'revision_id' => (int) $row->revision_id,
                    'updated' => $faqId === 0 ? date(format: 'YmdHis') : (string) $row->updated,
                    'author' => $faqId === 0 ? ucfirst($faqAuthor) : (string) $row->author,
                ];
            }
        }

        return $revisionData;
    }

    /**
     * Deletes all revisions for a given FAQ ID and FAQ language
     */
    public function delete(int $faqId, string $faqLanguage): bool
    {
        $query = sprintf(
            "DELETE FROM %sfaqdata_revisions WHERE id = %d AND lang = '%s'",
            Database::getTablePrefix(),
            $faqId,
            $this->configuration->getDb()->escape($faqLanguage),
        );

        return (bool) $this->configuration->getDb()->query($query);
    }
}
