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
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

/**
 * Lets the lifecycle manager say, when plugin code throws late (for example from a destructor),
 * that the transition had already been stored. It also holds the loaded plugin, so that its
 * objects are destroyed only when the manager releases them, after the outcome is known.
 */
final class TransitionProgress
{
    private ?string $stored = null;

    private ?LoadedPlugin $loaded = null;

    public function hold(LoadedPlugin $loaded): void
    {
        $this->loaded = $loaded;
    }

    /**
     * Drops the plugin objects; a destructor of plugin code may throw here.
     */
    public function release(): void
    {
        $loaded = $this->loaded;
        $this->loaded = null;
        // The last reference goes here, so a throwing destructor runs inside the caller's try
        unset($loaded);
    }

    public function stored(string $what): void
    {
        $this->stored = $what;
    }

    public function whatWasStored(): ?string
    {
        return $this->stored;
    }
}
