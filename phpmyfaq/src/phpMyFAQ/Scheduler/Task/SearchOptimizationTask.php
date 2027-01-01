<?php

/**
 * Scheduled task: optimise the search index.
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

namespace phpMyFAQ\Scheduler\Task;

use phpMyFAQ\Configuration;
use phpMyFAQ\Scheduler\ScheduledTaskInterface;
use phpMyFAQ\Scheduler\TaskResult;
use Throwable;

final readonly class SearchOptimizationTask implements ScheduledTaskInterface
{
    public function __construct(
        private Configuration $configuration,
    ) {
    }

    public function getName(): string
    {
        return 'search_optimization';
    }

    public function getIntervalSeconds(): int
    {
        return 86_400;
    }

    public function run(): TaskResult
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

        return new TaskResult(
            $success,
            [
                'success' => $success,
                'skipped' => $skipped,
                'elasticsearch' => $elasticsearchResult,
                'opensearch' => $openSearchResult,
            ],
            $skipped,
        );
    }
}
