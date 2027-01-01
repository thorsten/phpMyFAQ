<?php

/**
 * Attribute requiring at least one listed permission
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
 * @since     2026-12-11
 */

declare(strict_types=1);

namespace phpMyFAQ\Security\Attribute;

use Attribute;
use InvalidArgumentException;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Plugin\PluginPermission;
use phpMyFAQ\Security\AccessMode;

/**
 * The route needs a logged-in user who holds at least one of the listed rights.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class IsGrantedAny implements AccessAttribute
{
    /** @var list<PermissionType|PluginPermission> */
    private array $rights;

    /**
     * @throws InvalidArgumentException if no right is given
     */
    public function __construct(PermissionType|PluginPermission ...$rights)
    {
        if ($rights === []) {
            throw new InvalidArgumentException(
                '#[IsGrantedAny] needs at least one right; declare a login-only route with #[Authenticated].',
            );
        }

        $this->rights = array_values($rights);
    }

    public function mode(): AccessMode
    {
        return AccessMode::AnyOf;
    }

    public function rights(): array
    {
        return $this->rights;
    }
}
