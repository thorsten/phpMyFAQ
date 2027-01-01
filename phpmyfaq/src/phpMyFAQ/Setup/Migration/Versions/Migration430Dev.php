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
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-06
 */

declare(strict_types=1);

namespace phpMyFAQ\Setup\Migration\Versions;

use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Setup\Migration\AbstractMigration;
use phpMyFAQ\Setup\Migration\Operations\OperationRecorder;
use phpMyFAQ\Setup\Migration\QueryBuilder\Dialect\PostgresDialect;

/* @mago-expect lint:kan-defect - one migration step per schema change of the 4.3 development cycle */
/* @mago-expect lint:too-many-methods - one method per migration step */
readonly class Migration430Dev extends AbstractMigration
{
    /**
     * SHA-256 of every version of ReadingTimePluginConfiguration.php that a release shipped: 4.1.0-RC, and
     * 4.1.0-RC.2 up to 4.2. Plugin API v2 dropped the file.
     */
    private const array READING_TIME_CONFIGURATION_HASHES = [
        '13b2de5ce290f9a1b31e795a1505a88a9a1799353ce402a7394bb9b003c282ba',
        'e1ee2548d5e0951e8e99a6d3ee1136bcfbb00534289e87b1bb94e45444be9d27',
    ];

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
        return 'Job queue failure, priority and scheduler tracking; remember-me token rotation columns; content gap analytics schema; daily visit counter replacing the per-session visitor tracking; FAQ templates; plugin registry; news merged into custom pages';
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
        $this->upgradeContentGaps($recorder);
        $this->replaceSessionTracking($recorder);
        $this->addFaqTemplates($recorder);
        $this->addPluginRegistry($recorder);
        $this->addPluginRights($recorder);
        $this->removeObsoletePluginFiles($recorder);
        $this->mergeNewsIntoPages($recorder);
        $this->deleteOrphanNewsComments($recorder);
        $this->addWidgetConfiguration($recorder);
        $this->removeNewsModule($recorder);
    }

    /**
     * News become pages of the type "news" (#4911). This step only adds and copies: the news rights and
     * the faqnews table are removed by removeNewsModule(). Every part is guarded, so the migration stays safe
     * to re-run, and the news rights are named as strings because the enum case is removed with the module.
     */
    private function mergeNewsIntoPages(OperationRecorder $recorder): void
    {
        foreach ([
            'page_type' => $this->varcharType(10) . " NOT NULL DEFAULT 'page'",
            'published' => $this->timestampType(withDefault: false) . ' NULL',
            'expires' => $this->timestampType(withDefault: false) . ' NULL',
            'link' => $this->varcharType(255) . ' NULL',
            'link_title' => $this->varcharType(255) . ' NULL',
            'link_target' => $this->varcharType(255) . ' NULL',
            'allow_comments' => ($this->isPostgreSql() ? 'SMALLINT' : $this->booleanType()) . ' NOT NULL DEFAULT 0',
            'legacy_news_id' => $this->integerType() . ' NULL',
        ] as $column => $type) {
            if ($this->columnExists('faqcustompages', $column)) {
                continue;
            }

            $recorder->addSql(
                $this->addColumn('faqcustompages', $column, $type),
                sprintf('Add %s column to faqcustompages', $column),
            );
        }

        if (!$this->hasIndex('faqcustompages', 'idx_custompages_type')) {
            $recorder->addSql(
                $this->createIndex('faqcustompages', 'idx_custompages_type', ['page_type', 'lang']),
                'Add the page type index to faqcustompages',
            );
        }

        if (!$this->tableExists('faqnews', 'id')) {
            return;
        }

        $recorder->convertNewsToPages();

        $this->mirrorNewsRights($recorder);

        $recorder->renameScope('news.read', 'page.read');
        $recorder->renameScope('news.write', 'page.write');
    }

    /**
     * Gives the holders of a news right the matching page right, with the news rights named as strings.
     */
    private function mirrorNewsRights(OperationRecorder $recorder): void
    {
        foreach ([
            PermissionType::PAGE_ADD->value => ['addnews', 'Right to add custom pages'],
            PermissionType::PAGE_EDIT->value => ['editnews', 'Right to edit custom pages'],
            PermissionType::PAGE_DELETE->value => ['delnews', 'Right to delete custom pages'],
        ] as $pageRight => [$newsRight, $description]) {
            $recorder->backfillPermission($pageRight, $description, mirrorFrom: $newsRight);
        }
    }

    /**
     * Comments of type "news" whose news entry was deleted before the update: no code shows or deletes them any more.
     *
     * Recorded after the conversion of mergeNewsIntoPages() and before removeNewsModule(). The update stops at the
     * first operation that fails (MigrationExecutor), so this DELETE only runs once every existing news entry has its
     * comments moved to its page; what it finds then belongs to no news entry. It is checked on its own, so a run
     * after a partial update that already dropped faqnews still removes them.
     */
    private function deleteOrphanNewsComments(OperationRecorder $recorder): void
    {
        if (!$this->tableExists('faqcomments', 'id_comment')) {
            return;
        }

        $db = $this->configuration->getDb();
        $newsComments = $db->query(sprintf(
            "SELECT id_comment FROM %s WHERE type = 'news'",
            $this->table('faqcomments'),
        ));
        if ($db->numRows($newsComments) === 0) {
            return;
        }

        $recorder->addSql(
            sprintf("DELETE FROM %s WHERE type = 'news'", $this->table('faqcomments')),
            'Delete the comments of news entries that were deleted before the update',
        );
    }

    /**
     * Runs after mergeNewsIntoPages(): the operations are executed in the order they are recorded and the
     * update stops at the first operation that fails (MigrationExecutor), so the news data is only removed
     * once it has been copied. Assignments go first, the rights next and the table last, so every partial
     * state is one the next run completes. News rights that are left without the news table (the table was
     * dropped by hand) are removed too, but only after the page rights were granted to their holders.
     */
    private function removeNewsModule(OperationRecorder $recorder): void
    {
        $rightIds = $this->newsRightIds();
        $newsTableExists = $this->tableExists('faqnews', 'id');

        if ($rightIds !== []) {
            if (!$newsTableExists) {
                // mergeNewsIntoPages() grants the page rights only while the news table exists
                $this->mirrorNewsRights($recorder);
            }

            foreach ($rightIds as $right => $rightId) {
                foreach ([
                    'faquser_right',
                    'faqgroup_right',
                    'faquser_right_language',
                    'faqgroup_right_language',
                    'faqgroup_right_category',
                ] as $assignments) {
                    if (!$this->tableExists($assignments, 'right_id')) {
                        continue;
                    }

                    $recorder->addSql(
                        sprintf('DELETE FROM %s WHERE right_id = %d', $this->table($assignments), $rightId),
                        sprintf('Remove the assignments of the right %s from %s', $right, $assignments),
                    );
                }

                $recorder->addSql(
                    sprintf('DELETE FROM %s WHERE right_id = %d', $this->table('faqright'), $rightId),
                    sprintf('Remove the right %s', $right),
                );
            }
        }

        if ($newsTableExists) {
            $recorder->addSql($this->dropTable('faqnews'), 'Drop faqnews');
        }

        // Checked on its own, so a run that stopped after the drop of faqnews still removes it
        if ($this->tableExists('faqcategory_news', 'category_id')) {
            $recorder->addSql($this->dropTable('faqcategory_news'), 'Drop faqcategory_news');
        }
    }

    /**
     * @return array<string, int> the ids of the news rights that exist, keyed by name
     */
    private function newsRightIds(): array
    {
        if (!$this->tableExists('faqright', 'right_id')) {
            return [];
        }

        $db = $this->configuration->getDb();
        $rightIds = [];
        foreach (['addnews', 'editnews', 'delnews', 'view_news'] as $right) {
            $row = $db->fetchObject($db->query(sprintf(
                "SELECT right_id FROM %s WHERE name = '%s'",
                $this->table('faqright'),
                $right,
            )));
            if ($row instanceof \stdClass && property_exists($row, 'right_id')) {
                $rightIds[$right] = (int) $row->right_id;
            }
        }

        return $rightIds;
    }

    /**
     * The rights to manage plugins. A holder can run the code of every plugin in content/plugins, so
     * the update gives them to the user with the id 1 only while that account is still called "admin";
     * a super admin holds every right anyway and grants them to others on purpose.
     */
    private function addPluginRights(OperationRecorder $recorder): void
    {
        foreach ([
            PermissionType::PLUGIN_INSTALL->value => 'Right to install and update plugins',
            PermissionType::PLUGIN_ACTIVATE->value => 'Right to activate and deactivate plugins',
            PermissionType::PLUGIN_UNINSTALL->value => 'Right to uninstall plugins',
            PermissionType::PLUGIN_SETTINGS->value => 'Right to change the settings of plugins',
        ] as $name => $description) {
            $recorder->grantPermission($name, $description, userId: 1, requiredLogin: 'admin');
        }
    }

    /**
     * The integrity check refuses a plugin directory with a file plugin.json does not list, and the updater
     * removes no file: the API v1 file of the bundled ReadingTime goes here, but only when it is unchanged.
     */
    private function removeObsoletePluginFiles(OperationRecorder $recorder): void
    {
        if (!defined('PMF_CONTENT_DIR')) {
            return;
        }

        $recorder->deleteObsoletePluginFile(
            PMF_CONTENT_DIR . '/plugins',
            'ReadingTime',
            'ReadingTimePluginConfiguration.php',
            self::READING_TIME_CONFIGURATION_HASHES,
        );
    }

    /**
     * FAQ templates: the table and the rights to manage them. Granting a right that exists is a no-op.
     */
    private function addFaqTemplates(OperationRecorder $recorder): void
    {
        if (!$this->tableExists('faqtemplates', 'id')) {
            $recorder->addSql($this->createFaqTemplatesTable(), 'Create faqtemplates');
        }

        $recorder->grantPermission(PermissionType::FAQ_TEMPLATE_ADD->value, 'Right to add FAQ templates');
        $recorder->grantPermission(PermissionType::FAQ_TEMPLATE_EDIT->value, 'Right to edit FAQ templates');
        $recorder->grantPermission(PermissionType::FAQ_TEMPLATE_DELETE->value, 'Right to delete FAQ templates');
    }

    /**
     * On MySQL and MariaDB the table is created like the installer creates it: a TEXT column would cut a
     * template at 64 KB, and the default character set of an old database may not store every character.
     */
    private function createFaqTemplatesTable(): string
    {
        return sprintf(
            'CREATE TABLE %s (id %s NOT NULL, name %s NOT NULL, content %s NOT NULL, PRIMARY KEY (id))%s',
            $this->table('faqtemplates'),
            $this->integerType(),
            $this->varcharType(255),
            $this->isMySql() ? 'LONGTEXT' : $this->textType(),
            $this->isMySql() ? ' DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB' : '',
        );
    }

    /**
     * The registry of installed plugins and their state (plugin API v2).
     */
    private function addPluginRegistry(OperationRecorder $recorder): void
    {
        if ($this->tableExists('faqplugins', 'name')) {
            return;
        }

        $recorder->addSql($this->createPluginsTable(), 'Create faqplugins');
    }

    private function createPluginsTable(): string
    {
        return sprintf(
            'CREATE TABLE %s (name %s NOT NULL, version %s NOT NULL, state %s NOT NULL, installed_at %s NOT NULL, updated_at %s NOT NULL, deactivation_reason %s NULL, manifest_hash %s NOT NULL, load_failures %s NOT NULL DEFAULT 0, PRIMARY KEY (name))%s',
            $this->table('faqplugins'),
            $this->varcharType(64),
            $this->varcharType(32),
            $this->varcharType(20),
            $this->varcharType(25),
            $this->varcharType(25),
            $this->varcharType(255),
            $this->varcharType(64),
            $this->integerType(),
            $this->isMySql() ? ' DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB' : '',
        );
    }

    /**
     * Visitors are no longer tracked per session. The sessions recorded so far survive only as the number
     * of visits per day; the session table, the tracking files and the tracking setting are removed.
     */
    private function replaceSessionTracking(OperationRecorder $recorder): void
    {
        $countedDays = [];
        if ($this->tableExists('faqvisitsdaily', 'day')) {
            $countedDays = $this->countedDays();
        }

        if (!$this->tableExists('faqvisitsdaily', 'day')) {
            $recorder->addSql(
                sprintf(
                    'CREATE TABLE %s (day %s NOT NULL, visits %s NOT NULL, PRIMARY KEY (day))',
                    $this->table('faqvisitsdaily'),
                    $this->varcharType(10),
                    $this->integerType(),
                ),
                'Create faqvisitsdaily',
            );
        }

        if ($this->tableExists('faqsessions', 'sid')) {
            foreach ($this->sessionsPerDay() as $day => $visits) {
                // A day that is already counted comes from a run that stopped before the table was dropped
                if (in_array($day, $countedDays, strict: true)) {
                    continue;
                }

                $recorder->addSql(
                    sprintf(
                        "INSERT INTO %s (day, visits) VALUES ('%s', %d)",
                        $this->table('faqvisitsdaily'),
                        $day,
                        $visits,
                    ),
                    sprintf('Keep the number of visits of %s', $day),
                );
            }

            $recorder->addSql($this->dropTable('faqsessions'), 'Drop faqsessions');
        }

        if ($this->getConfig('main.enableUserTracking') !== null) {
            $recorder->deleteConfig('main.enableUserTracking');
        }

        foreach ($this->trackingDirectories() as $trackingDirectory) {
            // The files are named "tracking" plus the day as DDMMYYYY
            $trackingFiles = $trackingDirectory . '/tracking' . str_repeat('[0-9]', times: 8);
            if (glob($trackingFiles) === [] || glob($trackingFiles) === false) {
                continue;
            }

            $recorder->deleteFiles($trackingFiles);
        }
    }

    /**
     * Returns the number of sessions per day. The day is cut with today's UTC offset of the server, so
     * sessions within an hour of midnight can land on the neighbouring day across a DST change.
     *
     * @return array<string, int> sessions keyed by the day as "Y-m-d"
     */
    private function sessionsPerDay(): array
    {
        $localTime = sprintf('(time + %d)', (int) date(format: 'Z'));
        // Integer division; MySQL and MariaDB divide integers into a decimal
        $dayNumber = $this->isMySql() ? sprintf('FLOOR(%s / 86400)', $localTime) : sprintf('%s / 86400', $localTime);

        $db = $this->configuration->getDb();
        $result = $db->query(sprintf(
            'SELECT %1$s AS day_number, COUNT(*) AS visits FROM %2$s GROUP BY %1$s ORDER BY %1$s',
            $dayNumber,
            $this->table('faqsessions'),
        ));

        $sessionsPerDay = [];
        foreach ($db->fetchAll($result) ?? [] as $row) {
            $sessionsPerDay[gmdate(format: 'Y-m-d', timestamp: (int) $row->day_number * 86_400)] = (int) $row->visits;
        }

        return $sessionsPerDay;
    }

    /**
     * @return list<string> the days ("Y-m-d") that already have a row in faqvisitsdaily
     */
    private function countedDays(): array
    {
        $db = $this->configuration->getDb();
        $result = $db->query(sprintf('SELECT day FROM %s', $this->table('faqvisitsdaily')));

        $days = [];
        foreach ($db->fetchAll($result) ?? [] as $row) {
            $days[] = (string) $row->day;
        }

        return $days;
    }

    /**
     * The tracking files were written below the root directory; the admin read them from the content directory.
     *
     * @return list<string>
     */
    private function trackingDirectories(): array
    {
        $directories = [(string) PMF_ROOT_DIR . '/content/core/data'];
        if (defined('PMF_CONTENT_DIR')) {
            $directories[] = PMF_CONTENT_DIR . '/core/data';
        }

        return array_values(array_unique($directories));
    }

    /**
     * MySQL and MariaDB throw on SHOW COLUMNS for a missing table; the other databases return
     * an empty result. Either way the table is missing.
     */
    private function tableExists(string $table, string $column): bool
    {
        try {
            return $this->columnExists($table, $column);
        } catch (\Throwable) {
            return false;
        }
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
            if ($this->schedulerRunTimeIsInteger()) {
                return;
            }

            // Development installations created the table with a TIMESTAMP column. It holds only the
            // last-run bookkeeping, so it is recreated; every task then runs once more.
            $recorder->addSql(
                $this->dropTable('faqscheduler_tasks'),
                'Drop faqscheduler_tasks with a timestamp column',
            );
        }

        $columns = sprintf(
            'name %s NOT NULL, last_run_at %s NULL, last_status %s NULL, PRIMARY KEY (name)',
            $this->varcharType(100),
            $this->integerType(),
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

    /**
     * last_run_at holds the Unix time; an earlier development layout used a TIMESTAMP column.
     */
    private function schedulerRunTimeIsInteger(): bool
    {
        $tableName = $this->table('faqscheduler_tasks');

        $query = match (true) {
            $this->isMySql() => sprintf(
                "SHOW COLUMNS FROM %s WHERE Field = 'last_run_at' AND Type LIKE '%%int%%'",
                $tableName,
            ),
            $this->isPostgreSql() => sprintf(
                'SELECT column_name FROM information_schema.columns '
                . "WHERE table_schema = current_schema() AND table_name = '%s' AND column_name = 'last_run_at' "
                . "AND data_type LIKE '%%int%%'",
                PostgresDialect::catalogName($tableName),
            ),
            $this->isSqlite() => sprintf(
                "SELECT name FROM pragma_table_info('%s') WHERE name = 'last_run_at' AND UPPER(type) LIKE '%%INT%%'",
                $tableName,
            ),
            default => sprintf(
                "SELECT name FROM sys.columns WHERE object_id = OBJECT_ID('%s') AND name = 'last_run_at' "
                . "AND TYPE_NAME(system_type_id) LIKE '%%int%%'",
                $tableName,
            ),
        };

        $db = $this->configuration->getDb();

        return $db->numRows($db->query($query)) > 0;
    }

    /**
     * Content gap analytics: the result count and category of a search, and the reasons
     * visitors give for a negative rating.
     */
    private function upgradeContentGaps(OperationRecorder $recorder): void
    {
        if (!$this->columnExists('faqsearches', 'results')) {
            $recorder->addSql(
                $this->addColumn('faqsearches', 'results', $this->integerType() . ' NULL'),
                'Add results column to faqsearches',
            );
        }

        if (!$this->columnExists('faqsearches', 'category_id')) {
            $recorder->addSql(
                $this->addColumn('faqsearches', 'category_id', $this->integerType() . ' NULL'),
                'Add category_id column to faqsearches',
            );
        }

        if (!$this->hasIndex('faqsearches', 'idx_faqsearches_results_date')) {
            $recorder->addSql(
                $this->createIndex('faqsearches', 'idx_faqsearches_results_date', ['results', 'searchdate']),
                'Index zero-result searches',
            );
        }

        if (!$this->ratingFeedbackTableExists()) {
            $columns = sprintf(
                'id %1$s NOT NULL, faq_id %1$s NOT NULL, lang %2$s NOT NULL, reason %3$s NOT NULL, '
                . 'comment %4$s NULL, created %5$s, PRIMARY KEY (id)',
                $this->integerType(),
                $this->varcharType(5),
                $this->varcharType(32),
                $this->textType(),
                $this->timestampType(),
            );
            $recorder->addSql(
                sprintf('CREATE TABLE %s (%s)', $this->table('faqrating_feedback'), $columns),
                'Create faqrating_feedback',
            );
        }

        // Checked on its own: a run that stopped after creating the table still gets the index.
        if (!$this->hasIndex('faqrating_feedback', 'idx_faqrating_feedback_faq')) {
            $recorder->addSql(
                $this->createIndex('faqrating_feedback', 'idx_faqrating_feedback_faq', ['faq_id', 'lang']),
                'Index rating feedback by FAQ',
            );
        }

        if ($this->getConfig('main.contentGapRetentionDays') === null) {
            $recorder->addConfig('main.contentGapRetentionDays', '180');
        }
    }

    /**
     * MySQL and MariaDB throw on SHOW COLUMNS for a missing table; the other databases return
     * an empty result. Either way the table is missing.
     */
    private function ratingFeedbackTableExists(): bool
    {
        try {
            return $this->columnExists('faqrating_feedback', 'id');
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
            'queue.scheduledBackupsToKeep' => '7',
        ];

        foreach ($defaults as $key => $value) {
            if ($this->getConfig($key) !== null) {
                continue;
            }

            $recorder->addConfig($key, $value);
        }
    }

    /**
     * The embeddable widget (#4897) is off until an administrator enables it and names the
     * origins that may embed it.
     */
    private function addWidgetConfiguration(OperationRecorder $recorder): void
    {
        $defaults = [
            'widget.enabled' => 'false',
            'widget.allowedOrigins' => '',
        ];

        foreach ($defaults as $key => $value) {
            if ($this->getConfig($key) !== null) {
                continue;
            }

            $recorder->addConfig($key, $value);
        }
    }
}
