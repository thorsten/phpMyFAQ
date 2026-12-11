<?php

/**
 * The Ratings Controller
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2024-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2024-11-24
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Administration\RatingStatistics;
use phpMyFAQ\Category;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Error\LoaderError;

final class RatingController extends AbstractAdministrationController
{
    public function __construct(
        private readonly RatingStatistics $ratingStatistics,
    ) {
        parent::__construct();
    }

    /**
     * @throws Exception
     * @throws LoaderError
     * @throws \Exception
     */
    #[Route(path: '/statistics/ratings', name: 'admin.statistics.ratings', methods: ['GET'])]
    #[IsGranted(PermissionType::STATISTICS_VIEWLOGS)]
    public function index(Request $request): Response
    {
        [$currentUser, $currentGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

        $category = new Category($this->configuration, [], false);
        $category->setUser($currentUser);
        $category->setGroups($currentGroups);

        $data = $this->ratingStatistics->getAll();
        $numberOfRatings = is_countable($data) ? count($data) : 0;
        $currentCategory = 0;

        return $this->render('@admin/statistics/ratings.twig', [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            'csrfToken' => Token::getInstance($this->session)->getTokenString('clear-statistics'),
            'currentCategory' => $currentCategory,
            'ratingData' => $data,
            'numberOfRatings' => $numberOfRatings,
            'categoryNames' => $category->getCategoryNames(),
            'adminHeaderRatings' => Translation::get(key: 'ad_rs'),
            'buttonDeleteAllVotings' => Translation::get(key: 'ad_delete_all_votings'),
            'green' => Translation::get(key: 'ad_rs_green'),
            'greenNote' => Translation::get(key: 'ad_rs_ahtf'),
            'red' => Translation::get(key: 'ad_rs_red'),
            'redNote' => Translation::get(key: 'ad_rs_altt'),
            'msgNoRatings' => Translation::get(key: 'ad_rs_no'),
        ]);
    }
}
