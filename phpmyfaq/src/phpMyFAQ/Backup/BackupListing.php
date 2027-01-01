<?php

/**
 * The backup sets of a backup storage: those that can be listed and those that cannot.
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
 * @since     2026-12-11
 */

declare(strict_types=1);

namespace phpMyFAQ\Backup;

final readonly class BackupListing
{
    /**
     * @param list<BackupManifest> $manifests newest first
     * @param array<string, string> $skipped backup id => why its manifest could not be read
     */
    public function __construct(
        public array $manifests,
        public array $skipped,
    ) {
    }
}
