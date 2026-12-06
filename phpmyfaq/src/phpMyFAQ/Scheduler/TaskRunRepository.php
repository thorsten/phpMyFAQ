<?php

/**
 * Stores when each scheduled task last ran.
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
 * @since     2026-12-06
 */

declare(strict_types=1);

namespace phpMyFAQ\Scheduler;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use RuntimeException;

class TaskRunRepository
{
    public function __construct(
        private readonly Configuration $configuration,
    ) {
    }

    public function lastRunAt(string $name): ?int
    {
        return $this->all()[$name]['lastRunAt'] ?? null;
    }

    public function record(string $name, int $ranAt, string $status): void
    {
        $db = $this->configuration->getDb();
        $table = $this->table();
        $ranAtValue = $db->escape(new DateTimeImmutable('@' . $ranAt)->format('Y-m-d H:i:s'));
        $nameValue = $db->escape($name);
        $statusValue = $db->escape($status);

        $updated = $db->query(sprintf(
            "UPDATE %s SET last_run_at = '%s', last_status = '%s' WHERE name = '%s'",
            $table,
            $ranAtValue,
            $statusValue,
            $nameValue,
        ));
        if ($updated !== false && $db->affectedRows() === 1) {
            return;
        }

        $inserted = $db->query(sprintf(
            "INSERT INTO %s (name, last_run_at, last_status) VALUES ('%s', '%s', '%s')",
            $table,
            $nameValue,
            $ranAtValue,
            $statusValue,
        ));
        if ($inserted === false) {
            throw new RuntimeException(sprintf(
                'Unable to record the run of scheduler task "%s": %s',
                $name,
                $db->error(),
            ));
        }
    }

    /**
     * @return array<string, array{lastRunAt: ?int, lastStatus: ?string}>
     */
    public function all(): array
    {
        $db = $this->configuration->getDb();
        $result = $db->query(sprintf('SELECT name, last_run_at, last_status FROM %s', $this->table()));
        if ($result === false) {
            throw new RuntimeException('Unable to read the scheduler task runs: ' . $db->error());
        }

        $runs = [];
        while (true) {
            // The drivers disagree on the end of a result: null, false or an empty array.
            $row = $db->fetchArray($result);
            if (!is_array($row) || $row === []) {
                break;
            }

            $runs[(string) $row['name']] = [
                'lastRunAt' => $this->toTimestamp($row['last_run_at'] ?? null),
                'lastStatus' => ($row['last_status'] ?? null) === null ? null : (string) $row['last_status'],
            ];
        }

        return $runs;
    }

    /**
     * Drivers return timestamp cells as DateTime objects, plain strings or strings with fractions.
     * Stored in UTC by record().
     */
    private function toTimestamp(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            $value = $value->format('Y-m-d H:i:s');
        }

        $parsed = DateTimeImmutable::createFromFormat(
            'Y-m-d H:i:s',
            substr(string: (string) $value, offset: 0, length: 19),
            new DateTimeZone('UTC'),
        );

        return $parsed === false ? null : $parsed->getTimestamp();
    }

    private function table(): string
    {
        return Database::getTablePrefix() . 'faqscheduler_tasks';
    }
}
