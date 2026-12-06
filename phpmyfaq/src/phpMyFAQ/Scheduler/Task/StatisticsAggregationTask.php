<?php

/**
 * Scheduled task: aggregate statistics.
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

namespace phpMyFAQ\Scheduler\Task;

use Closure;
use phpMyFAQ\Administration\Session as AdminSession;
use phpMyFAQ\Configuration;
use phpMyFAQ\Faq\Statistics;
use phpMyFAQ\Scheduler\ScheduledTaskInterface;
use phpMyFAQ\Scheduler\TaskResult;
use phpMyFAQ\Translation;
use Throwable;

final class StatisticsAggregationTask implements ScheduledTaskInterface
{
    /**
     * @param Closure(): Statistics $statistics resolved when the task runs, because Statistics reads the
     *                                          translations in its constructor and the task is built
     *                                          before a request language exists
     */
    public function __construct(
        private readonly Configuration $configuration,
        private readonly AdminSession $adminSession,
        private readonly Closure $statistics,
    ) {
    }

    public function getName(): string
    {
        return 'statistics_aggregation';
    }

    public function getIntervalSeconds(): int
    {
        return 3600;
    }

    public function run(): TaskResult
    {
        try {
            $this->ensureTranslations();
            $statistics = ($this->statistics)();

            return new TaskResult(true, [
                'success' => true,
                'generatedAt' => time(),
                'totalFaqs' => $statistics->totalFaqs(),
                'totalSessions' => $this->adminSession->getNumberOfSessions(),
                'error' => null,
            ]);
        } catch (Throwable $throwable) {
            $this->configuration->getLogger()->error('Scheduled statistics aggregation failed.', [
                'message' => $throwable->getMessage(),
                'trace' => $throwable->getTraceAsString(),
            ]);

            return new TaskResult(false, [
                'success' => false,
                'generatedAt' => time(),
                'totalFaqs' => null,
                'totalSessions' => null,
                'error' => $throwable->getMessage(),
            ]);
        }
    }

    /**
     * Command line and web cron runs have no request language; fall back to the default one.
     * A language set by the request is left alone.
     */
    private function ensureTranslations(): void
    {
        $translation = Translation::getInstance();
        if ($translation->getCurrentLanguage() !== '') {
            return;
        }

        $translation
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage(defaultLanguage: 'en')
            ->setCurrentLanguage(currentLanguage: 'en');
    }
}
