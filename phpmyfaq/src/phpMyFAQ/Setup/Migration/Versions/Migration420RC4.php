<?php

/**
 * Migration for phpMyFAQ 4.2.0-RC.4: random secret for the login pseudonyms in log entries.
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
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Setup\Migration\Versions;

use phpMyFAQ\Setup\Migration\AbstractMigration;
use phpMyFAQ\Setup\Migration\Operations\OperationRecorder;

/**
 * The log entries about failed OpenID Connect and Keycloak logins name the login by a pseudonym.
 * It was keyed with security.salt, which older installers derived from the public reference URL,
 * so a reader of the log could match the pseudonym against candidate logins. It is now keyed
 * with a random secret of its own.
 */
readonly class Migration420RC4 extends AbstractMigration
{
    public function getVersion(): string
    {
        return '4.2.0-RC.4';
    }

    public function getDependencies(): array
    {
        return ['4.2.0-RC.3'];
    }

    public function getDescription(): string
    {
        return 'Add the random security.loginPseudonymSecret configuration';
    }

    /**
     * Configuration::add() skips keys that already exist, so a secret created on first use by
     * LoginPseudonym before the update ran is kept.
     */
    public function up(OperationRecorder $recorder): void
    {
        $recorder->addConfig('security.loginPseudonymSecret', bin2hex(random_bytes(32)));
    }
}
