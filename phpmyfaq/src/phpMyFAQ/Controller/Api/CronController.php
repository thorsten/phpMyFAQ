<?php

/**
 * Token-protected endpoint that runs queued jobs and due tasks for hosts without shell access.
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
 * @since     2026-12-06
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Api;

use OpenApi\Spec as OA;
use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Http\RateLimiter;
use phpMyFAQ\Queue\RunBudget;
use phpMyFAQ\Queue\Runner\QueueRunner;
use phpMyFAQ\Queue\Runner\RunnerType;
use phpMyFAQ\Queue\Runner\WebCronToken;
use phpMyFAQ\Security\Attribute\PublicAccess;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

/**
 * Processes queued jobs and due scheduler tasks for installations without shell access.
 * Call it from a hosting control panel or an external cron service.
 *
 * Like the health endpoint it is independent of the "api.enableAccess" setting; the secret
 * token is its protection. The response never contains job details.
 */
final class CronController extends AbstractController
{
    private const int REQUESTS_PER_MINUTE = 6;

    private const int DEFAULT_MAX_JOBS = 50;

    private const int DEFAULT_MAX_SECONDS = 20;

    /** Upper bound for queue.webCronMaxSeconds, also for a value stored before the limit existed. */
    private const int MAX_SECONDS = 300;

    public function __construct(
        private readonly QueueRunner $runner,
        #[\SensitiveParameter]
        private readonly WebCronToken $token,
        private readonly RateLimiter $rateLimiter,
    ) {
        parent::__construct();
    }

    #[OA\Operation\Get(path: '/api/cron/run', operationId: 'runCron', tags: ['Public Endpoints'])]
    #[OA\Response(
        response: 200,
        description: 'The run finished ("ok") or another run is active ("locked").',
        content: new OA\MediaType\Json(example: '{"status": "ok"}'),
    )]
    #[OA\Response(response: 403, description: 'The token is missing or wrong.')]
    #[OA\Response(
        response: 500,
        description: 'The run failed.',
        content: new OA\MediaType\Json(example: '{"status": "error"}'),
    )]
    #[OA\Response(response: 429, description: 'Too many requests from this address.')]
    #[Route(path: 'cron/run', name: 'api.cron.run', methods: ['GET'])]
    #[PublicAccess]
    public function run(Request $request): JsonResponse
    {
        $client = $request->getClientIp() ?? 'anonymous';
        if (!$this->rateLimiter->check('web-cron:' . $client, self::REQUESTS_PER_MINUTE, 60)) {
            return $this->status('rate-limited', Response::HTTP_TOO_MANY_REQUESTS, $this->rateLimiter->getHeaders());
        }

        $candidate = $this->candidate($request);
        if (!is_string($candidate) || !$this->token->matches($candidate)) {
            return $this->status('forbidden', Response::HTTP_FORBIDDEN);
        }

        try {
            $result = $this->runner->run(RunnerType::WebCron, $this->budget());
        } catch (Throwable $throwable) {
            // The message and trace stay in the log; the caller only learns that the run failed.
            $this->configuration->getLogger()->error('The web cron run failed.', [
                'message' => $throwable->getMessage(),
                'trace' => $throwable->getTraceAsString(),
            ]);

            return $this->status('error', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        // The lock store is unusable (the lock logged why): no run can happen until it is fixed.
        if ($result->isUnavailable()) {
            return $this->status('error', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $this->status($result->status, Response::HTTP_OK);
    }

    /**
     * An empty header counts as absent. The query value is read raw: the typed accessor throws
     * on an array value, which would answer 400 instead of the uniform 403.
     */
    private function candidate(Request $request): mixed
    {
        $header = $request->headers->get('X-Cron-Token');
        if (is_string($header) && $header !== '') {
            return $header;
        }

        return $request->query->all()['token'] ?? null;
    }

    private function budget(): RunBudget
    {
        $maxJobs = (int) ($this->configuration->get('queue.webCronMaxJobs') ?? 0);
        $maxSeconds = (int) ($this->configuration->get('queue.webCronMaxSeconds') ?? 0);

        // A web request must always be bounded; 0 ("unlimited") is not accepted here.
        return new RunBudget(
            $maxJobs > 0 ? $maxJobs : self::DEFAULT_MAX_JOBS,
            $maxSeconds > 0 ? min($maxSeconds, self::MAX_SECONDS) : self::DEFAULT_MAX_SECONDS,
        );
    }

    /**
     * @param array<string, int|string> $headers
     */
    private function status(string $status, int $code, array $headers = []): JsonResponse
    {
        $response = $this->json(['status' => $status], $code);
        $response->headers->set('Cache-Control', 'no-store');
        foreach ($headers as $name => $value) {
            $response->headers->set($name, (string) $value);
        }

        return $response;
    }
}
