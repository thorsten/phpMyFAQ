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
        return 'Record the replaced remember-me token, the time of its rotation and the token series';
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
    }
}
