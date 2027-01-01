<?php

/**
 * The verdict of the delegation rule: allowed, or refused with a reason.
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

final readonly class DelegationVerdict
{
    private function __construct(
        private ?Refusal $refusal,
        private ?int $rightId,
    ) {
    }

    public static function allowed(): self
    {
        return new self(null, null);
    }

    public static function refused(Refusal $refusal, ?int $rightId = null): self
    {
        return new self($refusal, $rightId);
    }

    public function isAllowed(): bool
    {
        return $this->refusal === null;
    }

    /**
     * @throws LogicException if the verdict is "allowed"
     */
    public function refusal(): Refusal
    {
        return $this->refusal ?? throw new LogicException('An allowed delegation has no refusal.');
    }

    /** The right the refusal is about, where it is about a single one. */
    public function rightId(): ?int
    {
        return $this->rightId;
    }
}
