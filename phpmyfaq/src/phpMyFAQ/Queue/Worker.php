<?php

/**
 * Queue worker.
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
 * @since     2026-02-11
 */

declare(strict_types=1);

namespace phpMyFAQ\Queue;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;
use phpMyFAQ\Core\Json;
use phpMyFAQ\Queue\Handler\ResumableHandler;
use phpMyFAQ\Queue\Message\QueueMessageInterface;
use phpMyFAQ\Queue\Transport\DatabaseTransport;
use phpMyFAQ\Queue\Transport\ReservedJob;
use RuntimeException;
use Throwable;

class Worker
{
    private const int MAX_CONTINUATIONS = 1000;

    /**
     * Longest time one chunk of a resumable job may take, also within a longer run. It stays well
     * below the shortest reservation timeout (60 s), so a healthy chunk is never taken for stale.
     */
    private const float MAX_CHUNK_SECONDS = 20.0;

    /** @var array<string, callable|ResumableHandler> */
    private array $handlers = [];

    /** @var Closure(): float */
    private readonly Closure $now;

    /**
     * @param int $reservationTimeout Seconds after which a reserved job counts as interrupted and
     *   is made available again. It has to be longer than the longest job runs, otherwise a job
     *   that is still being handled gets handled a second time.
     * @param (Closure(): float)|null $now seconds as a float; injected by tests
     */
    public function __construct(
        private readonly DatabaseTransport $databaseTransport,
        private readonly int $reservationTimeout = 900,
        ?Closure $now = null,
    ) {
        if ($reservationTimeout < 1) {
            throw new InvalidArgumentException(sprintf(
                'The queue reservation timeout must be at least 1 second, got %d.',
                $reservationTimeout,
            ));
        }

        $this->now = $now ?? static fn(): float => microtime(true);
    }

    public function registerHandler(string $messageClass, callable|ResumableHandler $handler): void
    {
        $this->handlers[$messageClass] = $handler;
    }

    /**
     * Runs one available job, from the given queues or from any queue if none is given.
     *
     * @param list<string> $queues
     */
    public function runOnce(array $queues = [], ?float $deadline = null): bool
    {
        $job = $this->databaseTransport->reserve($queues);
        if ($job === null) {
            return false;
        }

        $this->process($job, $deadline);

        return true;
    }

    /**
     * Runs one chunk of an already reserved job and settles it: acknowledge, continue later,
     * retry or fail.
     */
    public function process(ReservedJob $job, ?float $deadline = null): JobOutcome
    {
        try {
            return $this->processChunk($job, $deadline);
        } catch (Throwable $throwable) {
            // Settling the job failed; it stays reserved and runs again once its reservation is stale.
            error_log(sprintf(
                'Queue job %d could not be settled, it will run again once its reservation is stale: %s',
                $job->id,
                $this->describe($throwable),
            ));

            return JobOutcome::retry();
        }
    }

    private function processChunk(ReservedJob $job, ?float $deadline): JobOutcome
    {
        try {
            $message = $this->decodeMessage($job->body);
        } catch (Throwable $throwable) {
            // Retrying cannot repair a body that does not decode.
            $this->fail($job, $job->attempts + 1, $this->describe($throwable));
            return JobOutcome::failed();
        }

        $handler = $this->handlers[$message::class] ?? null;
        if ($handler === null) {
            $this->fail($job, $job->attempts + 1, 'No queue handler registered for message class: ' . $message::class);
            return JobOutcome::failed();
        }

        try {
            $outcome = $this->invoke($handler, $message, $job, $deadline);
        } catch (Throwable $throwable) {
            return $this->retryOrFail($job, RetryPolicy::for($message), $this->describe($throwable));
        }

        return match ($outcome->status) {
            'finished' => $this->finish($job, $outcome),
            'continue' => $this->continueLater($job, $outcome),
            'retry' => $this->retryOrFail($job, RetryPolicy::for($message), 'The handler asked for a retry.'),
            default => $this->failReported($job),
        };
    }

    private function finish(ReservedJob $job, JobOutcome $outcome): JobOutcome
    {
        $this->acknowledge($job->id);

        return $outcome;
    }

    private function failReported(ReservedJob $job): JobOutcome
    {
        $this->fail($job, $job->attempts + 1, 'The handler reported the job as failed.');

        return JobOutcome::failed();
    }

    private function invoke(
        callable|ResumableHandler $handler,
        QueueMessageInterface $message,
        ReservedJob $job,
        ?float $deadline,
    ): JobOutcome {
        if (!$handler instanceof ResumableHandler) {
            $handler($message);
            return JobOutcome::finished();
        }

        $cursor = $job->headers['cursor'] ?? null;
        $chunkDeadline = ($this->now)() + self::MAX_CHUNK_SECONDS;

        return $handler->handle(
            $message,
            new JobContext(
                cursor: is_string($cursor) ? $cursor : null,
                deadline: $deadline === null ? $chunkDeadline : min($deadline, $chunkDeadline),
            ),
        );
    }

    private function continueLater(ReservedJob $job, JobOutcome $outcome): JobOutcome
    {
        $continuations = (int) ($job->headers['continuations'] ?? 0);
        if ($continuations >= self::MAX_CONTINUATIONS) {
            $this->fail(
                $job,
                $job->attempts,
                sprintf('The job asked to continue more than %d times without finishing.', self::MAX_CONTINUATIONS),
            );
            return JobOutcome::failed();
        }

        try {
            $released = $this->databaseTransport->release(
                $job->id,
                new DateTimeImmutable(),
                [
                    'cursor' => $outcome->cursor,
                    'done' => $outcome->done,
                    'total' => $outcome->total,
                    'continuations' => $continuations + 1,
                ],
                $job->attempts,
                null,
            );
        } catch (JsonException $jsonException) {
            $this->fail(
                $job,
                $job->attempts,
                'The handler returned a cursor that cannot be encoded as JSON: ' . $jsonException->getMessage(),
            );
            return JobOutcome::failed();
        }

        if (!$released) {
            return $this->releaseFailed($job);
        }

        return $outcome;
    }

    private function retryOrFail(ReservedJob $job, RetryPolicy $policy, string $reason): JobOutcome
    {
        $attempts = $job->attempts + 1;

        if ($policy->isExhausted($attempts)) {
            $this->fail($job, $attempts, $reason);
            return JobOutcome::failed();
        }

        $this->log($job, $attempts, $policy->maxAttempts, 'job will be retried', $reason);
        $released = $this->databaseTransport->release(
            $job->id,
            new DateTimeImmutable(sprintf('+%d seconds', $policy->delayAfter($attempts))),
            $job->headers,
            $attempts,
            $reason,
        );

        return $released ? JobOutcome::retry() : $this->releaseFailed($job);
    }

    private function releaseFailed(ReservedJob $job): JobOutcome
    {
        error_log(sprintf(
            'Queue job %d could not be released; it will run again once its reservation is stale.',
            $job->id,
        ));

        return JobOutcome::retry();
    }

    private function fail(ReservedJob $job, int $attempts, string $reason): void
    {
        $this->log($job, $attempts, $attempts, 'job marked as failed', $reason);

        if ($this->databaseTransport->markFailed($job->id, $attempts, $reason)) {
            return;
        }

        error_log(sprintf(
            'Queue job %d could not be marked as failed; it will run again once its reservation is stale.',
            $job->id,
        ));
    }

    private function describe(Throwable $throwable): string
    {
        return sprintf(
            '%s: %s in %s:%d',
            $throwable::class,
            $throwable->getMessage(),
            $throwable->getFile(),
            $throwable->getLine(),
        );
    }

    private function log(ReservedJob $job, int $attempts, int $maxAttempts, string $decision, string $reason): void
    {
        error_log(sprintf(
            'Queue job %d (%s) failed on attempt %d of %d, %s: %s',
            $job->id,
            $this->messageClassOf($job->body),
            $attempts,
            $maxAttempts,
            $decision,
            $reason,
        ));
    }

    /**
     * Makes jobs available again whose worker ended while handling them (execution time or memory
     * limit, fatal error, killed process), so nothing acknowledged or released them. The
     * interrupted run counts as a failed attempt, so a job that takes the worker down every time
     * is marked failed like any other failing job instead of being retried forever.
     *
     * @return int Number of interrupted jobs found
     */
    public function releaseStaleReservations(): int
    {
        $reservedBefore = new DateTimeImmutable(sprintf('-%d seconds', $this->reservationTimeout));
        $staleJobs = $this->databaseTransport->findStaleReservations($reservedBefore);
        $reason = sprintf(
            'the worker ended while handling it and the reservation is older than %d seconds',
            $this->reservationTimeout,
        );

        foreach ($staleJobs as $job) {
            $attempts = $job->attempts + 1;
            $policy = $this->policyOf($job);

            if ($policy->isExhausted($attempts)) {
                $this->failStale($job, $reservedBefore, $attempts, $reason);
                continue;
            }

            $this->log($job, $attempts, $policy->maxAttempts, 'job will be retried', $reason);
            $this->databaseTransport->releaseStaleReservation(
                $job->id,
                $reservedBefore,
                $job->headers,
                $attempts,
                $reason,
            );
        }

        return count($staleJobs);
    }

    /**
     * Marks a stale job failed only while its reservation is still the stale one: another runner
     * may have released it and a third reserved it again since the stale list was read.
     */
    private function failStale(ReservedJob $job, DateTimeImmutable $reservedBefore, int $attempts, string $reason): void
    {
        if (!$this->databaseTransport->markStaleReservationFailed($job->id, $reservedBefore, $attempts, $reason)) {
            return;
        }

        $this->log($job, $attempts, $attempts, 'job marked as failed', $reason);
    }

    private function policyOf(ReservedJob $job): RetryPolicy
    {
        try {
            return RetryPolicy::for($this->decodeMessage($job->body));
        } catch (Throwable) {
            return RetryPolicy::default();
        }
    }

    /**
     * Runs until no job is left or the budget is spent.
     */
    public function run(RunBudget $budget): int
    {
        $processed = 0;
        $deadline = $budget->maxSeconds === 0 ? null : ($this->now)() + $budget->maxSeconds;

        try {
            $this->releaseStaleReservations();
        } catch (Throwable $exception) {
            error_log('Queue worker error in run() while releasing stale reservations: ' . $this->describe($exception));
        }

        while ($budget->maxJobs === 0 || $processed < $budget->maxJobs) {
            if ($deadline !== null && ($this->now)() >= $deadline) {
                break;
            }

            try {
                if (!$this->runOnce($budget->queues, $deadline)) {
                    break;
                }
            } catch (Throwable $exception) {
                // reserve() itself failed (process() never throws); another round would fail the same way.
                error_log('Queue worker error in run(): ' . $this->describe($exception));
                break;
            }

            ++$processed;
        }

        return $processed;
    }

    /**
     * Removes a finished job. A job that cannot be removed stays reserved and runs again once its
     * reservation is stale, so the failure is logged.
     */
    private function acknowledge(int $jobId): void
    {
        if ($this->databaseTransport->acknowledge($jobId)) {
            return;
        }

        error_log(sprintf(
            'Queue job %d could not be removed from the queue after it finished; it will run again once its reservation is stale.',
            $jobId,
        ));
    }

    /**
     * Reads the message class for the log, also from a body that decodeMessage() rejects.
     */
    private function messageClassOf(string $body): string
    {
        $messageClass = Json::decodeAssoc($body)['class'] ?? null;

        return is_string($messageClass) ? $messageClass : 'unknown message class';
    }

    private function decodeMessage(string $body): QueueMessageInterface
    {
        $decoded = Json::decodeAssoc($body);
        if ($decoded === null || !array_key_exists('class', $decoded)) {
            throw new RuntimeException('Queue job body has an invalid format.');
        }

        $messageClass = (string) $decoded['class'];
        $rawPayload = is_array($decoded['payload'] ?? null) ? $decoded['payload'] : [];
        $payload = [];
        foreach ($rawPayload as $payloadKey => $payloadValue) {
            $payload[(string) $payloadKey] = $payloadValue;
        }

        if (!class_exists($messageClass)) {
            throw new RuntimeException('Queue job references unknown message class: ' . $messageClass);
        }

        if (!is_subclass_of($messageClass, QueueMessageInterface::class)) {
            throw new RuntimeException(
                'Queue message class ' . $messageClass . ' does not implement ' . QueueMessageInterface::class,
            );
        }

        /* @mago-expect analysis:possibly-static-access-on-interface - is_subclass_of() excludes the interface itself */
        return $messageClass::fromArray($payload);
    }
}
