<?php

/**
 * Start page Controller
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2002-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2002-08-23
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend;

use phpMyFAQ\Category;
use phpMyFAQ\Category\Startpage;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\CustomPage\NewsList;
use phpMyFAQ\Faq;
use phpMyFAQ\Faq\Statistics;
use phpMyFAQ\Filter;
use phpMyFAQ\Helper\CategoryHelper;
use phpMyFAQ\Language\Plurals;
use phpMyFAQ\Security\Attribute\PublicAccess;
use phpMyFAQ\Tags;
use phpMyFAQ\Translation;
use phpMyFAQ\Twig\Extensions\TagNameTwigExtension;
use phpMyFAQ\User\CurrentUser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Extension\AttributeExtension;

final class StartpageController extends AbstractFrontController
{
    public function __construct(
        private readonly Plurals $plurals,
        private readonly Faq $faq,
        private readonly Tags $tags,
        private readonly NewsList $newsList,
    ) {
        parent::__construct();
    }

    /**
     * Displays the start page with categories, Top 10, and latest messages.
     *
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: '/', name: 'public.index', methods: ['GET', 'POST'])]
    #[PublicAccess]
    public function index(Request $request): Response
    {
        [$currentUser, $currentGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

        $faqStatistics = new Statistics($this->configuration);
        $faqStatistics->setUser($currentUser)->setGroups($currentGroups);

        $startpage = new Startpage($this->configuration);
        $startpage
            ->setLanguage($this->configuration->getLanguage()->getLanguage())
            ->setUser($currentUser)
            ->setGroups($currentGroups);

        $startPageCategories = $this->withFaqCounts($startpage->getCategories(), $currentUser, $currentGroups);

        // Get top ten parameter
        $param = $this->configuration->get('records.orderingPopularFaqs') === 'visits' ? 'visits' : 'voted';

        $this->faq->setUser($currentUser);
        $this->faq->setGroups($currentGroups);

        $this->tags->setUser($currentUser)->setGroups($currentGroups);

        Filter::filterVar($request->query->get('cat'), FILTER_VALIDATE_INT, 0);

        $this->addExtension(new AttributeExtension(TagNameTwigExtension::class));
        return $this->render('startpage.twig', [
            ...$this->getHeader($request),
            'baseHref' => $this->faqSystem->getSystemUri($this->configuration),
            'title' => $this->configuration->getTitle(),
            'pageHeader' => $this->configuration->getTitle(),
            'msgHeroHeadline' => Translation::get(key: 'msgHeroHeadline'),
            'msgHeroSubline' => Translation::get(key: 'msgHeroSubline'),
            'heroImage' => (string) $this->configuration->get('layout.heroImage'),
            'startPageCategories' => (is_countable($startPageCategories) ? count($startPageCategories) : 0) > 0,
            'startPageCategoryDecks' => $startPageCategories,
            'stickyRecordsHeader' => Translation::get(key: 'stickyRecordsHeader'),
            'stickyRecordsList' => $this->faq->getStickyFaqsData(),
            'writeTopTenHeader' => Translation::get(key: 'msgTopTen'),
            'topRecordsList' => $faqStatistics->getTopTen($param),
            'errorMsgTopTen' => Translation::get(key: 'err_noTopTen'),
            'writeNewestHeader' => Translation::get(key: 'msgLatestArticles'),
            'latestRecordsList' => $faqStatistics->getLatest(),
            'errorMsgLatest' => Translation::get(key: 'msgErrorNoRecords'),
            'msgTrendingFAQs' => Translation::get(key: 'msgTrendingFAQs'),
            'trendingRecordsList' => $faqStatistics->getTrending(),
            'errorMsgTrendingFaqs' => Translation::get(key: 'msgErrorNoRecords'),
            'msgNewsHeader' => Translation::get(key: 'newsArchive'),
            'newsList' => $this->newsList->latest(),
            'msgNewsArchiveLink' => Translation::get(key: 'msgNewsArchiveLink'),
            'writeNumberOfArticles' => $this->plurals->get(
                'plmsgHomeArticlesOnline',
                $faqStatistics->totalFaqs($this->configuration->getLanguage()->getLanguage()),
            ),
            'msgTags' => Translation::get(key: 'msgPopularTags'),
            'tagsList' => $this->tags->getPopularTags(12),
        ]);
    }

    /**
     * Adds the number of FAQs the current user can see in each start page category,
     * the FAQs of its subcategories included.
     *
     * @param array<int, array<string, mixed>> $startPageCategories
     * @param int[] $groups
     * @return array<int, array<string, mixed>>
     */
    private function withFaqCounts(array $startPageCategories, int $user, array $groups): array
    {
        if ($startPageCategories === []) {
            return [];
        }

        $categoryHelper = new CategoryHelper();
        $categoryHelper
            ->setConfiguration($this->configuration)
            ->setCategory(new Category($this->configuration, $groups, true, null, $user));
        $faqNumbers = $categoryHelper->getAggregatedFaqNumbers();

        return array_map(fn(array $startPageCategory): array => [
            ...$startPageCategory,
            'faqCountLabel' => $this->plurals->get('plmsgEntries', $faqNumbers[(int) $startPageCategory['id']] ?? 0),
        ], $startPageCategories);
    }
}
