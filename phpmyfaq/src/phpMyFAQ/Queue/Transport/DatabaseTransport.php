<?php

/**
 * Database-backed queue transport.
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

namespace phpMyFAQ\Queue\Transport;

use DateTimeImmutable;
use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Json;
use phpMyFAQ\Database;
use RuntimeException;

readonly class DatabaseTransport
{
    public function __construct(
        private Configuration $configuration,
    ) {
    }

    private const int MAX_ERROR_LENGTH = 2000;

    private const string COLUMNS = 'id, queue, body, headers, attempts, failed_at';

    private function table(): string
    {
        return Database::getTablePrefix() . 'faqjobs';
    }

    private function now(): string
    {
        return new DateTimeImmutable()->format('Y-m-d H:i:s');
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private function hydrate(array $row): ReservedJob
    {
        $headers = $this->decodeHeaders((string) ($row['headers'] ?? ''));
        // Jobs written by 4.2 counted their attempts in the headers.
        $legacyAttempts = (int) ($headers['attempts'] ?? 0);
        unset($headers['attempts']);

        return new ReservedJob(
            id: (int) $row['id'],
            queue: (string) $row['queue'],
            body: (string) $row['body'],
            headers: $headers,
            attempts: max((int) ($row['attempts'] ?? 0), $legacyAttempts),
            failed: ($row['failed_at'] ?? null) !== null,
        );
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function fetchRows(mixed $result): array
    {
        $rows = [];
        while (true) {
            // The drivers disagree on the end of a result: null, false or an empty array.
            $row = $this->configuration->getDb()->fetchArray($result);
            if (!is_array($row) || $row === []) {
                break;
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * The drivers return timestamps as DateTime objects (sqlsrv), as 'Y-m-d H:i:s.000' (PDO SQL Server)
     * or as 'Y-m-d H:i:s'; callers get the last form.
     */
    private function formatTimestamp(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        return substr((string) $value, 0, 19);
    }

    private function truncate(string $error): string
    {
        return mb_substr($error, 0, self::MAX_ERROR_LENGTH);
    }

    private function claim(int $jobId, string $now): bool
    {
        $db = $this->configuration->getDb();
        $claimed = $db->query(sprintf(
            "UPDATE %s SET delivered_at = '%s' WHERE id = %d AND delivered_at IS NULL AND failed_at IS NULL",
            $this->table(),
            $now,
            $jobId,
        ));

        return $claimed !== false && $db->affectedRows() === 1;
    }

    /**
     * @param array<string, mixed> $headers
     */
    public function enqueue(
        string $body,
        array $headers = [],
        string $queue = 'default',
        ?DateTimeImmutable $availableAt = null,
        int $priority = 0,
    ): int {
        $db = $this->configuration->getDb();
        $availableAt ??= new DateTimeImmutable();

        $query = sprintf(
            'INSERT INTO %s (queue, body, headers, available_at, delivered_at, created, attempts, priority) '
            . "VALUES ('%s', '%s', '%s', '%s', NULL, %s, 0, %d)",
            $this->table(),
            $db->escape($queue),
            $db->escape($body),
            $db->escape(json_encode($headers, JSON_THROW_ON_ERROR)),
            $db->escape($availableAt->format('Y-m-d H:i:s')),
            $db->now(),
            $priority,
        );

        if ($db->query($query) === false) {
            throw new RuntimeException('Unable to enqueue job: ' . $db->error());
        }

        return (int) $db->lastInsertId();
    }

    /**
     * Reserves the next due job, highest priority first.
     *
     * @param list<string> $queues empty = every queue
     */
    public function reserve(array $queues = []): ?ReservedJob
    {
        $db = $this->configuration->getDb();
        $queueFilter = '';
        if ($queues !== []) {
            $quoted = array_map(static fn(string $queue): string => "'" . $db->escape($queue) . "'", $queues);
            $queueFilter = sprintf('queue IN (%s) AND ', implode(', ', $quoted));
        }

        // The reservation time comes from the same clock as available_at and as the cutoff in
        // findStaleReservations(); the database clock may run in another time zone.
        $now = $db->escape($this->now());
        $result = $db->query(
            sprintf(
                'SELECT %s FROM %s WHERE %sdelivered_at IS NULL AND failed_at IS NULL '
                . "AND available_at <= '%s' ORDER BY priority DESC, available_at ASC, id ASC",
                self::COLUMNS,
                $this->table(),
                $queueFilter,
                $now,
            ),
            0,
            10,
        );
        if ($result === false) {
            throw new RuntimeException('Unable to fetch queued jobs: ' . $db->error());
        }

        foreach ($this->fetchRows($result) as $row) {
            if ($this->claim((int) $row['id'], $now)) {
                return $this->hydrate($row);
            }
        }

        return null;
    }

    /**
     * Reads a job in any state without reserving it.
     */
    public function find(int $jobId): ?ReservedJob
    {
        $db = $this->configuration->getDb();
        $result = $db->query(sprintf('SELECT %s FROM %s WHERE id = %d', self::COLUMNS, $this->table(), $jobId));
        if ($result === false) {
            throw new RuntimeException(sprintf('Unable to fetch queue job %d: %s', $jobId, $db->error()));
        }

        $rows = $this->fetchRows($result);

        return $rows === [] ? null : $this->hydrate($rows[0]);
    }

    /**
     * Reserves the named job. Returns null when it is reserved, failed, not yet due or gone.
     */
    public function reserveById(int $jobId): ?ReservedJob
    {
        if (!$this->find($jobId) instanceof ReservedJob) {
            return null;
        }

        // Unlike reserve(), the caller names the job, so the due check has to happen here:
        // a job that waits for its retry delay must not be run early by an impatient browser.
        $db = $this->configuration->getDb();
        $now = $db->escape($this->now());
        $claimed = $db->query(sprintf(
            "UPDATE %s SET delivered_at = '%s' WHERE id = %d AND delivered_at IS NULL AND failed_at IS NULL "
            . "AND available_at <= '%s'",
            $this->table(),
            $now,
            $jobId,
            $now,
        ));

        if ($claimed === false || $db->affectedRows() !== 1) {
            return null;
        }

        // A worker may have run a chunk between the first read and the claim: hand out the current row.
        return $this->find($jobId);
    }

    public function acknowledge(int $jobId): bool
    {
        $db = $this->configuration->getDb();

        return $db->query(sprintf('DELETE FROM %s WHERE id = %d', $this->table(), $jobId)) !== false;
    }

    /**
     * @param array<string, mixed> $headers
     */
    public function release(
        int $jobId,
        DateTimeImmutable $availableAt,
        array $headers,
        int $attempts,
        ?string $lastError = null,
    ): bool {
        $db = $this->configuration->getDb();

        return (
            $db->query(sprintf(
                "UPDATE %s SET delivered_at = NULL, available_at = '%s', headers = '%s', attempts = %d, "
                . 'last_error = %s WHERE id = %d',
                $this->table(),
                $db->escape($availableAt->format('Y-m-d H:i:s')),
                $db->escape(json_encode($headers, JSON_THROW_ON_ERROR)),
                $attempts,
                $lastError === null ? 'NULL' : "'" . $db->escape($this->truncate($lastError)) . "'",
                $jobId,
            )) !== false
        );
    }

    public function markFailed(int $jobId, int $attempts, string $error): bool
    {
        $db = $this->configuration->getDb();

        return (
            $db->query(sprintf(
                "UPDATE %s SET delivered_at = NULL, failed_at = '%s', attempts = %d, last_error = '%s' WHERE id = %d",
                $this->table(),
                $db->escape($this->now()),
                $attempts,
                $db->escape($this->truncate($error)),
                $jobId,
            )) !== false
        );
    }

    public function retryFailed(int $jobId): bool
    {
        $db = $this->configuration->getDb();
        $updated = $db->query(sprintf(
            "UPDATE %s SET failed_at = NULL, delivered_at = NULL, attempts = 0, available_at = '%s', "
            . "headers = '{}' WHERE id = %d AND failed_at IS NOT NULL",
            $this->table(),
            $db->escape($this->now()),
            $jobId,
        ));

        return $updated !== false && $db->affectedRows() === 1;
    }

    /**
     * Deletes a failed job; jobs that have not failed stay.
     */
    public function discard(int $jobId): bool
    {
        $db = $this->configuration->getDb();
        $deleted = $db->query(sprintf(
            'DELETE FROM %s WHERE id = %d AND failed_at IS NOT NULL',
            $this->table(),
            $jobId,
        ));

        return $deleted !== false && $db->affectedRows() === 1;
    }

    public function deleteFailedBefore(DateTimeImmutable $cutoff): int
    {
        $db = $this->configuration->getDb();
        $deleted = $db->query(sprintf(
            "DELETE FROM %s WHERE failed_at IS NOT NULL AND failed_at < '%s'",
            $this->table(),
            $db->escape($cutoff->format('Y-m-d H:i:s')),
        ));

        return $deleted === false ? 0 : $db->affectedRows();
    }

    /**
     * @return list<FailedJob>
     */
    public function findFailed(int $limit = 100): array
    {
        $db = $this->configuration->getDb();
        $result = $db->query(
            sprintf(
                'SELECT id, queue, body, attempts, failed_at, last_error FROM %s '
                . 'WHERE failed_at IS NOT NULL ORDER BY failed_at DESC, id DESC',
                $this->table(),
            ),
            0,
            $limit,
        );
        if ($result === false) {
            throw new RuntimeException('Unable to fetch failed jobs: ' . $db->error());
        }

        $failed = [];
        foreach ($this->fetchRows($result) as $row) {
            $messageClass = Json::decodeAssoc((string) $row['body'])['class'] ?? null;
            $failed[] = new FailedJob(
                id: (int) $row['id'],
                queue: (string) $row['queue'],
                messageClass: is_string($messageClass) ? $messageClass : 'unknown',
                attempts: (int) $row['attempts'],
                failedAt: $this->formatTimestamp($row['failed_at'] ?? null) ?? '',
                lastError: (string) ($row['last_error'] ?? ''),
            );
        }

        return $failed;
    }

    /**
     * @return list<QueueStatistics>
     */
    public function statistics(): array
    {
        $db = $this->configuration->getDb();
        $pending = [];
        $failed = [];
        $oldest = [];

        $result = $db->query(sprintf(
            // available_at is written by PHP; created comes from the database clock, which may use another zone.
            'SELECT queue, COUNT(*) AS total, MIN(available_at) AS oldest FROM %s WHERE failed_at IS NULL GROUP BY queue',
            $this->table(),
        ));
        if ($result === false) {
            throw new RuntimeException('Unable to count pending jobs: ' . $db->error());
        }

        foreach ($this->fetchRows($result) as $row) {
            $pending[(string) $row['queue']] = (int) $row['total'];
            $oldest[(string) $row['queue']] = $this->formatTimestamp($row['oldest'] ?? null);
        }

        $result = $db->query(sprintf(
            'SELECT queue, COUNT(*) AS total FROM %s WHERE failed_at IS NOT NULL GROUP BY queue',
            $this->table(),
        ));
        if ($result === false) {
            throw new RuntimeException('Unable to count failed jobs: ' . $db->error());
        }

        foreach ($this->fetchRows($result) as $row) {
            $failed[(string) $row['queue']] = (int) $row['total'];
        }

        $queues = array_unique([...array_keys($pending), ...array_keys($failed)]);
        sort($queues);

        return array_map(
            static fn(string $queue): QueueStatistics => new QueueStatistics(
                queue: $queue,
                pending: $pending[$queue] ?? 0,
                failed: $failed[$queue] ?? 0,
                oldestPending: $oldest[$queue] ?? null,
            ),
            $queues,
        );
    }

    /**
     * Returns the jobs reserved before the given time that were neither acknowledged nor released,
     * because the worker that reserved them ended while handling them.
     *
     * @return list<ReservedJob>
     */
    public function findStaleReservations(DateTimeImmutable $reservedBefore): array
    {
        $db = $this->configuration->getDb();
        $result = $db->query(sprintf(
            "SELECT %s FROM %s WHERE delivered_at IS NOT NULL AND failed_at IS NULL AND delivered_at < '%s' "
            . 'ORDER BY id ASC',
            self::COLUMNS,
            $this->table(),
            $db->escape($reservedBefore->format('Y-m-d H:i:s')),
        ));
        if ($result === false) {
            throw new RuntimeException('Unable to fetch stale job reservations: ' . $db->error());
        }

        return array_map($this->hydrate(...), $this->fetchRows($result));
    }

    /**
     * Makes a stale reservation available again. The update only applies while the reservation is
     * still older than the given time, so a job another worker has reserved again in the meantime
     * is left alone.
     *
     * @param array<string, mixed> $headers
     */
    public function releaseStaleReservation(
        int $jobId,
        DateTimeImmutable $reservedBefore,
        array $headers,
        int $attempts,
        string $lastError,
    ): bool {
        $db = $this->configuration->getDb();
        $released = $db->query(sprintf(
            "UPDATE %s SET delivered_at = NULL, available_at = '%s', headers = '%s', attempts = %d, "
            . "last_error = '%s' WHERE id = %d AND delivered_at < '%s'",
            $this->table(),
            $db->escape($this->now()),
            $db->escape(json_encode($headers, JSON_THROW_ON_ERROR)),
            $attempts,
            $db->escape($this->truncate($lastError)),
            $jobId,
            $db->escape($reservedBefore->format('Y-m-d H:i:s')),
        ));

        return $released !== false && $db->affectedRows() === 1;
    }

    /**
     * Marks a stale reservation as failed. Like releaseStaleReservation(), the update only applies
     * while the reservation is still older than the given time.
     */
    public function markStaleReservationFailed(
        int $jobId,
        DateTimeImmutable $reservedBefore,
        int $attempts,
        string $error,
    ): bool {
        $db = $this->configuration->getDb();
        $failed = $db->query(sprintf(
            "UPDATE %s SET delivered_at = NULL, failed_at = '%s', attempts = %d, last_error = '%s' "
            . "WHERE id = %d AND delivered_at < '%s'",
            $this->table(),
            $db->escape($this->now()),
            $attempts,
            $db->escape($this->truncate($error)),
            $jobId,
            $db->escape($reservedBefore->format('Y-m-d H:i:s')),
        ));

        return $failed !== false && $db->affectedRows() === 1;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeHeaders(string $rawHeaders): array
    {
        if ($rawHeaders === '') {
            return [];
        }

        $decoded = Json::decodeAssoc($rawHeaders);
        if ($decoded === null) {
            return [];
        }

        $headers = [];
        foreach ($decoded as $headerName => $headerValue) {
            $headers[(string) $headerName] = $headerValue;
        }

        return $headers;
    }
}
