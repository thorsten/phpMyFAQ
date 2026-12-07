<?php

/**
 * The content gaps page of the administration.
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
 * @since     2026-12-07
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use InvalidArgumentException;
use phpMyFAQ\Category;
use phpMyFAQ\ContentGap\ContentGapFilter;
use phpMyFAQ\ContentGap\ContentGapRepository;
use phpMyFAQ\ContentGap\ContentGapService;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Enums\RatingFeedbackReason;
use phpMyFAQ\Helper\LanguageHelper;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Twig\Extensions\FormatDateTwigExtension;
use phpMyFAQ\Twig\Extensions\LanguageCodeTwigExtension;
use phpMyFAQ\User\CurrentUser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Error\LoaderError;
use Twig\Extension\AttributeExtension;

final class ContentGapsController extends AbstractAdministrationController
{
    private const int COMMENTS_PER_FAQ = 5;

    public function __construct(
        private readonly ContentGapService $contentGapService,
    ) {
        parent::__construct();
    }

    /**
     * @throws LoaderError
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: '/statistics/content-gaps', name: 'admin.statistics.content-gaps', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->userHasPermission(PermissionType::STATISTICS_VIEWLOGS);
        $this->addExtension(new AttributeExtension(FormatDateTwigExtension::class));
        $this->addExtension(new AttributeExtension(LanguageCodeTwigExtension::class));

        $query = $request->query->all();
        $filterError = null;
        try {
            $filter = ContentGapFilter::fromQuery($query);
        } catch (InvalidArgumentException $exception) {
            $filterError = $exception->getMessage();
            $filter = new ContentGapFilter();
            $query = [];
        }

        [$currentAdminUser, $currentAdminGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);
        $category = new Category($this->configuration, $currentAdminGroups, true);
        $category->setUser($currentAdminUser);
        $category->setGroups($currentAdminGroups);

        $lowRatedFaqs = $this->contentGapService->getLowestRatedFaqs($filter);
        $feedbackComments = [];
        foreach ($lowRatedFaqs as $faq) {
            $feedbackComments[ContentGapRepository::feedbackKey(
                $faq->faqId,
                $faq->language,
            )] = $this->contentGapService->getFeedbackComments($faq->faqId, $faq->language, self::COMMENTS_PER_FAQ);
        }

        $filterQuery = array_filter(
            array_intersect_key($query, array_flip(['language', 'category', 'from', 'to'])),
            static fn(mixed $value): bool => is_string($value) && $value !== '',
        );

        return $this->render('@admin/statistics/content-gaps.twig', [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            'filter' => $filter,
            'filterError' => $filterError,
            'exportQuery' => http_build_query($filterQuery),
            'languages' => LanguageHelper::getAvailableLanguages(),
            'categories' => $category->getAllCategories(),
            'reasons' => RatingFeedbackReason::cases(),
            'zeroResultSearches' => $this->contentGapService->getZeroResultSearches($filter),
            'categoryNames' => $category->getCategoryNames(),
            'lowRatedFaqs' => $lowRatedFaqs,
            'feedbackComments' => $feedbackComments,
            'unansweredQuestions' => $this->contentGapService->getUnansweredQuestions($filter),
            'canAddFaq' => $this->userMay(PermissionType::FAQ_ADD),
            'canEditFaq' => $this->userMay(PermissionType::FAQ_EDIT),
            'csrfTokenClear' => Token::getInstance($this->session)->getTokenString('clear-content-gaps'),
        ]);
    }
}
