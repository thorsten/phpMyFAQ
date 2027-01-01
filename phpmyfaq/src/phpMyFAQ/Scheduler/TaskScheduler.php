<?php

/**
 * Scheduled background tasks for phpMyFAQ.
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
 * @since     2026-02-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Scheduler;

use phpMyFAQ\Administration\Backup;
use phpMyFAQ\Administration\Session as AdminSession;
use phpMyFAQ\Configuration;
use phpMyFAQ\Enums\BackupType;
use phpMyFAQ\Faq\Statistics;
use Symfony\Component\Filesystem\Filesystem;
use Throwable;

class TaskScheduler
{
    private const int DEFAULT_SESSION_RETENTION_SECONDS = 86_400;

    public function __construct(
        private readonly Configuration $configuration,
        private readonly AdminSession $adminSession,
        private readonly Backup $backup,
        private readonly Statistics $statistics,
        private readonly ?string $backupDirectory = null,
    ) {
    }

    /**
     * Runs all configured scheduler tasks.
     *
     * @return array<string, mixed>
     */
    public function run(): array
    {
        $results = [];

        try {
            $results['sessionCleanup'] = $this->cleanupSessions();
        } catch (Throwable $throwable) {
            $this->configuration->getLogger()->error('Scheduled session cleanup threw an exception.', [
                'message' => $throwable->getMessage(),
                'trace' => $throwable->getTraceAsString(),
            ]);
            $results['sessionCleanup'] = null;
        }

        try {
            $results['searchOptimization'] = $this->optimizeSearchIndex();
        } catch (Throwable $throwable) {
            $this->configuration->getLogger()->error('Scheduled search optimization threw an exception.', [
                'message' => $throwable->getMessage(),
                'trace' => $throwable->getTraceAsString(),
            ]);
            $results['searchOptimization'] = null;
        }

        try {
            $results['statisticsAggregation'] = $this->aggregateStatistics();
        } catch (Throwable $throwable) {
            $this->configuration->getLogger()->error('Scheduled statistics aggregation threw an exception.', [
                'message' => $throwable->getMessage(),
                'trace' => $throwable->getTraceAsString(),
            ]);
            $results['statisticsAggregation'] = null;
        }

        try {
            $results['backupCreation'] = $this->createBackup();
        } catch (Throwable $throwable) {
            $this->configuration->getLogger()->error('Scheduled backup creation threw an exception.', [
                'message' => $throwable->getMessage(),
                'trace' => $throwable->getTraceAsString(),
            ]);
            $results['backupCreation'] = null;
        }

        return $results;
    }

    /**
     * @return array{success: bool, cutoffTimestamp: int, retentionSeconds: int}
     */
    public function cleanupSessions(): array
    {
        $configuredRetention = (int) ($this->configuration->get('session.scheduler.retentionSeconds') ?? 0);
        $retentionSeconds = $configuredRetention > 0 ? $configuredRetention : self::DEFAULT_SESSION_RETENTION_SECONDS;
        $cutoffTimestamp = time() - $retentionSeconds;

        try {
            $success = $this->adminSession->deleteSessions(0, $cutoffTimestamp);
        } catch (Throwable $throwable) {
            $this->configuration->getLogger()->error('Scheduled session cleanup threw an exception.', [
                'message' => $throwable->getMessage(),
                'trace' => $throwable->getTraceAsString(),
                'cutoffTimestamp' => $cutoffTimestamp,
                'retentionSeconds' => $retentionSeconds,
            ]);
            $success = false;
        }

        if (!$success) {
            $this->configuration->getLogger()->warning('Scheduled session cleanup failed.', [
                'cutoffTimestamp' => $cutoffTimestamp,
                'retentionSeconds' => $retentionSeconds,
            ]);
        }

        return [
            'success' => $success,
            'cutoffTimestamp' => $cutoffTimestamp,
            'retentionSeconds' => $retentionSeconds,
        ];
    }

    /**
     * @return array{success: bool, skipped: bool, elasticsearch: bool|null, opensearch: bool|null}
     */
    public function optimizeSearchIndex(): array
    {
        $elasticsearchResult = null;
        $openSearchResult = null;

        if ($this->configuration->get('search.enableElasticsearch')) {
            try {
                $this->configuration
                    ->getElasticsearch()
                    ->indices()
                    ->forcemerge([
                        'index' => $this->configuration->getElasticsearchConfig()->getIndex(),
                        'max_num_segments' => 1,
                    ]);
                $elasticsearchResult = true;
            } catch (Throwable $throwable) {
                $elasticsearchResult = false;
                $this->configuration->getLogger()->error('Scheduled Elasticsearch optimization failed.', [
                    'message' => $throwable->getMessage(),
                    'trace' => $throwable->getTraceAsString(),
                ]);
            }
        }

        if ($this->configuration->get('search.enableOpenSearch')) {
            try {
                $this->configuration
                    ->getOpenSearch()
                    ->indices()
                    ->forcemerge([
                        'index' => $this->configuration->getOpenSearchConfig()->getIndex(),
                        'max_num_segments' => 1,
                    ]);
                $openSearchResult = true;
            } catch (Throwable $throwable) {
                $openSearchResult = false;
                $this->configuration->getLogger()->error('Scheduled OpenSearch optimization failed.', [
                    'message' => $throwable->getMessage(),
                    'trace' => $throwable->getTraceAsString(),
                ]);
            }
        }

        $skipped = $elasticsearchResult === null && $openSearchResult === null;
        $success = !$skipped && $elasticsearchResult !== false && $openSearchResult !== false;

        return [
            'success' => $success,
            'skipped' => $skipped,
            'elasticsearch' => $elasticsearchResult,
            'opensearch' => $openSearchResult,
        ];
    }

    /**
     * @return array{success: bool, generatedAt: int, totalFaqs: int|null, totalSessions: int|null, error: string|null}
     */
    public function aggregateStatistics(): array
    {
        try {
            return [
                'success' => true,
                'generatedAt' => time(),
                'totalFaqs' => $this->statistics->totalFaqs(),
                'totalSessions' => $this->adminSession->getNumberOfSessions(),
                'error' => null,
            ];
        } catch (Throwable $throwable) {
            $this->configuration->getLogger()->error('Scheduled statistics aggregation failed.', [
                'message' => $throwable->getMessage(),
                'trace' => $throwable->getTraceAsString(),
            ]);

            return [
                'success' => false,
                'generatedAt' => time(),
                'totalFaqs' => null,
                'totalSessions' => null,
                'error' => $throwable->getMessage(),
            ];
        }
    }

    /**
     * Creates a data backup and stores it in the backup directory, so it can be restored later.
     *
     * @return array{success: bool, fileName: string|null, filePath: string|null}
     */
    public function createBackup(): array
    {
        try {
            $backupResult = $this->backup->export(BackupType::BACKUP_TYPE_DATA);
            $filePath = $this->writeBackupFile($backupResult->fileName, $backupResult->content);

            return [
                'success' => true,
                'fileName' => $backupResult->fileName,
                'filePath' => $filePath,
            ];
        } catch (Throwable $throwable) {
            $this->configuration->getLogger()->error('Scheduled backup creation failed.', [
                'message' => $throwable->getMessage(),
                'trace' => $throwable->getTraceAsString(),
            ]);

            return [
                'success' => false,
                'fileName' => null,
                'filePath' => null,
            ];
        }
    }

    /**
     * Backups contain password hashes, so the file is only readable by the owner.
     */
    private function writeBackupFile(string $fileName, string $content): string
    {
        $directory = $this->backupDirectory ?? PMF_CONTENT_DIR . '/core/data/backups';
        $filePath = $directory . '/' . basename($fileName);

        $filesystem = new Filesystem();
        $filesystem->mkdir($directory, mode: 0o700);
        $filesystem->dumpFile($filePath, $content);
        $filesystem->chmod($filePath, mode: 0o600);

        return $filePath;
    }
}
