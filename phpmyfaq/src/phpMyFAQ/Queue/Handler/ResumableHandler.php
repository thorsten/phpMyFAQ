<?php

/**
 * Handler contract for jobs that run in chunks.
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

namespace phpMyFAQ\Queue\Handler;

use phpMyFAQ\Queue\JobContext;
use phpMyFAQ\Queue\JobOutcome;
use phpMyFAQ\Queue\Message\QueueMessageInterface;

/**
 * A handler for work that may take longer than one run. It must return before
 * $context->deadline with JobOutcome::continue() and pick up at the cursor next time.
 * Running the same chunk twice must not cause duplicate effects.
 */
interface ResumableHandler
{
    public function handle(QueueMessageInterface $message, JobContext $context): JobOutcome;
}
