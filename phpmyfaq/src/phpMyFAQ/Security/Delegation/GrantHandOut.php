<?php

/**
 * The grant a right is handed out in, or the refusal to hand it out.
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
use phpMyFAQ\Permission\RightGrant;

/**
 * The answer to "may the acting user pass this right on as one grant, and in which grant?",
 * judged from one read of the acting user's scope. An allowed hand-out carries its grant, a
 * refused one carries the verdict that says why.
 */
final readonly class GrantHandOut
{
    private function __construct(
        private DelegationVerdict $verdict,
        private ?RightGrant $grant,
    ) {
    }

    public static function allowed(RightGrant $grant): self
    {
        return new self(DelegationVerdict::allowed(), $grant);
    }

    public static function refused(Refusal $refusal, int $rightId): self
    {
        return new self(DelegationVerdict::refused($refusal, $rightId), null);
    }

    public function isAllowed(): bool
    {
        return $this->verdict->isAllowed();
    }

    public function verdict(): DelegationVerdict
    {
        return $this->verdict;
    }

    /**
     * @throws LogicException if the hand-out was refused
     */
    public function grant(): RightGrant
    {
        return $this->grant ?? throw new LogicException('A refused hand-out has no grant.');
    }
}
