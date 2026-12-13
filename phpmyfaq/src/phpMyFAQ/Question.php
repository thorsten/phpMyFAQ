<?php

/**
 * The main Question class.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2019-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2019-11-22
 */

declare(strict_types=1);

namespace phpMyFAQ;

use phpMyFAQ\Entity\QuestionEntity;
use phpMyFAQ\Question\QuestionEvents;
use phpMyFAQ\Question\QuestionRepository;

/**
 * Class Question
 *
 * @package phpMyFAQ
 */
readonly class Question
{
    private QuestionRepository $questionRepository;

    /**
     * Question constructor.
     */
    public function __construct(
        private Configuration $configuration,
    ) {
        $this->questionRepository = new QuestionRepository($configuration);
    }

    /**
     * Adds a new question and returns its new id, 0 on failure.
     */
    public function add(QuestionEntity $questionEntity): int
    {
        $questionId = $this->questionRepository->add($questionEntity);
        new QuestionEvents($this->configuration)->submitted($questionId, $questionEntity);

        return $questionId;
    }

    /**
     * Deletes a question for the table "faqquestions".
     */
    public function delete(int $questionId): bool
    {
        $language = $this->configuration->getLanguage()->getLanguage();
        $deleted = $this->questionRepository->delete($questionId, $language);
        new QuestionEvents($this->configuration)->deleted($deleted, $questionId, $language);

        return $deleted;
    }

    /**
     * Returns a new question.
     *
     * @return array<string, int|string>
     */
    public function get(int $questionId): array
    {
        return $this->questionRepository->getById($questionId, $this->configuration->getLanguage()->getLanguage());
    }

    /**
     * Returns a question only if it exists in the current language and is publicly visible,
     * otherwise an empty array. Public read paths must use this instead of get(), which also
     * returns questions still waiting for moderation (is_visible = 'N').
     *
     * @return array<string, int|string>
     */
    public function getVisible(int $questionId): array
    {
        $question = $this->get($questionId);

        if ($question === [] || ($question['is_visible'] ?? 'N') !== 'Y') {
            return [];
        }

        return $question;
    }

    /**
     * Returns all open questions.
     *
     * @return QuestionEntity[]
     */
    public function getAll(bool $showAll = true, ?string $language = null): array
    {
        $questions = [];
        $targetLang = $language ?? $this->configuration->getLanguage()->getLanguage();
        $rows = $this->questionRepository->getAll($targetLang, $showAll);

        foreach ($rows as $row) {
            $question = new QuestionEntity();
            $question
                ->setId((int) $row['id'])
                ->setLanguage((string) $row['lang'])
                ->setUsername((string) $row['username'])
                ->setEmail((string) $row['email'])
                ->setCategoryId((int) $row['category_id'])
                ->setQuestion((string) $row['question'])
                ->setCreated(Date::createIsoDate((string) $row['created']))
                ->setAnswerId((int) $row['answer_id'])
                ->setIsVisible($row['is_visible'] === 'Y');

            $questions[] = $question;
        }

        return $questions;
    }

    /**
     * Returns the visibility of a question.
     */
    public function getVisibility(int $questionId): string
    {
        return $this->questionRepository->getVisibility(
            $questionId,
            $this->configuration->getLanguage()->getLanguage(),
        );
    }

    /**
     * Sets the visibility of a question.
     */
    public function setVisibility(int $questionId, string $isVisible): bool
    {
        return $this->questionRepository->setVisibility(
            $questionId,
            $isVisible,
            $this->configuration->getLanguage()->getLanguage(),
        );
    }

    /**
     * Updates field answer_id in the table "faqquestion".
     */
    public function updateQuestionAnswer(int $openQuestionId, int $faqId, int $categoryId): bool
    {
        $language = $this->configuration->getLanguage()->getLanguage();
        $answered = $this->questionRepository->updateQuestionAnswer($openQuestionId, $faqId, $categoryId, $language);
        new QuestionEvents($this->configuration)->answered($answered, $openQuestionId, $language, $faqId, $categoryId);

        return $answered;
    }

    /**
     * Reopens an answered question.
     */
    public function reopen(int $questionId): bool
    {
        return $this->questionRepository->reopen($questionId);
    }
}
