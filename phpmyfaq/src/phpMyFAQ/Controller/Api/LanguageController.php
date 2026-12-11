<?php

/**
 * The Language Controller for the REST API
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
 * @since     2023-07-29
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Api;

use OpenApi\Spec as OA;
use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Security\Attribute\PublicAccess;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class LanguageController extends AbstractController
{
    public function __construct()
    {
        parent::__construct();

        if (!$this->isApiEnabled()) {
            throw new UnauthorizedHttpException(challenge: 'API is not enabled');
        }
    }

    #[OA\Operation\Get(path: '/api/v4.0/language', operationId: 'getLanguage', tags: ['Public Endpoints'])]
    #[OA\Response(
        response: 200,
        description: 'Returns the default language as language code.',
        content: new OA\MediaType\Json(example: 'en'),
    )]
    #[Route(path: 'v4.0/language', name: 'api.language', methods: ['GET'])]
    #[PublicAccess]
    public function index(): JsonResponse
    {
        return new JsonResponse($this->configuration->getLanguage()->getLanguage());
    }
}
