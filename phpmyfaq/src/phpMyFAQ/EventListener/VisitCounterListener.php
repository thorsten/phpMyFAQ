<?php

/**
 * Visit counter listener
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
 * @since     2026-12-07
 */

declare(strict_types=1);

namespace phpMyFAQ\EventListener;

use phpMyFAQ\Configuration;
use phpMyFAQ\Visits\DailyVisits;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Throwable;

/**
 * Counts the visits of the public pages per day. A visitor is counted once per day and PHP session:
 * the session remembers the day it was counted on, and the database only receives "one more visit today".
 * Nothing about the visitor (IP address, user agent, visited pages) is stored.
 */
final readonly class VisitCounterListener
{
    /** @var string Session key holding the day ("Y-m-d") on which this session was counted as a visit */
    public const string SESSION_KEY_COUNTED_DAY = 'pmf-visit-counted';

    public function __construct(
        private Configuration $configuration,
        private DailyVisits $dailyVisits,
        private SessionInterface $session,
    ) {
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if (!$this->isPageView($request, $event->getResponse())) {
            return;
        }

        try {
            if ($this->isBot($request)) {
                return;
            }

            $this->countOncePerDay($request);
        } catch (Throwable $throwable) {
            // A statistic must never break the page the visitor asked for
            $this->configuration->getLogger()->error('The visit could not be counted.', [
                'message' => $throwable->getMessage(),
            ]);
        }
    }

    private function countOncePerDay(Request $request): void
    {
        $requestTime = (int) $request->server->get('REQUEST_TIME');
        $timestamp = $requestTime !== 0 ? $requestTime : time();
        $today = date(format: 'Y-m-d', timestamp: $timestamp);

        if ($this->session->get(self::SESSION_KEY_COUNTED_DAY) === $today) {
            return;
        }

        if ($this->dailyVisits->countVisit($timestamp)) {
            $this->session->set(self::SESSION_KEY_COUNTED_DAY, $today);
        }
    }

    /**
     * A page view is a successfully delivered HTML page; API calls, redirects and error pages are none.
     */
    private function isPageView(Request $request, Response $response): bool
    {
        if (!$request->isMethod(Request::METHOD_GET) || !$response->isSuccessful()) {
            return false;
        }

        $contentType = $response->headers->get('Content-Type');

        // Symfony sets text/html on send() when nothing else was given
        if ($contentType === null || $contentType === '') {
            return true;
        }

        return str_starts_with(strtolower($contentType), 'text/html');
    }

    private function isBot(Request $request): bool
    {
        $userAgent = (string) $request->headers->get('user-agent');
        $bots = explode(',', (string) $this->configuration->get(item: 'main.botIgnoreList'));

        foreach ($bots as $bot) {
            $bot = trim($bot);
            if ($bot !== '' && stripos($userAgent, $bot) !== false) {
                return true;
            }
        }

        return false;
    }
}
