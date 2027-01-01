<?php

/**
 * Question Repository.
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
 * @since     2025-11-10
 */

declare(strict_types=1);

namespace phpMyFAQ\Question;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Entity\QuestionEntity;

readonly class QuestionRepository
{
    public function __construct(
        private Configuration $configuration,
    ) {
    }

    /**
     * Adds a new question to the database and returns its new id, 0 on failure.
     */
    public function add(QuestionEntity $questionEntity): int
    {
        $questionId = $this->configuration->getDb()->nextId(Database::getTablePrefix() . 'faqquestions', column: 'id');
        $query = sprintf(
            "
            INSERT INTO
                %sfaqquestions
            (id, lang, username, email, category_id, question, created, is_visible, answer_id)
                VALUES
            (%d, '%s', '%s', '%s', %d, '%s', '%s', '%s', %d)",
            Database::getTablePrefix(),
            $questionId,
            $this->configuration->getDb()->escape($questionEntity->getLanguage()),
            $this->configuration->getDb()->escape($questionEntity->getUsername()),
            $this->configuration->getDb()->escape($questionEntity->getEmail()),
            $questionEntity->getCategoryId(),
            $this->configuration->getDb()->escape($questionEntity->getQuestion()),
            date(format: 'YmdHis'),
            $questionEntity->isVisible() ? 'Y' : 'N',
            0,
        );

        return $this->configuration->getDb()->query($query) !== false ? $questionId : 0;
    }

    /**
     * Deletes a question from the database.
     *
     * @param int $questionId Question ID
     * @param string $language Language code
     */
    public function delete(int $questionId, string $language): bool
    {
        $db = $this->configuration->getDb();
        $delete = sprintf(
            "DELETE FROM %sfaqquestions WHERE id = %d AND lang = '%s'",
            Database::getTablePrefix(),
            $questionId,
            $db->escape($language),
        );

        return (bool) $db->query($delete);
    }

    /**
     * Returns a question by ID and language.
     *
     * @param int $questionId Question ID
     * @param string $language Language code
     * @return array<string, int|string>
     */
    public function getById(int $questionId, string $language): array
    {
        $question = [];
        $db = $this->configuration->getDb();

        $query = sprintf("
            SELECT
                 id, lang, username, email, category_id, question, created, is_visible
            FROM
                %sfaqquestions
            WHERE
                id = %d
            AND
                lang = '%s'", Database::getTablePrefix(), $questionId, $db->escape($language));

        $result = $db->query($query);
        if ($result !== false) {
            $row = $db->fetchObject($result);
            if ($row instanceof \stdClass) {
                return [
                    'id' => (int) $row->id,
                    'lang' => (string) $row->lang,
                    'username' => (string) $row->username,
                    'email' => (string) $row->email,
                    'category_id' => (int) $row->category_id,
                    'question' => (string) $row->question,
                    'created' => (string) $row->created,
                    'is_visible' => (string) $row->is_visible,
                ];
            }
        }

        return $question;
    }

    /**
     * Returns all questions for a given language.
     *
     * @param string $language Language code
     * @param bool $showAll Whether to show all questions or only visible ones
     * @return array<int, array<string, int|string>>
     */
    public function getAll(string $language, bool $showAll = true): array
    {
        $questions = [];
        $db = $this->configuration->getDb();
        $langFilter = $language !== '' ? sprintf("AND lang = '%s'", $db->escape($language)) : '';

        $query = sprintf(
            '
            SELECT
                id, lang, username, email, category_id, question, created, answer_id, is_visible
            FROM
                %sfaqquestions
            WHERE
                1 = 1 %s %s
            ORDER BY
                created ASC',
            Database::getTablePrefix(),
            $langFilter,
            $showAll === false ? " AND is_visible = 'Y'" : '',
        );

        $result = $this->configuration->getDb()->query($query);
        if ($result !== false) {
            while (true) {
                $row = $this->configuration->getDb()->fetchObject($result);
                if (!is_object($row)) {
                    break;
                }

                $questions[] = [
                    'id' => (int) $row->id,
                    'lang' => (string) $row->lang,
                    'username' => (string) $row->username,
                    'email' => (string) $row->email,
                    'category_id' => (int) $row->category_id,
                    'question' => (string) $row->question,
                    'created' => (string) $row->created,
                    'answer_id' => (int) $row->answer_id,
                    'is_visible' => (string) $row->is_visible,
                ];
            }
        }

        return $questions;
    }

    /**
     * Returns the visibility of a question.
     *
     * @param int $questionId Question ID
     * @param string $language Language code
     */
    public function getVisibility(int $questionId, string $language): string
    {
        $db = $this->configuration->getDb();
        $query = sprintf(
            "SELECT is_visible FROM %sfaqquestions WHERE id = %d AND lang = '%s'",
            Database::getTablePrefix(),
            $questionId,
            $db->escape($language),
        );

        $result = $db->query($query);
        if ($db->numRows($result) > 0) {
            $row = $db->fetchObject($result);

            return $row instanceof \stdClass ? (string) $row->is_visible : '';
        }

        return '';
    }

    /**
     * Sets the visibility of a question.
     *
     * @param int $questionId Question ID
     * @param string $isVisible Visibility status
     * @param string $language Language code
     */
    public function setVisibility(int $questionId, string $isVisible, string $language): bool
    {
        $db = $this->configuration->getDb();
        $query = sprintf(
            "UPDATE %sfaqquestions SET is_visible = '%s' WHERE id = %d AND lang = '%s'",
            Database::getTablePrefix(),
            $db->escape($isVisible),
            $questionId,
            $db->escape($language),
        );

        return (bool) $db->query($query);
    }

    /**
     * Updates the answer_id field for a question.
     *
     * @param int $openQuestionId Question ID
     * @param int $faqId FAQ ID
     * @param int $categoryId Category ID
     * @param string $language Language code
     */
    public function updateQuestionAnswer(int $openQuestionId, int $faqId, int $categoryId, string $language): bool
    {
        $db = $this->configuration->getDb();
        $query = sprintf(
            "UPDATE %sfaqquestions SET answer_id = %d, category_id = %d WHERE id = %d AND lang = '%s'",
            Database::getTablePrefix(),
            $faqId,
            $categoryId,
            $openQuestionId,
            $db->escape($language),
        );

        return (bool) $db->query($query);
    }

    /**
     * Reopens an answered question by clearing its answer reference.
     * Returns true only when a question actually transitioned back to open.
     */
    public function reopen(int $questionId): bool
    {
        $db = $this->configuration->getDb();
        $query = sprintf(
            'UPDATE %sfaqquestions SET answer_id = 0 WHERE id = %d AND answer_id <> 0',
            Database::getTablePrefix(),
            $questionId,
        );

        return $db->query($query) !== false && $db->affectedRows() > 0;
    }
}
