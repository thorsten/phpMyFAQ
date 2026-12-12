<?php

/**
 * What became of a delegated operation: done, refused or failed.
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
 * @since     2026-12-12
 */

declare(strict_types=1);

namespace phpMyFAQ\Security\Delegation;

use LogicException;

/**
 * What became of an operation: it was carried out, it was refused before any write, or a write
 * did not succeed.
 */
final readonly class DelegationOutcome
{
    private function __construct(
        private ?DelegationVerdict $refusedBy,
        private bool $failed,
    ) {
    }

    public static function done(): self
    {
        return new self(null, false);
    }

    public static function refused(DelegationVerdict $verdict): self
    {
        if ($verdict->isAllowed()) {
            throw new LogicException('An allowed verdict cannot refuse an operation.');
        }

        return new self($verdict, false);
    }

    public static function failed(): self
    {
        return new self(null, true);
    }

    public function isDone(): bool
    {
        return $this->refusedBy === null && !$this->failed;
    }

    public function isRefused(): bool
    {
        return $this->refusedBy !== null;
    }

    public function isFailed(): bool
    {
        return $this->failed;
    }

    /**
     * @throws LogicException if the operation was not refused
     */
    public function verdict(): DelegationVerdict
    {
        return $this->refusedBy ?? throw new LogicException('The operation was not refused.');
    }
}
