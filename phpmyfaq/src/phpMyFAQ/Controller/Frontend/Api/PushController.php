<?php

/**
 * The Push Notification Controller for the Frontend API.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-02-02
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend\Api;

use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Entity\PushSubscriptionEntity;
use phpMyFAQ\Filter;
use phpMyFAQ\Push\PushEndpointValidator;
use phpMyFAQ\Push\PushSubscriptionRepository;
use phpMyFAQ\Push\WebPushService;
use phpMyFAQ\Security\Attribute\Authenticated;
use phpMyFAQ\Security\Attribute\PublicAccess;
use phpMyFAQ\Translation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class PushController extends AbstractController
{
    /**
     * CSRF token page shared by subscribe and unsubscribe; issued via the frontend header.
     */
    public const string CSRF_PAGE = 'push-subscription';

    private readonly PushEndpointValidator $pushEndpointValidator;

    public function __construct(
        private readonly WebPushService $webPushService,
        private readonly PushSubscriptionRepository $pushSubscriptionRepository,
        ?PushEndpointValidator $pushEndpointValidator = null,
    ) {
        $this->pushEndpointValidator = $pushEndpointValidator ?? new PushEndpointValidator();
        parent::__construct();
    }

    /**
     * Returns the VAPID public key and whether push is enabled.
     */
    #[Route(path: 'push/vapid-public-key', name: 'api.private.push.vapid-public-key', methods: ['GET'])]
    #[PublicAccess]
    public function getVapidPublicKey(): JsonResponse
    {
        return $this->json([
            'enabled' => $this->webPushService->isEnabled(),
            'vapidPublicKey' => $this->webPushService->getVapidPublicKey(),
        ], Response::HTTP_OK);
    }

    /**
     * Subscribes the current user to push notifications.
     */
    #[Route(path: 'push/subscribe', name: 'api.private.push.subscribe', methods: ['POST'])]
    #[Authenticated]
    public function subscribe(Request $request): JsonResponse
    {
        try {
            $data = $this->decodeJsonObject($request, JSON_THROW_ON_ERROR) ?? new \stdClass();
        } catch (\JsonException) {
            return $this->json(['error' => 'Invalid JSON payload'], Response::HTTP_BAD_REQUEST);
        }

        if (!$this->verifySessionCsrfToken(self::CSRF_PAGE, trim((string) ($data->csrfToken ?? '')))) {
            return $this->json(['error' => Translation::get(key: 'ad_msg_noauth')], Response::HTTP_UNAUTHORIZED);
        }

        $filteredEndpoint = Filter::filterVar($data->endpoint ?? '', FILTER_SANITIZE_URL);
        $endpoint = is_string($filteredEndpoint) ? $filteredEndpoint : '';
        $publicKey = Filter::filterVar($data->publicKey ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $authToken = Filter::filterVar($data->authToken ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $contentEncoding = Filter::filterVar($data->contentEncoding ?? 'aesgcm', FILTER_SANITIZE_SPECIAL_CHARS);

        if ($endpoint === '' || $publicKey === '' || $authToken === '') {
            return $this->json(['error' => 'Missing required subscription data'], Response::HTTP_BAD_REQUEST);
        }

        // The server later POSTs to every stored endpoint, so anything but a public HTTPS
        // host would be a blind SSRF primitive.
        if (!$this->pushEndpointValidator->isValid($endpoint)) {
            return $this->json([
                'error' => Translation::get(key: 'msgPushInvalidEndpoint'),
            ], Response::HTTP_BAD_REQUEST);
        }

        $entity = new PushSubscriptionEntity();
        $entity
            ->setUserId($this->currentUser->getUserId())
            ->setEndpoint($endpoint)
            ->setEndpointHash(hash('sha256', $endpoint))
            ->setPublicKey($publicKey)
            ->setAuthToken($authToken)
            ->setContentEncoding($contentEncoding);

        if ($this->pushSubscriptionRepository->save($entity)) {
            return $this->json(['success' => true], Response::HTTP_CREATED);
        }

        return $this->json(['error' => 'Failed to save subscription'], Response::HTTP_BAD_REQUEST);
    }

    /**
     * Unsubscribes the current user from push notifications.
     */
    #[Route(path: 'push/unsubscribe', name: 'api.private.push.unsubscribe', methods: ['POST'])]
    #[Authenticated]
    public function unsubscribe(Request $request): JsonResponse
    {
        try {
            $data = $this->decodeJsonObject($request, JSON_THROW_ON_ERROR) ?? new \stdClass();
        } catch (\JsonException) {
            return $this->json(['error' => 'Invalid JSON payload'], Response::HTTP_BAD_REQUEST);
        }

        if (!$this->verifySessionCsrfToken(self::CSRF_PAGE, trim((string) ($data->csrfToken ?? '')))) {
            return $this->json(['error' => Translation::get(key: 'ad_msg_noauth')], Response::HTTP_UNAUTHORIZED);
        }

        $filteredEndpoint = Filter::filterVar($data->endpoint ?? '', FILTER_SANITIZE_URL);
        $endpoint = is_string($filteredEndpoint) ? $filteredEndpoint : '';

        if ($endpoint === '') {
            return $this->json(['error' => 'Missing endpoint'], Response::HTTP_BAD_REQUEST);
        }

        $endpointHash = hash('sha256', $endpoint);
        $userId = $this->currentUser->getUserId();

        if ($this->pushSubscriptionRepository->deleteByEndpointHashAndUserId($endpointHash, $userId)) {
            return $this->json(['success' => true], Response::HTTP_OK);
        }

        return $this->json(['error' => 'Failed to remove subscription'], Response::HTTP_BAD_REQUEST);
    }

    /**
     * Returns the subscription status for the current user.
     */
    #[Route(path: 'push/status', name: 'api.private.push.status', methods: ['GET'])]
    #[Authenticated]
    public function status(): JsonResponse
    {
        return $this->json([
            'subscribed' => $this->pushSubscriptionRepository->hasSubscription($this->currentUser->getUserId()),
        ], Response::HTTP_OK);
    }
}
