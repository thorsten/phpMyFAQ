<?php

/**
 * The kinds of what became of a delegated operation.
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

namespace phpMyFAQ\Security\Delegation;

/**
 * What became of an operation. A failure is told apart by whether anything may have been written.
 */
enum OutcomeKind
{
    /** The operation was carried out. */
    case Done;

    /** The rule refused the operation before any write. */
    case Refused;

    /** The operation failed before its first write: nothing was written. */
    case FailedBeforeWriting;

    /** A write did not succeed: what was written before it stays written. */
    case FailedWhileWriting;
}
