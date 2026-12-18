<?php

/**
 * The Metadata Controller for the REST API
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
 * @since     2026-04-11
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Api;

use OpenApi\Spec as OA;
use phpMyFAQ\Api\MetaService;
use phpMyFAQ\Api\OAuthDiscoveryService;
use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Security\Attribute\PublicAccess;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class MetaController extends AbstractController
{
    private MetaService $metaService;

    public function __construct(?MetaService $metaService = null)
    {
        parent::__construct();
        $this->metaService = $metaService ?? new MetaService(
            $this->configuration,
            new OAuthDiscoveryService($this->configuration),
        );

        if (!$this->isApiEnabled()) {
            throw new UnauthorizedHttpException(challenge: 'API is not enabled');
        }
    }

    #[OA\Operation\Get(path: '/api/v4.0/meta', operationId: 'getMeta', tags: ['Public Endpoints'])]
    #[OA\Response(
        response: 200,
        description: 'Returns bootstrap metadata for the phpMyFAQ instance.',
        content: new OA\MediaType\Json(properties: [
            new OA\Property(property: 'version', schema: new OA\Schema(type: 'string', example: '4.0.0')),
            new OA\Property(
                property: 'title',
                schema: new OA\Schema(type: 'string', example: 'phpMyFAQ Codename Porus'),
            ),
            new OA\Property(property: 'language', schema: new OA\Schema(type: 'string', example: 'en')),
            new OA\Property(property: 'availableLanguages', schema: new OA\Schema(type: 'object', example: [
                'de' => 'German',
                'en' => 'English',
            ])),
            new OA\Property(property: 'enabledFeatures', schema: new OA\Schema(type: 'object')),
            new OA\Property(
                property: 'publicLogoUrl',
                schema: new OA\Schema(type: 'string', example: 'https://localhost/assets/images/logo-transparent.svg'),
            ),
            new OA\Property(property: 'themeColors', schema: new OA\Schema(type: 'object', example: [
                'light' => [
                    '--bs-primary' => '#083c83',
                    '--bs-body-bg' => '#ffffff',
                ],
                'dark' => [
                    '--bs-primary' => '#083c83',
                    '--bs-body-bg' => 'var(--bs-dark)',
                ],
                'highContrast' => [
                    '--bs-primary' => '#ffff00',
                    '--bs-body-bg' => '#000000',
                ],
            ])),
            new OA\Property(property: 'oauthDiscovery', schema: new OA\Schema(type: 'object')),
        ]),
    )]
    #[Route(path: 'v4.0/meta', name: 'api.meta', methods: ['GET'])]
    #[PublicAccess]
    public function index(): JsonResponse
    {
        return $this->json($this->metaService->getPublicMetadata());
    }
}
