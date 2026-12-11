<?php

/**
 * The Admin Search Controller
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2023-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2023-10-26
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Filter;
use phpMyFAQ\Search;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Translation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class SearchController extends AbstractController
{
    /**
     * @throws \Exception
     */
    #[Route(path: 'search/term', name: 'admin.api.search.term', methods: ['DELETE'])]
    #[IsGranted(PermissionType::STATISTICS_VIEWLOGS)]
    public function deleteTerm(Request $request): JsonResponse
    {
        $deleteData = $this->getJsonObject($request);

        $search = new Search($this->configuration);

        if (!Token::getInstance($this->session)->verifyToken('delete-searchterm', (string) ($deleteData->csrf ?? ''))) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $searchId = Filter::filterVar($deleteData->searchTermId ?? null, FILTER_VALIDATE_INT);

        if (!is_int($searchId)) {
            return $this->json(['error' => false], Response::HTTP_BAD_REQUEST);
        }

        if ($search->deleteSearchTermById($searchId)) {
            return $this->json(['deleted' => $searchId], Response::HTTP_OK);
        }

        return $this->json(['error' => $searchId], Response::HTTP_BAD_REQUEST);
    }
}
