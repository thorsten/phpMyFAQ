<?php

/**
 * The main Comment class.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2006-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2006-07-23
 */

declare(strict_types=1);

namespace phpMyFAQ;

use DateTimeInterface;
use phpMyFAQ\Administration\Faq as AdminFaq;
use phpMyFAQ\Comment\CommentEvents;
use phpMyFAQ\Comment\CommentsRepository;
use phpMyFAQ\Comment\ModerationScope;
use phpMyFAQ\Entity\Comment;
use phpMyFAQ\Entity\CommentType;

/**
 * @package phpMyFAQ
 */
class Comments
{
    private CommentsRepository $commentsRepository;

    private CommentEvents $commentEvents;

    public function __construct(
        private readonly Configuration $configuration,
        ?CommentsRepository $commentsRepository = null,
    ) {
        $this->commentEvents = new CommentEvents($configuration);
        $this->commentsRepository = $commentsRepository ?? new CommentsRepository($configuration);
    }

    /**
     * Returns all user comments from a record by type.
     *
     * @param int $referenceId record id
     * @param string $type record type: {faq|page}
     *
     * @return Comment[]
     */
    public function getCommentsData(int $referenceId, string $type): array
    {
        $comments = [];

        $rows = $this->commentsRepository->fetchByReferenceIdAndType($referenceId, $type);
        foreach ($rows as $row) {
            $comment = new Comment();
            $comment
                ->setId((int) $row->id_comment)
                ->setRecordId((int) $row->id)
                ->setComment(Filter::sanitizeComment((string) $row->comment))
                ->setDate(Date::createIsoDateFromUnixTimestamp((int) $row->datum, DateTimeInterface::ATOM))
                ->setUsername((string) $row->usr)
                ->setEmail((string) $row->email)
                ->setType($type);
            $comments[] = $comment;
        }

        return $comments;
    }

    /**
     * Returns paginated user comments from a record by type.
     *
     * @param int $referenceId Record ID
     * @param string $type Record type: {faq|page}
     * @param int $limit Items per page
     * @param int $offset Offset for pagination
     * @param string $sortField Field to sort by
     * @param string $sortOrder Sort order (ASC or DESC)
     *
     * @return Comment[]
     */
    public function getCommentsDataPaginated(
        int $referenceId,
        string $type,
        int $limit,
        int $offset,
        string $sortField = 'id_comment',
        string $sortOrder = 'ASC',
    ): array {
        $comments = [];

        $rows = $this->commentsRepository->fetchPaginated($referenceId, $type, $limit, $offset, $sortField, $sortOrder);

        foreach ($rows as $row) {
            $comment = new Comment();
            $comment
                ->setId((int) $row->id_comment)
                ->setRecordId((int) $row->id)
                ->setComment(Filter::sanitizeComment((string) $row->comment))
                ->setDate(Date::createIsoDateFromUnixTimestamp((int) $row->datum, DateTimeInterface::ATOM))
                ->setUsername((string) $row->usr)
                ->setEmail((string) $row->email)
                ->setType($type);
            $comments[] = $comment;
        }

        return $comments;
    }

    /**
     * Count total comments for a reference ID and type.
     *
     * @param int $referenceId Record ID
     * @param string $type Record type: {faq|page}
     * @return int
     */
    public function countComments(int $referenceId, string $type): int
    {
        return $this->commentsRepository->countByReferenceIdAndType($referenceId, $type);
    }

    /**
     * Adds a new comment.
     */
    public function create(Comment $comment): bool
    {
        $created = $this->commentsRepository->insert($comment);
        $this->commentEvents->created($created, $comment);

        return $created;
    }

    /**
     * Deletes a comment.
     *
     * @param int    $commentId Comment id
     */
    public function delete(string $type, int $commentId): bool
    {
        $deleted = $this->commentsRepository->deleteByTypeAndId($type, $commentId);
        $this->commentEvents->deleted($deleted, $type, $commentId);

        return $deleted;
    }

    /**
     * Returns the number of comments of each FAQ record as an array.
     *
     * @param string $type Type of comment: faq or page
     * @return array<int, int>
     */
    public function getNumberOfComments(string $type = CommentType::FAQ): array
    {
        $num = [];

        $rows = $this->commentsRepository->countByTypeGroupedByRecordId($type);
        foreach ($rows as $row) {
            $num[(int) $row->id] = (int) $row->anz;
        }

        return $num;
    }

    /**
     * Returns the number of comments of each category as an array.
     * @return array<int>
     */
    public function getNumberOfCommentsByCategory(): array
    {
        $numbers = [];

        $rows = $this->commentsRepository->countByCategoryForFaq();
        foreach ($rows as $row) {
            $numbers[(int) $row->category_id] = (int) $row->number;
        }

        return $numbers;
    }

    /**
     * Returns all comments with their categories.
     *
     * @param string $type Type of comment: faq or page
     * @return Comment[]
     */
    public function getAllComments(string $type = CommentType::FAQ): array
    {
        $comments = [];

        $rows = $this->commentsRepository->fetchAllWithCategories($type);
        foreach ($rows as $row) {
            $comment = new Comment();
            $comment
                ->setId((int) $row->comment_id)
                ->setRecordId((int) $row->record_id)
                ->setType($type)
                ->setComment(Filter::sanitizeComment((string) $row->comment))
                ->setDate((string) $row->comment_date)
                ->setUsername((string) $row->username)
                ->setEmail((string) $row->email);

            if (($row->category_id ?? null) !== null) {
                $comment->setCategoryId((int) $row->category_id);
            }

            $comments[] = $comment;
        }

        return $comments;
    }

    /**
     * Returns the comments the scope allows to moderate, with their categories.
     *
     * @param string $type Type of comment: faq or page
     * @return Comment[]
     */
    public function getCommentsWithin(ModerationScope $scope, string $type = CommentType::FAQ): array
    {
        $comments = $this->getAllComments($type);
        if ($scope->isUnrestricted()) {
            return $comments;
        }

        $allowedRecords = $this->recordsWithin($scope, $type, array_map(
            static fn(Comment $comment): int => $comment->getRecordId(),
            $comments,
        ));

        return array_values(array_filter(
            $comments,
            static fn(Comment $comment): bool => $allowedRecords[$comment->getRecordId()] ?? false,
        ));
    }

    /**
     * Returns those of the given comments the scope does not allow to moderate. Comments that
     * do not exist are not reported: there is nothing to protect.
     *
     * @param string     $type Type of comment: faq or page
     * @param array<int> $commentIds
     * @return list<int>
     */
    public function findCommentsOutside(ModerationScope $scope, string $type, array $commentIds): array
    {
        if ($scope->isUnrestricted()) {
            return [];
        }

        $recordIds = $this->commentsRepository->fetchRecordIdsByCommentIds($type, $commentIds);
        $allowedRecords = $this->recordsWithin($scope, $type, array_values($recordIds));

        return array_keys(array_filter(
            $recordIds,
            static fn(int $recordId): bool => !($allowedRecords[$recordId] ?? false),
        ));
    }

    /**
     * @param array<int> $recordIds
     * @return array<int, bool> whether the scope allows the comments of the record, keyed by record ID
     */
    private function recordsWithin(ModerationScope $scope, string $type, array $recordIds): array
    {
        $recordIds = array_values(array_unique($recordIds));
        $allowed = [];

        if ($type === CommentType::FAQ) {
            $placements = $this->commentsRepository->fetchFaqPlacements($recordIds);
            $adminFaq = new AdminFaq($this->configuration);
            foreach ($recordIds as $recordId) {
                $allowed[$recordId] = $scope->allowsFaqComment(
                    $placements[$recordId] ?? [],
                    static fn(): bool => $adminFaq->isPermittedByRecordAcl($recordId, $scope->userId, $scope->groupIds),
                );
            }

            return $allowed;
        }

        $languages = $this->commentsRepository->fetchPageLanguages($recordIds);
        foreach ($recordIds as $recordId) {
            $allowed[$recordId] = $scope->allowsPageComment($languages[$recordId] ?? []);
        }

        return $allowed;
    }

    /**
     * Checks if comments are disabled for the FAQ record.
     *
     * @param int    $recordId ID of the FAQ or page
     * @param string $recordLang  Language
     * @param string $commentType Type of comment: faq or page
     * @return bool false, if comments are disabled
     */
    public function isCommentAllowed(int $recordId, string $recordLang, string $commentType = 'faq'): bool
    {
        return $this->commentsRepository->isCommentAllowed($recordId, $recordLang, $commentType);
    }
}
