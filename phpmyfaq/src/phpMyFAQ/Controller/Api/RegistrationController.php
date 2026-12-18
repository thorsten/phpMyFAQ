<?php

/**
 * The Registration Controller for the REST API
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
 * @since     2024-02-27
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Api;

use OpenApi\Spec as OA;
use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Filter;
use phpMyFAQ\Helper\RegistrationHelper;
use phpMyFAQ\Security\Attribute\ApiToken;
use phpMyFAQ\Security\Attribute\PublicAccess;
use phpMyFAQ\Translation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;

final class RegistrationController extends AbstractController
{
    /** @var null|callable(\phpMyFAQ\Configuration): RegistrationHelper */
    private $registrationHelperFactory = null;

    public function __construct()
    {
        parent::__construct();

        if (!$this->isApiEnabled()) {
            throw new UnauthorizedHttpException(challenge: 'API is not enabled');
        }
    }

    /**
     * @param callable(\phpMyFAQ\Configuration): RegistrationHelper $registrationHelperFactory
     */
    public function setRegistrationHelperFactory(callable $registrationHelperFactory): void
    {
        $this->registrationHelperFactory = $registrationHelperFactory;
    }

    /**
     * @throws TransportExceptionInterface
     * @throws Exception
     * @throws \JsonException
     */
    #[OA\Operation\Post(path: '/api/v4.0/register', operationId: 'createUser', tags: ['Endpoints with Authentication'])]
    #[OA\Parameter\Header(
        name: 'Accept-Language',
        description: 'The language code for the question.',
        schema: new OA\Schema(type: 'string'),
    )]
    #[OA\Parameter\Header(
        name: 'x-pmf-token',
        description: 'phpMyFAQ client API Token, generated in admin backend',
        required: true,
        schema: new OA\Schema(type: 'string'),
    )]
    #[OA\RequestBody(required: true, content: new OA\MediaType(
        mediaType: 'application/json',
        schema: new OA\Schema(
            required: [
                'username',
                'fullname',
                'email',
                'is-visible',
            ],
            properties: [
                new OA\Property(property: 'username', schema: new OA\Schema(type: 'string')),
                new OA\Property(property: 'fullname', schema: new OA\Schema(type: 'string')),
                new OA\Property(property: 'email', schema: new OA\Schema(type: 'string')),
                new OA\Property(property: 'is-visible', schema: new OA\Schema(type: 'boolean')),
            ],
            type: 'object',
        ),
        example: '{
                "username": "ada",
                "fullname": "Ada Lovelace",
                "email": "ada.lovelace@example.org",
                "is-visible": false
            }',
    ))]
    #[OA\Response(
        response: 201,
        description: 'If "username", "fullname", "email", and "is-visible" combination is correct.',
        content: new OA\MediaType\Json(example: ['registered' => true, 'success' => 'User created.']),
    )]
    #[OA\Response(
        response: 400,
        description: 'If "username", "fullname", "email", and "is-visible" combination is not correct.',
        content: new OA\MediaType\Json(example: ['registered' => false, 'error' => 'Error message']),
    )]
    #[OA\Response(
        response: 409,
        description: 'If the domain of the email address is not allowed.',
        content: new OA\MediaType\Json(example: ['registered' => false, 'error' => 'The domain is not allowed.']),
    )]
    #[OA\Response(
        response: 401,
        description: 'If the user is not authenticated.',
        content: new OA\MediaType\Json(example: ['registered' => false]),
    )]
    #[Route(path: 'v4.0/register', name: 'api.registration.create', methods: ['POST'])]
    #[ApiToken]
    #[PublicAccess]
    public function create(Request $request): JsonResponse
    {
        if (!$this->configuration->get(item: 'security.enableRegistration')) {
            return $this->json([
                'registered' => false,
                'error' => 'User registration is disabled.',
            ], Response::HTTP_FORBIDDEN);
        }

        $registrationHelper = is_callable($this->registrationHelperFactory)
            ? ($this->registrationHelperFactory)($this->configuration)
            : new RegistrationHelper($this->configuration);

        $data = $this->decodeJsonObject($request, JSON_THROW_ON_ERROR);
        if ($data === null) {
            return $this->json([
                'registered' => false,
                'error' => 'The request body must be a JSON object.',
            ], Response::HTTP_BAD_REQUEST);
        }

        $userName = trim((string) Filter::filterVar($data->username ?? '', FILTER_SANITIZE_SPECIAL_CHARS));
        $fullName = trim((string) Filter::filterVar($data->fullname ?? '', FILTER_SANITIZE_SPECIAL_CHARS));
        $email = trim((string) Filter::filterVar($data->email ?? '', FILTER_SANITIZE_EMAIL));
        $isVisible = Filter::filterVar($data->{'is-visible'} ?? '', FILTER_SANITIZE_SPECIAL_CHARS);
        $isVisible = $isVisible === 'true';

        if (!$registrationHelper->isDomainAllowed($email)) {
            $result = [
                'registered' => false,
                'error' => 'The domain is not allowed.',
            ];
            return $this->json($result, Response::HTTP_CONFLICT);
        }

        if (
            $userName !== ''
            && $userName !== '0'
            && $fullName !== ''
            && $fullName !== '0'
            && ($email !== '' && $email !== '0')
        ) {
            $result = $registrationHelper->createUser($userName, $fullName, $email, $isVisible);

            return $this->json($result, Response::HTTP_CREATED);
        }

        return $this->json([
            'registered' => false,
            'error' => Translation::get(key: 'err_sendMail'),
        ], Response::HTTP_BAD_REQUEST);
    }
}
