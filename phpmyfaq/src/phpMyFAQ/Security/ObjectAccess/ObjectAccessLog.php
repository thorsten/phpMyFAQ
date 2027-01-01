<?php

/**
 * Log of the object actions one request asked a decision for.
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

namespace phpMyFAQ\Security\ObjectAccess;

/**
 * The object actions one request asked a decision for.
 */
final class ObjectAccessLog
{
    /** @var list<ObjectAction> */
    private array $asked = [];

    public function record(ObjectAction $action): void
    {
        if (!$this->hasAsked($action)) {
            $this->asked[] = $action;
        }
    }

    public function hasAsked(ObjectAction $action): bool
    {
        return in_array($action, $this->asked, strict: true);
    }

    /**
     * @return list<ObjectAction>
     */
    public function asked(): array
    {
        return $this->asked;
    }
}
