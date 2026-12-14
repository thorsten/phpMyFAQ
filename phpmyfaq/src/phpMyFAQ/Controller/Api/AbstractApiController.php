<?php

/**
 * Abstract API Controller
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
 * @since     2026-01-11
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Api;

use Exception;
use Override;
use phpMyFAQ\Api\Filtering\FilterRequest;
use phpMyFAQ\Api\Pagination\PaginationMetadata;
use phpMyFAQ\Api\Pagination\PaginationRequest;
use phpMyFAQ\Api\Response\ApiResponse;
use phpMyFAQ\Api\Sorting\SortRequest;
use phpMyFAQ\Auth\ApiKeyAuthenticator;
use phpMyFAQ\Auth\OAuth2\ResourceServer;
use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Enums\ApiKeyScope;
use phpMyFAQ\Security\ActsForApiCredentialOwner;
use phpMyFAQ\User\CurrentUser;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

/**
 * Class AbstractApiController
 *
 * Base controller for all API endpoints providing standardized pagination,
 * sorting, filtering, and response formatting.
 */
abstract class AbstractApiController extends AbstractController implements ActsForApiCredentialOwner
{
    protected const int DEFAULT_PER_PAGE = 25;
    protected const int MAX_PER_PAGE = 100;

    /**
     * Initializes API controller and verifies API access is enabled.
     *
     * @throws Exception
     */
    #[Override]
    protected function initializeFromContainer(): void
    {
        parent::initializeFromContainer();

        if (!$this->isApiEnabled()) {
            throw new UnauthorizedHttpException(challenge: 'API is not enabled');
        }
    }

    /**
     * Authorises a request to a write endpoint. Either the client proves it is a trusted
     * integration with the installation-wide "x-pmf-token" (and acts as the user of its session),
     * or it sends a personal credential as "Authorization: Bearer ...": an API key or an OAuth2
     * access token that carries the scope of the endpoint. The request then runs as the owner of
     * that credential, so the permission checks that follow apply to the owner as they would in
     * a session. Nothing is written to the session.
     *
     * @return CurrentUser the acting user
     * @throws UnauthorizedHttpException|Exception
     */
    #[Override]
    public function actAsApiCredentialOwner(Request $request, ApiKeyScope $scope): CurrentUser
    {
        $owner = $this->bearerCredentialOwner($request, $scope);
        if ($owner instanceof CurrentUser) {
            $this->currentUser = $owner;

            return $owner;
        }

        if ($this->sendsBearerCredential($request) && !$request->headers->has('x-pmf-token')) {
            throw new UnauthorizedHttpException(challenge: 'Bearer', message: sprintf(
                'The bearer credential is invalid, expired, revoked or lacks the "%s" scope.',
                $scope->value,
            ));
        }

        $this->hasValidToken();

        return $this->currentUser;
    }

    /**
     * Whether the request carries a credential the write endpoints accept: the installation-wide
     * "x-pmf-token" or a bearer credential with the scope. Read endpoints use it to decide how
     * much a caller may see; unlike actAsApiCredentialOwner() it rejects nobody and
     * leaves the acting user untouched.
     *
     * @throws Exception
     */
    protected function sendsValidApiCredential(Request $request, ApiKeyScope $scope): bool
    {
        if ($this->bearerCredentialOwner($request, $scope) instanceof CurrentUser) {
            return true;
        }

        try {
            $this->hasValidToken();
        } catch (UnauthorizedHttpException) {
            return false;
        }

        return true;
    }

    /**
     * The active account a valid API key or OAuth2 access token with the scope belongs to.
     * A credential outlives neither its owner nor the owner's activation: blocked and deleted
     * accounts are not loaded, and User removes the credentials with the account, so a reused
     * user id does not inherit them.
     */
    private function bearerCredentialOwner(Request $request, ApiKeyScope $scope): ?CurrentUser
    {
        if (!$this->sendsBearerCredential($request)) {
            return null;
        }

        $apiKeyAuthenticator = new ApiKeyAuthenticator($this->configuration);
        $ownerId = $apiKeyAuthenticator->authenticate($request, [$scope->value])
            ? $apiKeyAuthenticator->getAuthenticatedUserId()
            : new ResourceServer($this->configuration)->authenticateForScope($request, $scope->value);

        if ($ownerId === null || $ownerId <= 0) {
            return null;
        }

        $owner = new CurrentUser($this->configuration);
        if (!$owner->getUserById($ownerId)) {
            return null;
        }

        $owner->setLoggedIn(loggedIn: true);

        return $owner;
    }

    private function sendsBearerCredential(Request $request): bool
    {
        return str_starts_with(trim((string) $request->headers->get('Authorization', default: '')), 'Bearer ');
    }

    /**
     * Parses pagination parameters from the request
     * Supports both page-based (page + per_page) and offset-based (limit + offset) pagination.
     *
     * @param Request  $request
     * @param int      $defaultPerPage Default items per page
     * @param int|null $maxPerPage Maximum items per page (uses class constant if null)
     * @return PaginationRequest
     */
    protected function getPaginationRequest(
        Request $request,
        int $defaultPerPage = self::DEFAULT_PER_PAGE,
        ?int $maxPerPage = null,
    ): PaginationRequest {
        $maxPerPage ??= self::MAX_PER_PAGE;

        return PaginationRequest::fromRequest($request, $defaultPerPage, $maxPerPage);
    }

    /**
     * Parses sorting parameters from the request
     * Validates sort field against whitelist to prevent SQL injection.
     *
     * @param Request     $request
     * @param array       $allowedFields Whitelist of allowed sort fields
     * @param string|null $defaultField Default sort field if none specified
     * @param string      $defaultOrder Default sort order (asc or desc)
     * @return SortRequest
     */
    protected function getSortRequest(
        Request $request,
        array $allowedFields,
        ?string $defaultField = null,
        string $defaultOrder = 'asc',
    ): SortRequest {
        return SortRequest::fromRequest($request, $allowedFields, $defaultField, $defaultOrder);
    }

    /**
     * Parses filter parameters from the request
     *
     * Validates filters against allowed filters configuration.
     *
     * @param array $allowedFilters Configuration of allowed filters with their types
     * @return FilterRequest
     *
     * Example $allowedFilters:
     * [
     *     'active' => 'bool',
     *     'language' => 'string',
     *     'category_id' => 'int',
     *     'created_from' => 'date',
     * ]
     */
    protected function getFilterRequest(Request $request, array $allowedFilters): FilterRequest
    {
        return FilterRequest::fromRequest($request, $allowedFilters);
    }

    /**
     * Creates a paginated API response with standardized envelope format
     *
     * @param Request                       $request
     * @param array                         $data The response data
     * @param int                           $total Total number of items across all pages
     * @param PaginationRequest             $pagination Pagination parameters
     * @param PaginatedResponseOptions|null $options
     * @return JsonResponse
     */
    protected function paginatedResponse(
        Request $request,
        array $data,
        int $total,
        PaginationRequest $pagination,
        ?PaginatedResponseOptions $options = null,
    ): JsonResponse {
        $options ??= new PaginatedResponseOptions();

        // Build base URL for pagination links
        $baseUrl = $request->getPathInfo();
        $queryString = $request->getQueryString();
        if ($queryString !== null && $queryString !== '') {
            $baseUrl .= '?' . $queryString;
        }

        // Generate pagination metadata
        $paginationMetadata = new PaginationMetadata(
            total: $total,
            request: $pagination,
            baseUrl: $baseUrl,
            actualCount: count($data),
        );

        // Build response with envelope
        $responseData = ApiResponse::success(
            data: $data,
            pagination: $paginationMetadata,
            sort: $options->sort,
            filters: $options->filters,
        );

        $response = new JsonResponse($responseData, $options->status);
        $response->setPublic();
        $response->setMaxAge(0);
        $response->headers->addCacheControlDirective('must-revalidate');
        $response->setVary(['Accept-Language'], false);
        $response->setEtag($this->createResponseEtag($responseData));
        $response->isNotModified($request);

        return $response;
    }

    /**
     * Creates a simple API response with standardized envelope format (no pagination)
     *
     * Use this for non-paginated endpoints or single-item responses.
     *
     * @param array|object $data The response data
     * @param int $status HTTP status code
     * @return JsonResponse
     */
    protected function apiResponse(array|object $data, int $status = Response::HTTP_OK): JsonResponse
    {
        $responseData = ApiResponse::success(data: $data);

        return new JsonResponse($responseData, $status);
    }

    /**
     * Creates an error response with standardized format
     *
     * @param string $message Error message
     * @param string $code Error code (e.g., 'INVALID_PARAMETER', 'NOT_FOUND')
     * @param int $status HTTP status code
     * @param array|null $details Optional error details
     * @return JsonResponse
     */
    protected function errorResponse(
        string $message,
        string $code = 'ERROR',
        int $status = Response::HTTP_BAD_REQUEST,
        ?array $details = null,
    ): JsonResponse {
        $responseData = ApiResponse::error(message: $message, code: $code, details: $details);

        return new JsonResponse($responseData, $status);
    }

    /**
     * Creates a stable ETag for a JSON API response payload.
     *
     * @param array $responseData
     * @return string
     */
    private function createResponseEtag(array $responseData): string
    {
        return hash('sha256', json_encode($responseData, JSON_THROW_ON_ERROR));
    }
}
