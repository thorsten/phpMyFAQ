<?php

/**
 * The Administration comments Controller
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2024-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2024-12-01
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Comment\ModerationScope;
use phpMyFAQ\Comments;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\CustomPage;
use phpMyFAQ\Entity\CommentType;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Filter;
use phpMyFAQ\Pagination;
use phpMyFAQ\Pagination\UrlConfig;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Twig\Extensions\FaqTwigExtension;
use phpMyFAQ\Twig\Extensions\TitleSlugifierTwigExtension;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Error\LoaderError;
use Twig\Extension\AttributeExtension;
use Twig\Extra\Intl\IntlExtension;

final class CommentsController extends AbstractAdministrationController
{
    public function __construct(
        private readonly Comments $comments,
        private readonly CustomPage $customPage,
    ) {
        parent::__construct();
    }

    /**
     * @throws LoaderError
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: '/comments', name: 'admin.comments', methods: ['GET'])]
    #[IsGranted(PermissionType::COMMENT_DELETE)]
    public function index(Request $request): Response
    {
        $page = Filter::filterVar($request->query->get(key: 'page'), FILTER_VALIDATE_INT, 1);
        $page = max(1, $page);

        $itemsPerPage = 10;
        // The right can be limited to categories and languages: list only what the user may delete.
        $scope = ModerationScope::forUser($this->currentUser->perm, $this->currentUser->getUserId());
        $allFaqComments = $this->comments->getCommentsWithin($scope);
        $allPageComments = $this->comments->getCommentsWithin($scope, CommentType::PAGE);

        $faqComments = array_slice($allFaqComments, ($page - 1) * $itemsPerPage, $itemsPerPage);
        $pageComments = array_slice($allPageComments, ($page - 1) * $itemsPerPage, $itemsPerPage);

        $pageTitles = $this->customPage->getTitlesOfNews();

        $faqCommentsPagination = new Pagination(
            baseUrl: $request->getUri(),
            total: is_countable($allFaqComments) ? count($allFaqComments) : 0,
            perPage: $itemsPerPage,
            urlConfig: new UrlConfig(pageParamName: 'page'),
        );

        $pageCommentsPagination = new Pagination(
            baseUrl: $request->getUri(),
            total: is_countable($allPageComments) ? count($allPageComments) : 0,
            perPage: $itemsPerPage,
            urlConfig: new UrlConfig(pageParamName: 'page'),
        );

        $this->addExtension(new IntlExtension());
        $this->addExtension(new AttributeExtension(FaqTwigExtension::class));
        $this->addExtension(new AttributeExtension(TitleSlugifierTwigExtension::class));
        return $this->render(file: '@admin/content/comments.twig', context: [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            'currentLocale' => $this->configuration->getLanguage()->getLanguage(),
            'faqComments' => $faqComments,
            'pageComments' => $pageComments,
            'faqCommentsPagination' => $faqCommentsPagination->render(),
            'pageCommentsPagination' => $pageCommentsPagination->render(),
            'pageTitles' => $pageTitles,
            'csrfToken' => Token::getInstance($this->session)->getTokenString(page: 'delete-comment'),
        ]);
    }
}
