<?php

/**
 * Reads FAQs for the widget, always as a guest.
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
 * @since     2026-12-17
 */

declare(strict_types=1);

namespace phpMyFAQ\Widget;

use Override;
use phpMyFAQ\Category;
use phpMyFAQ\Configuration;
use phpMyFAQ\Faq\FaqRepository;
use phpMyFAQ\Faq\ReadScope;
use phpMyFAQ\Helper\FaqHelper;
use phpMyFAQ\Link;
use phpMyFAQ\Link\Util\TitleSlugifier;
use phpMyFAQ\Search;
use phpMyFAQ\Strings;
use phpMyFAQ\Tags;
use stdClass;

final readonly class WidgetContent implements WidgetContentReader
{
    public const int MAX_FAQS = 10;
    public const int MIN_TERM_LENGTH = 3;

    private const int GUEST_USER = -1;
    private const array GUEST_GROUPS = [-1];
    private const int EXCERPT_LENGTH = 160;

    /** Candidates checked per query; unreadable ones drop out, so batches follow until enough remain. */
    private const int CANDIDATE_BATCH = 60;

    /** The most visited FAQs are read in batches of this size, at most MAX_POPULAR_BATCHES of them. */
    private const int POPULAR_BATCH = 20;
    private const int MAX_POPULAR_BATCHES = 5;

    public function __construct(
        private Configuration $configuration,
        private Search $search,
        private Tags $tags,
        private WidgetFaqRepository $widgetFaqRepository,
    ) {
    }

    /**
     * Matches of the search term first, then FAQs with one of the tags, then FAQs of the
     * categories, then sticky FAQs, then the most visited.
     *
     * @param list<int>    $categoryIds
     * @param list<string> $tags
     * @return list<WidgetFaq>
     */
    #[Override]
    public function startList(array $categoryIds, array $tags, string $searchTerm): array
    {
        $faqRepository = $this->guestRepository();
        $groupSupport = $this->groupSupport();

        $candidates = $this->searchHitIds($searchTerm);

        foreach ($tags as $tag) {
            array_push($candidates, ...$this->tags->getFaqsByIntersectionTags([$tag]));
        }

        foreach ($categoryIds as $categoryId) {
            $rows = $faqRepository->fetchAvailableFaqsByCategoryId(
                $categoryId,
                'fd',
                'id',
                'ASC',
                self::GUEST_USER,
                self::GUEST_GROUPS,
                $groupSupport,
            );
            array_push($candidates, ...$this->rowIds($rows));
        }

        array_push(
            $candidates,
            ...$this->rowIds($faqRepository->fetchStickyFaqs(self::GUEST_USER, self::GUEST_GROUPS, $groupSupport)),
        );

        $faqs = $this->readable($candidates, self::MAX_FAQS);

        // The most visited FAQs fill the rest. Their ids are not filtered for guests, so further
        // batches follow while unreadable ones leave places empty.
        $language = $this->configuration->getLanguage()->getLanguage();
        for ($batch = 0; count($faqs) < self::MAX_FAQS && $batch < self::MAX_POPULAR_BATCHES; ++$batch) {
            $ids = $this->widgetFaqRepository->fetchMostVisitedFaqIds(
                $language,
                self::POPULAR_BATCH,
                $batch * self::POPULAR_BATCH,
            );

            $shown = array_map(static fn(WidgetFaq $faq): int => $faq->id, $faqs);
            array_push($faqs, ...$this->readable(
                array_values(array_diff($ids, $shown)),
                self::MAX_FAQS - count($faqs),
            ));

            if (count($ids) < self::POPULAR_BATCH) {
                break;
            }
        }

        return $faqs;
    }

    /**
     * @param list<int> $categoryIds Empty for all categories
     * @return list<WidgetFaq>
     */
    #[Override]
    public function search(string $term, array $categoryIds): array
    {
        return $this->readable($this->searchHitIds($term), self::MAX_FAQS, $categoryIds);
    }

    #[Override]
    public function faq(int $faqId): ?WidgetFaq
    {
        return $this->readable([$faqId], limit: 1)[0] ?? null;
    }

    /**
     * The one gate of the widget: whatever proposed the ids, only FAQs that are published,
     * inside their publication window and readable by a guest through a category a guest may
     * enter come back, in the order of the candidates.
     *
     * The candidates are checked in batches, until $limit readable FAQs are found or the
     * candidates run out, so unreadable candidates never crowd out readable ones behind them.
     * With $categoryIds, only FAQs listed in one of these categories count.
     *
     * @param list<int> $candidateIds
     * @param list<int> $categoryIds Empty for all categories
     * @return list<WidgetFaq>
     */
    private function readable(array $candidateIds, int $limit = PHP_INT_MAX, array $categoryIds = []): array
    {
        $candidateIds = array_values(array_unique(array_filter($candidateIds, static fn(int $id): bool => $id > 0)));

        $faqs = [];
        foreach (array_chunk($candidateIds, self::CANDIDATE_BATCH) as $batch) {
            array_push($faqs, ...$this->readableBatch($batch, $limit - count($faqs), $categoryIds));
            if (count($faqs) >= $limit) {
                return $faqs;
            }
        }

        return $faqs;
    }

    /**
     * Answers are prepared only for the FAQs that are kept, at most $limit of them.
     *
     * @param list<int> $candidateIds
     * @param list<int> $categoryIds Empty for all categories
     * @return list<WidgetFaq>
     */
    private function readableBatch(array $candidateIds, int $limit, array $categoryIds): array
    {
        $rows = $this->guestRepository()->fetchFaqsByIds(
            implode(',', $candidateIds),
            true,
            self::GUEST_USER,
            self::GUEST_GROUPS,
            $this->groupSupport(),
        );

        /** @var array<int, stdClass> $rowsByFaq */
        $rowsByFaq = [];
        /** @var array<int, list<int>> $categoriesByFaq */
        $categoriesByFaq = [];
        foreach ($rows as $row) {
            if ($row->category_id === null) {
                continue;
            }

            $faqId = (int) $row->id;
            $rowsByFaq[$faqId] ??= $row;
            $categoryId = (int) $row->category_id;
            if (!in_array($categoryId, $categoriesByFaq[$faqId] ?? [], strict: true)) {
                $categoriesByFaq[$faqId][] = $categoryId;
            }
        }

        $answerHtml = new WidgetAnswerHtml($this->configuration->getDefaultUrl());
        $faqHelper = new FaqHelper($this->configuration);

        $faqs = [];
        foreach ($candidateIds as $faqId) {
            if (count($faqs) >= $limit) {
                break;
            }

            if (!array_key_exists($faqId, $rowsByFaq)) {
                continue;
            }

            if ($categoryIds !== [] && array_intersect($categoriesByFaq[$faqId], $categoryIds) === []) {
                continue;
            }

            $faqs[] = $this->toWidgetFaq($rowsByFaq[$faqId], $categoriesByFaq[$faqId], $answerHtml, $faqHelper);
        }

        return $faqs;
    }

    /** @param list<int> $categoryIds */
    private function toWidgetFaq(
        stdClass $row,
        array $categoryIds,
        WidgetAnswerHtml $answerHtml,
        FaqHelper $faqHelper,
    ): WidgetFaq {
        $question = trim(html_entity_decode(
            strip_tags((string) $row->question),
            ENT_QUOTES | ENT_HTML5,
            encoding: 'UTF-8',
        ));
        // The FAQ route needs a non-empty slug; a question of punctuation only would yield none.
        $slug = TitleSlugifier::slug($question);
        $url = new Link(
            sprintf(
                '%scontent/%d/%d/%s/%s.html',
                $this->configuration->getDefaultUrl(),
                $categoryIds[0],
                (int) $row->id,
                (string) $row->lang,
                $slug !== '' ? $slug : 'faq',
            ),
            $this->configuration,
        )->toString();

        $answer = $answerHtml->prepare($faqHelper->renderAnswer((string) $row->answer), $url);
        $plain = html_entity_decode(strip_tags($answer), ENT_QUOTES | ENT_HTML5, encoding: 'UTF-8');
        $text = trim((string) preg_replace(pattern: '/\s+/u', replacement: ' ', subject: $plain));

        return new WidgetFaq(
            id: (int) $row->id,
            language: (string) $row->lang,
            question: $question,
            answer: $answer,
            excerpt: Strings::strlen($text) > self::EXCERPT_LENGTH
                ? Strings::substr($text, 0, self::EXCERPT_LENGTH) . '…'
                : $text,
            url: $url,
            categoryIds: $categoryIds,
        );
    }

    /** @return list<int> */
    private function searchHitIds(string $term): array
    {
        $term = trim($term);
        if (Strings::strlen($term) < self::MIN_TERM_LENGTH) {
            return [];
        }

        $this->search->setCategory(new Category($this->configuration, self::GUEST_GROUPS));

        $ids = [];
        foreach ($this->search->search($term, allLanguages: false) as $hit) {
            if (($hit->content_type ?? null) === 'page') {
                continue;
            }

            $ids[] = (int) ($hit->id ?? 0);
        }

        return $ids;
    }

    /**
     * @param list<stdClass> $rows
     * @return list<int>
     */
    private function rowIds(array $rows): array
    {
        return array_map(static fn(stdClass $row): int => (int) $row->id, $rows);
    }

    private function guestRepository(): FaqRepository
    {
        $faqRepository = new FaqRepository($this->configuration);
        $faqRepository->setReadScope(ReadScope::forUserId($this->configuration, self::GUEST_USER));

        return $faqRepository;
    }

    private function groupSupport(): bool
    {
        return $this->configuration->get(item: 'security.permLevel') !== 'basic';
    }
}
