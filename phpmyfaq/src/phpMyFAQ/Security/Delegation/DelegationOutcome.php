<?php

/**
 * What became of a delegated operation: done, refused, or failed before or while writing.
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
 * @since     2026-12-12
 */

declare(strict_types=1);

namespace phpMyFAQ\Security\Delegation;

use LogicException;

/**
 * What became of an operation: it was carried out, it was refused before any write, it failed
 * before its first write, or a write did not succeed. Only a refusal carries a verdict.
 */
final readonly class DelegationOutcome
{
    private function __construct(
        private OutcomeKind $kind,
        private ?DelegationVerdict $refusedBy = null,
    ) {
    }

    public static function done(): self
    {
        return new self(OutcomeKind::Done);
    }

    public static function refused(DelegationVerdict $verdict): self
    {
        if ($verdict->isAllowed()) {
            throw new LogicException('An allowed verdict cannot refuse an operation.');
        }

        return new self(OutcomeKind::Refused, $verdict);
    }

    /**
     * A write did not succeed. What was written before it stays written, so the operation may
     * have changed something.
     */
    public static function failed(): self
    {
        return new self(OutcomeKind::FailedWhileWriting);
    }

    /**
     * The operation failed before its first write, for instance because what it has to judge
     * could not be read: nothing was written.
     */
    public static function failedBeforeWriting(): self
    {
        return new self(OutcomeKind::FailedBeforeWriting);
    }

    public function isDone(): bool
    {
        return $this->kind === OutcomeKind::Done;
    }

    public function isRefused(): bool
    {
        return $this->kind === OutcomeKind::Refused;
    }

    public function isFailed(): bool
    {
        return $this->kind === OutcomeKind::FailedBeforeWriting || $this->kind === OutcomeKind::FailedWhileWriting;
    }

    /**
     * Whether the operation may have changed something: it was carried out, or a write did not
     * succeed after others may have. A refusal and a failure before the first write wrote nothing.
     */
    public function mayHaveWritten(): bool
    {
        return $this->kind === OutcomeKind::Done || $this->kind === OutcomeKind::FailedWhileWriting;
    }

    /**
     * @throws LogicException if the operation was not refused
     */
    public function verdict(): DelegationVerdict
    {
        return $this->refusedBy ?? throw new LogicException('The operation was not refused.');
    }
}
