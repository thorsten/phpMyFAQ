<?php

/**
 * The outcome of a plugin lifecycle transition.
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

final readonly class LifecycleOutcome
{
    private function __construct(
        private ?Refusal $refusal,
    ) {
    }

    public static function done(): self
    {
        return new self(null);
    }

    public static function refused(LifecycleStep $step, string $detail): self
    {
        return new self(new Refusal($step, $detail));
    }

    public function succeeded(): bool
    {
        return !$this->refusal instanceof Refusal;
    }

    public function refusal(): ?Refusal
    {
        return $this->refusal;
    }
}
