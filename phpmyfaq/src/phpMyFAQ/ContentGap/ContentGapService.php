<?php

/**
 * Service of the content gap analytics.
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

namespace phpMyFAQ\ContentGap;

use DateTimeImmutable;
use phpMyFAQ\Enums\RatingFeedbackReason;
use phpMyFAQ\Faq\QueryHelper;

/**
 * What visitors looked for and did not find, and which FAQs disappoint them.
 */
final readonly class ContentGapService
{
    public const int MAX_COMMENT_LENGTH = 500;

    public function __construct(
        private ContentGapRepository $repository,
    ) {
    }

    /**
     * @return list<ZeroResultSearch>
     */
    public function getZeroResultSearches(ContentGapFilter $filter): array
    {
        return $this->repository->findZeroResultSearches($filter);
    }

    /**
     * The lowest rated FAQs among those the requester may read.
     *
     * @return list<LowRatedFaq>
     */
    public function getLowestRatedFaqs(ContentGapFilter $filter, QueryHelper $requester): array
    {
        $faqs = $this->repository->findLowestRatedFaqs($filter, $requester);
        $counts = $this->repository->countFeedbackReasons(array_column($faqs, 'faqId'), $filter);

        return array_map(
            static fn(array $faq): LowRatedFaq => new LowRatedFaq(
                $faq['faqId'],
                $faq['language'],
                $faq['question'],
                $faq['averageRating'],
                $faq['votes'],
                self::reasonCounts($counts[ContentGapRepository::feedbackKey($faq['faqId'], $faq['language'])] ?? []),
            ),
            $faqs,
        );
    }

    /**
     * All reasons in enum order, zero when nobody chose one. Stored values that are no longer
     * a reason are ignored.
     *
     * @param array<string, int> $stored
     * @return array<string, int>
     */
    private static function reasonCounts(array $stored): array
    {
        $counts = [];
        foreach (RatingFeedbackReason::cases() as $reason) {
            $counts[$reason->value] = $stored[$reason->value] ?? 0;
        }

        return $counts;
    }

    /**
     * @return list<UnansweredQuestion>
     */
    public function getUnansweredQuestions(ContentGapFilter $filter): array
    {
        return $this->repository->findUnansweredQuestions($filter);
    }

    /**
     * Stores why a visitor found a FAQ not helpful. Nothing about the visitor is stored.
     *
     * @throws \RuntimeException if the feedback could not be stored
     */
    public function recordFeedback(int $faqId, string $language, RatingFeedbackReason $reason, ?string $comment): void
    {
        $comment = $comment === null ? '' : trim(strip_tags($comment));
        $comment = mb_substr($comment, start: 0, length: self::MAX_COMMENT_LENGTH);

        $this->repository->addFeedback($faqId, $language, $reason, $comment === '' ? null : $comment);
    }

    /**
     * The latest comments of each of the given FAQs, newest first.
     *
     * @param list<LowRatedFaq> $faqs
     * @return array<string, list<string>> at most $limit comments keyed by "<faqId>:<language>"
     */
    public function getFeedbackComments(array $faqs, int $limit = 20): array
    {
        return $this->repository->findFeedbackComments(
            array_map(static fn(LowRatedFaq $faq): array => [$faq->faqId, $faq->language], $faqs),
            max(1, $limit),
        );
    }

    /**
     * Deletes content gap data older than the cutoff and returns the number of deleted rows.
     *
     * @throws \RuntimeException if the database rejects a delete
     */
    public function purgeOlderThan(DateTimeImmutable $cutoff): int
    {
        return $this->repository->deleteZeroResultSearches($cutoff) + $this->repository->deleteFeedback($cutoff);
    }

    /**
     * @throws \RuntimeException if the database rejects a delete
     */
    public function clear(): void
    {
        $this->repository->deleteZeroResultSearches();
        $this->repository->deleteFeedback();
    }
}
