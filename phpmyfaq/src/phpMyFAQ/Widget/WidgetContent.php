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
 * @copyright 2026 phpMyFAQ Team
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

    /** More candidates than shown, because unreadable ones drop out. */
    private const int MAX_CANDIDATES = 60;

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

        array_push($candidates, ...$this->widgetFaqRepository->fetchMostVisitedFaqIds(
            $this->configuration->getLanguage()->getLanguage(),
            self::MAX_FAQS * 2,
        ));

        return array_slice($this->readable($candidates), offset: 0, length: self::MAX_FAQS);
    }

    /**
     * @param list<int> $categoryIds Empty for all categories
     * @return list<WidgetFaq>
     */
    #[Override]
    public function search(string $term, array $categoryIds): array
    {
        $faqs = $this->readable($this->searchHitIds($term));

        if ($categoryIds !== []) {
            $faqs = array_values(array_filter(
                $faqs,
                static fn(WidgetFaq $faq): bool => array_intersect($faq->categoryIds, $categoryIds) !== [],
            ));
        }

        return array_slice($faqs, offset: 0, length: self::MAX_FAQS);
    }

    #[Override]
    public function faq(int $faqId): ?WidgetFaq
    {
        return $this->readable([$faqId])[0] ?? null;
    }

    /**
     * The one gate of the widget: whatever proposed the ids, only FAQs that are published,
     * inside their publication window and readable by a guest through a category a guest may
     * enter come back, in the order of the candidates.
     *
     * @param list<int> $candidateIds
     * @return list<WidgetFaq>
     */
    private function readable(array $candidateIds): array
    {
        $candidateIds = array_slice(
            array_values(array_unique(array_filter($candidateIds, static fn(int $id): bool => $id > 0))),
            offset: 0,
            length: self::MAX_CANDIDATES,
        );
        if ($candidateIds === []) {
            return [];
        }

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
            if (!array_key_exists($faqId, $rowsByFaq)) {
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
        $answer = $answerHtml->prepare($faqHelper->renderAnswer((string) $row->answer));
        $plain = html_entity_decode(strip_tags($answer), ENT_QUOTES | ENT_HTML5, encoding: 'UTF-8');
        $text = trim((string) preg_replace(pattern: '/\s+/u', replacement: ' ', subject: $plain));

        $url = sprintf(
            '%scontent/%d/%d/%s/%s.html',
            $this->configuration->getDefaultUrl(),
            $categoryIds[0],
            (int) $row->id,
            (string) $row->lang,
            TitleSlugifier::slug($question),
        );

        return new WidgetFaq(
            id: (int) $row->id,
            language: (string) $row->lang,
            question: $question,
            answer: $answer,
            excerpt: Strings::strlen($text) > self::EXCERPT_LENGTH
                ? Strings::substr($text, 0, self::EXCERPT_LENGTH) . '…'
                : $text,
            url: new Link($url, $this->configuration)->toString(),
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
