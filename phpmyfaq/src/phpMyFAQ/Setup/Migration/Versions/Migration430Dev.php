<?php

/**
 * Migration for phpMyFAQ 4.3.0-dev.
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

namespace phpMyFAQ\Setup\Migration\Versions;

use phpMyFAQ\Setup\Migration\AbstractMigration;
use phpMyFAQ\Setup\Migration\Operations\OperationRecorder;

readonly class Migration430Dev extends AbstractMigration
{
    public function getVersion(): string
    {
        return '4.3.0-dev';
    }

    public function getDependencies(): array
    {
        return ['4.2.0-RC.3'];
    }

    public function getDescription(): string
    {
        return 'Job queue failure, priority and scheduler tracking; remember-me token rotation columns';
    }

    /**
     * Every step is guarded by a column check so the migration stays safe to re-run.
     */
    public function up(OperationRecorder $recorder): void
    {
        if (!$this->columnExists('faquser', 'remember_me_previous')) {
            $recorder->addSql(
                $this->addColumn('faquser', 'remember_me_previous', $this->varcharType(150) . ' NULL'),
                'Add remember_me_previous column to faquser',
            );
        }

        if (!$this->columnExists('faquser', 'remember_me_rotated')) {
            $recorder->addSql(
                $this->addColumn('faquser', 'remember_me_rotated', $this->integerType() . ' NULL'),
                'Add remember_me_rotated column to faquser',
            );
        }

        if (!$this->columnExists('faquser', 'remember_me_series')) {
            $recorder->addSql(
                $this->addColumn('faquser', 'remember_me_series', $this->varcharType(64) . ' NULL'),
                'Add remember_me_series column to faquser',
            );
        }

        $this->upgradeJobQueue($recorder);
        $this->addRunnerConfiguration($recorder);
    }

    private function upgradeJobQueue(OperationRecorder $recorder): void
    {
        if (!$this->columnExists('faqjobs', 'attempts')) {
            $recorder->addSql(
                $this->addColumn('faqjobs', 'attempts', $this->integerType() . ' NOT NULL', '0'),
                'Add attempts column to faqjobs',
            );
        }

        if (!$this->columnExists('faqjobs', 'priority')) {
            $recorder->addSql(
                $this->addColumn('faqjobs', 'priority', $this->integerType() . ' NOT NULL', '0'),
                'Add priority column to faqjobs',
            );
        }

        if (!$this->columnExists('faqjobs', 'failed_at')) {
            $recorder->addSql(
                $this->addColumn('faqjobs', 'failed_at', $this->timestampType(false) . ' NULL'),
                'Add failed_at column to faqjobs',
            );
        }

        if (!$this->columnExists('faqjobs', 'last_error')) {
            $recorder->addSql(
                $this->addColumn('faqjobs', 'last_error', $this->textType() . ' NULL'),
                'Add last_error column to faqjobs',
            );
        }

        if (!$this->hasIndex('faqjobs', 'idx_faqjobs_failed_at')) {
            $recorder->addSql($this->createIndex('faqjobs', 'idx_faqjobs_failed_at', 'failed_at'), 'Index failed jobs');
        }

        if ($this->schedulerTableExists()) {
            return;
        }

        $columns = sprintf(
            'name %s NOT NULL, last_run_at %s NULL, last_status %s NULL, PRIMARY KEY (name)',
            $this->varcharType(100),
            $this->timestampType(false),
            $this->varcharType(20),
        );

        if ($this->isSqlServer()) {
            $recorder->addSql(
                sprintf(
                    "IF NOT EXISTS (SELECT * FROM sys.objects WHERE object_id = OBJECT_ID(N'%s') AND type = 'U') "
                    . 'CREATE TABLE %s (%s)',
                    $this->table('faqscheduler_tasks'),
                    $this->table('faqscheduler_tasks'),
                    $columns,
                ),
                'Create faqscheduler_tasks',
            );

            return;
        }

        $recorder->addSql(
            sprintf('CREATE TABLE IF NOT EXISTS %s (%s)', $this->table('faqscheduler_tasks'), $columns),
            'Create faqscheduler_tasks',
        );
    }

    /**
     * MySQL and MariaDB throw on SHOW COLUMNS for a table that does not exist, where the other
     * databases return an empty result, so a driver exception here means the table is missing.
     */
    private function schedulerTableExists(): bool
    {
        try {
            return $this->columnExists('faqscheduler_tasks', 'name');
        } catch (\Throwable) {
            return false;
        }
    }

    private function addRunnerConfiguration(OperationRecorder $recorder): void
    {
        $defaults = [
            'queue.runner' => 'in-request',
            'queue.webCronToken' => bin2hex(random_bytes(32)),
            'queue.webCronMaxJobs' => '50',
            'queue.webCronMaxSeconds' => '20',
            'queue.lastRunAt' => '0',
            'queue.lastRunBy' => '',
            'queue.stallWarningSeconds' => '3600',
            'queue.failedRetentionDays' => '30',
            'queue.reservationTimeout' => '900',
        ];

        foreach ($defaults as $key => $value) {
            if ($this->getConfig($key) !== null) {
                continue;
            }

            $recorder->addConfig($key, $value);
        }
    }
}
