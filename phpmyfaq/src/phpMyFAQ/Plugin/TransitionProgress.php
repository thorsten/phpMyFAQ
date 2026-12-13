<?php

/**
 * What a plugin lifecycle transition has stored so far.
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
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

/**
 * Lets the lifecycle manager say, when plugin code throws late (for example from a destructor),
 * that the transition had already been stored.
 */
final class TransitionProgress
{
    private ?string $stored = null;

    public function stored(string $what): void
    {
        $this->stored = $what;
    }

    public function whatWasStored(): ?string
    {
        return $this->stored;
    }
}
