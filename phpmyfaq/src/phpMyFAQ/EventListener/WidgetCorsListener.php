<?php

/**
 * Refuses widget requests by origin and sends the CORS headers of the allowed ones.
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
 * @since     2026-12-17
 */

declare(strict_types=1);

namespace phpMyFAQ\EventListener;

use InvalidArgumentException;
use phpMyFAQ\Configuration;
use phpMyFAQ\Widget\AllowedOrigins;
use phpMyFAQ\Widget\OriginDecision;
use phpMyFAQ\Widget\OriginVerdict;
use phpMyFAQ\Widget\WidgetOrigin;
use phpMyFAQ\Widget\WidgetOriginPolicy;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

final readonly class WidgetCorsListener
{
    private const string ROUTE_PREFIX = 'api.widget.';
    private const string CORS_ORIGIN_ATTRIBUTE = '_widget_cors_origin';

    public function __construct(
        private Configuration $configuration,
    ) {
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$this->isWidgetRoute($request)) {
            return;
        }

        $decision = $this->decide($request);

        if ($decision->verdict === OriginVerdict::NotFound) {
            $this->refuse($event, Response::HTTP_NOT_FOUND, 'The widget is not enabled on this phpMyFAQ installation.');
            return;
        }

        if ($decision->verdict === OriginVerdict::Refused) {
            $this->refuse(
                $event,
                Response::HTTP_FORBIDDEN,
                'This origin is not allowed to embed the widget. Add it to the allowed origins.',
            );
            return;
        }

        if ($decision->corsOrigin !== null) {
            $request->attributes->set(self::CORS_ORIGIN_ATTRIBUTE, $decision->corsOrigin);
        }
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$this->isWidgetRoute($request)) {
            return;
        }

        $response = $event->getResponse();
        // The answer depends on the origin in every case, also when it is a refusal.
        $response->setVary('Origin', replace: false);

        $corsOrigin = $request->attributes->getString(self::CORS_ORIGIN_ATTRIBUTE);
        if ($corsOrigin !== '') {
            $response->headers->set('Access-Control-Allow-Origin', $corsOrigin);
        }
    }

    /**
     * A refusal names the origin of the request, so the widget on the refused page can read the
     * status and tell the site owner why it does not start. The body is a fixed text and no
     * credentials are allowed, so the refused page learns nothing beyond the refusal.
     */
    private function refuse(RequestEvent $event, int $status, string $message): void
    {
        $origin = (string) $event->getRequest()->headers->get('Origin', '');
        if ($origin !== '' && $origin !== '*') {
            $event->getRequest()->attributes->set(self::CORS_ORIGIN_ATTRIBUTE, $origin);
        }

        $event->setResponse(new JsonResponse(['error' => $message], $status));
    }

    private function isWidgetRoute(Request $request): bool
    {
        return str_starts_with((string) $request->attributes->get('_route', ''), self::ROUTE_PREFIX);
    }

    private function decide(Request $request): OriginDecision
    {
        // In login-only mode an anonymous visitor may read nothing, and the widget shows only that.
        if (
            $this->configuration->get('widget.enabled') !== true
            || $this->configuration->get(item: 'security.enableLoginOnly') === true
        ) {
            return OriginDecision::notFound();
        }

        try {
            $instanceOrigin = WidgetOrigin::ofUrl($this->configuration->getDefaultUrl());
        } catch (InvalidArgumentException) {
            return OriginDecision::refused();
        }

        $policy = new WidgetOriginPolicy(
            enabled: true,
            allowedOrigins: AllowedOrigins::fromStoredValue((string) $this->configuration->get(
                'widget.allowedOrigins',
            )),
            instanceOrigin: $instanceOrigin,
        );

        return $policy->decide($request->headers->get('Origin'), $request->headers->get('Sec-Fetch-Site'));
    }
}
