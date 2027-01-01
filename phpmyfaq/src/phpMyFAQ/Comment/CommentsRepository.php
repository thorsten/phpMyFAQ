<?php

/**
 * Repository for comments-related database operations
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2025-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2025-11-04
 */

declare(strict_types=1);

namespace phpMyFAQ\Comment;

use phpMyFAQ\Configuration as CoreConfiguration;
use phpMyFAQ\Database;
use phpMyFAQ\Entity\Comment;
use phpMyFAQ\Entity\CommentType;

readonly class CommentsRepository implements CommentsRepositoryInterface
{
    public function __construct(
        private CoreConfiguration $coreConfiguration,
    ) {
    }

    /**
     * @return array<int, \stdClass>
     */
    public function fetchByReferenceIdAndType(int $referenceId, string $type): array
    {
        $sql = <<<SQL
                SELECT
                    id_comment, id, usr, email, comment, datum
                FROM
                    %sfaqcomments
                WHERE
                    type = '%s'
                AND
                    id = %d
            SQL;

        $query = sprintf(
            $sql,
            Database::getTablePrefix(),
            $this->coreConfiguration->getDb()->escape($type),
            $referenceId,
        );

        $result = $this->coreConfiguration->getDb()->query($query);
        $rows = $this->coreConfiguration->getDb()->fetchAll($result);
        return is_array($rows) ? $rows : [];
    }

    /**
     * Fetch comments with pagination and sorting
     *
     * @param int $referenceId Record ID
     * @param string $type Type (faq or page)
     * @param int $limit Items per page
     * @param int $offset Offset for pagination
     * @param string $sortField Field to sort by
     * @param string $sortOrder Sort order (ASC or DESC)
     * @return array<int, \stdClass>
     */
    public function fetchPaginated(
        int $referenceId,
        string $type,
        int $limit,
        int $offset,
        string $sortField = 'id_comment',
        string $sortOrder = 'ASC',
    ): array {
        $allowedSortFields = ['id_comment', 'id', 'usr', 'email', 'datum'];
        $sortField = in_array($sortField, $allowedSortFields, strict: true) ? $sortField : 'id_comment';
        $sortOrder = strtoupper($sortOrder) === 'DESC' ? 'DESC' : 'ASC';

        if ($limit < 1) {
            return [];
        }

        $sql = <<<SQL
                SELECT
                    id_comment, id, usr, email, comment, datum
                FROM
                    %sfaqcomments
                WHERE
                    type = '%s'
                AND
                    id = %d
                ORDER BY
                    %s %s
            SQL;

        $query = sprintf(
            $sql,
            Database::getTablePrefix(),
            $this->coreConfiguration->getDb()->escape($type),
            $referenceId,
            $sortField,
            $sortOrder,
        );

        // The row limit is rendered by the database driver in its own dialect: SQL Server knows no LIMIT.
        $result = $this->coreConfiguration->getDb()->query($query, $offset, $limit);
        $rows = $this->coreConfiguration->getDb()->fetchAll($result);
        return is_array($rows) ? $rows : [];
    }

    /**
     * Count total comments for a reference ID and type
     *
     * @param int $referenceId Record ID
     * @param string $type Type (faq or page)
     * @return int
     */
    public function countByReferenceIdAndType(int $referenceId, string $type): int
    {
        $sql = <<<SQL
                SELECT
                    COUNT(*) AS total
                FROM
                    %sfaqcomments
                WHERE
                    type = '%s'
                AND
                    id = %d
            SQL;

        $query = sprintf(
            $sql,
            Database::getTablePrefix(),
            $this->coreConfiguration->getDb()->escape($type),
            $referenceId,
        );

        $result = $this->coreConfiguration->getDb()->query($query);
        $row = $this->coreConfiguration->getDb()->fetchObject($result);
        if ($row !== false && $row !== null) {
            return (int) $row->total;
        }

        return 0;
    }

    public function insert(Comment $comment): bool
    {
        $commentId = $this->coreConfiguration->getDb()->nextId(
            Database::getTablePrefix() . 'faqcomments',
            'id_comment',
        );
        $comment->setId($commentId);

        $helpedValue = $comment->hasHelped();
        $helpedSql = $helpedValue === null ? 'NULL' : "'" . ($helpedValue ? 'y' : 'n') . "'";

        $sql = <<<SQL
                INSERT INTO
                    %sfaqcomments (id_comment, id, type, usr, email, comment, datum, helped)
                VALUES
                    (%d, %d, '%s', '%s', '%s', '%s', '%s', %s)
            SQL;

        $query = sprintf(
            $sql,
            Database::getTablePrefix(),
            $commentId,
            $comment->getRecordId(),
            $this->coreConfiguration->getDb()->escape($comment->getType()),
            $this->coreConfiguration->getDb()->escape($comment->getUsername()),
            $this->coreConfiguration->getDb()->escape($comment->getEmail()),
            $this->coreConfiguration->getDb()->escape($comment->getComment()),
            $this->coreConfiguration->getDb()->escape($comment->getDate()),
            $helpedSql,
        );

        return (bool) $this->coreConfiguration->getDb()->query($query);
    }

    public function deleteByTypeAndId(string $type, int $commentId): bool
    {
        $sql = <<<SQL
                DELETE FROM
                    %sfaqcomments
                WHERE
                    type = '%s'
                AND
                    id_comment = %d
            SQL;

        $query = sprintf(
            $sql,
            Database::getTablePrefix(),
            $this->coreConfiguration->getDb()->escape($type),
            $commentId,
        );

        return (bool) $this->coreConfiguration->getDb()->query($query);
    }

    /**
     * @return array<int, \stdClass>
     */
    public function countByTypeGroupedByRecordId(string $type = CommentType::FAQ): array
    {
        $sql = <<<SQL
                SELECT
                    COUNT(id) AS anz,
                    id
                FROM
                    %sfaqcomments
                WHERE
                    type = '%s'
                GROUP BY id
                ORDER BY id
            SQL;

        $query = sprintf($sql, Database::getTablePrefix(), $this->coreConfiguration->getDb()->escape($type));

        $result = $this->coreConfiguration->getDb()->query($query);
        $rows = $this->coreConfiguration->getDb()->fetchAll($result);
        return is_array($rows) ? $rows : [];
    }

    /**
     * @return array<int, \stdClass>
     */
    public function countByCategoryForFaq(): array
    {
        $sql = <<<SQL
                SELECT
                    COUNT(fc.id) AS number,
                    fcg.category_id AS category_id
                FROM
                    %sfaqcomments fc
                LEFT JOIN
                    %sfaqcategoryrelations fcg
                ON
                    fc.id = fcg.record_id
                WHERE
                    fc.type = '%s'
                GROUP BY fcg.category_id
                ORDER BY fcg.category_id
            SQL;

        $query = sprintf($sql, Database::getTablePrefix(), Database::getTablePrefix(), CommentType::FAQ);

        $result = $this->coreConfiguration->getDb()->query($query);
        $rows = $this->coreConfiguration->getDb()->fetchAll($result);
        return is_array($rows) ? $rows : [];
    }

    /**
     * @return array<int, \stdClass>
     */
    public function fetchAllWithCategories(string $type = CommentType::FAQ): array
    {
        $prefix = Database::getTablePrefix();
        $escapedType = $this->coreConfiguration->getDb()->escape($type);

        $query = '';
        if ($type === CommentType::FAQ) {
            $query = sprintf(
                'SELECT fc.id_comment AS comment_id, fc.id AS record_id, fcg.category_id, fc.usr AS username, '
                . 'fc.email AS email, fc.comment AS comment, fc.datum AS comment_date FROM %sfaqcomments fc '
                . "LEFT JOIN %sfaqcategoryrelations fcg ON fc.id = fcg.record_id WHERE type = '%s'",
                $prefix,
                $prefix,
                $escapedType,
            );
        }
        if ($type !== CommentType::FAQ) {
            $query = sprintf(
                'SELECT fc.id_comment AS comment_id, fc.id AS record_id, fc.usr AS username, fc.email AS email, '
                . "fc.comment AS comment, fc.datum AS comment_date FROM %sfaqcomments fc WHERE type = '%s'",
                $prefix,
                $escapedType,
            );
        }

        $result = $this->coreConfiguration->getDb()->query($query);
        $rows = $this->coreConfiguration->getDb()->fetchAll($result);
        return is_array($rows) ? $rows : [];
    }

    /**
     * @param array<int> $commentIds
     * @return array<int, int> record ID of every existing comment, keyed by comment ID
     */
    public function fetchRecordIdsByCommentIds(string $type, array $commentIds): array
    {
        $commentIds = self::positiveIds($commentIds);
        if ($commentIds === []) {
            return [];
        }

        $query = sprintf(
            "SELECT id_comment, id FROM %sfaqcomments WHERE type = '%s' AND id_comment IN (%s)",
            Database::getTablePrefix(),
            $this->coreConfiguration->getDb()->escape($type),
            implode(', ', $commentIds),
        );

        $recordIds = [];
        foreach ($this->fetchRows($query) as $row) {
            $recordIds[(int) $row->id_comment] = (int) $row->id;
        }

        return $recordIds;
    }

    /**
     * An FAQ without a category is listed with an empty category list for that translation;
     * an FAQ that does not exist is not listed at all.
     *
     * @param array<int> $faqIds
     * @return array<int, array<string, list<int>>> category IDs of every translation, keyed by FAQ ID and language
     */
    public function fetchFaqPlacements(array $faqIds): array
    {
        $faqIds = self::positiveIds($faqIds);
        if ($faqIds === []) {
            return [];
        }

        $prefix = Database::getTablePrefix();
        $query = sprintf(
            'SELECT fd.id AS faq_id, fd.lang AS faq_lang, fcr.category_id AS category_id FROM %sfaqdata fd '
            . 'LEFT JOIN %sfaqcategoryrelations fcr ON fd.id = fcr.record_id AND fd.lang = fcr.record_lang '
            . 'WHERE fd.id IN (%s)',
            $prefix,
            $prefix,
            implode(', ', $faqIds),
        );

        $placements = [];
        foreach ($this->fetchRows($query) as $row) {
            $faqId = (int) $row->faq_id;
            $language = (string) $row->faq_lang;

            $placements[$faqId][$language] ??= [];
            if (($row->category_id ?? null) !== null) {
                $placements[$faqId][$language][] = (int) $row->category_id;
            }
        }

        return $placements;
    }

    /**
     * @param array<int> $pageIds
     * @return array<int, list<string>> languages of every existing page, keyed by page ID
     */
    public function fetchPageLanguages(array $pageIds): array
    {
        $pageIds = self::positiveIds($pageIds);
        if ($pageIds === []) {
            return [];
        }

        $query = sprintf(
            'SELECT id, lang FROM %sfaqcustompages WHERE id IN (%s)',
            Database::getTablePrefix(),
            implode(', ', $pageIds),
        );

        $languages = [];
        foreach ($this->fetchRows($query) as $row) {
            $languages[(int) $row->id][] = (string) $row->lang;
        }

        return $languages;
    }

    /**
     * @return array<int, \stdClass>
     */
    private function fetchRows(string $query): array
    {
        $result = $this->coreConfiguration->getDb()->query($query);
        $rows = $this->coreConfiguration->getDb()->fetchAll($result);

        return is_array($rows) ? $rows : [];
    }

    /**
     * @param array<int> $ids
     * @return list<int>
     */
    private static function positiveIds(array $ids): array
    {
        return array_values(array_unique(array_filter(
            array_map(intval(...), $ids),
            static fn(int $id): bool => $id > 0,
        )));
    }

    public function isCommentAllowed(int $recordId, string $recordLang, string $commentType = 'faq'): bool
    {
        if (CommentType::PAGE === $commentType) {
            $query = sprintf(
                "SELECT allow_comments FROM %sfaqcustompages WHERE id = %d AND lang = '%s' AND page_type = 'news'",
                Database::getTablePrefix(),
                $recordId,
                $this->coreConfiguration->getDb()->escape($recordLang),
            );
            $row = $this->coreConfiguration->getDb()->fetchObject($this->coreConfiguration->getDb()->query($query));

            return $row instanceof \stdClass && (int) $row->allow_comments === 1;
        }

        $sql = <<<SQL
                SELECT
                    comment
                FROM
                    %sfaqdata
                WHERE
                    id = %d
                AND
                    lang = '%s'
            SQL;

        $query = sprintf(
            $sql,
            Database::getTablePrefix(),
            $recordId,
            $this->coreConfiguration->getDb()->escape($recordLang),
        );

        $result = $this->coreConfiguration->getDb()->query($query);
        $row = $this->coreConfiguration->getDb()->fetchObject($result);
        if ($row instanceof \stdClass) {
            return $row->comment === 'y';
        }

        return false;
    }
}
