<?php

/**
 * The Title Controller for the REST API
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

final class TitleController extends AbstractController
{
    public function __construct()
    {
        parent::__construct();

        if (!$this->isApiEnabled()) {
            throw new UnauthorizedHttpException(challenge: 'API is not enabled');
        }
    }

    #[OA\Operation\Get(path: '/api/v4.0/title', operationId: 'getTitle', tags: ['Public Endpoints'])]
    #[OA\Response(
        response: 200,
        description: 'Returns the title of the phpMyFAQ instance as a string.',
        content: new OA\MediaType\Json(example: 'phpMyFAQ Codename Porus'),
    )]
    #[Route(path: 'v4.0/title', name: 'api.title', methods: ['GET'])]
    #[PublicAccess]
    public function index(): JsonResponse
    {
        return $this->json($this->configuration->getTitle());
    }
}
