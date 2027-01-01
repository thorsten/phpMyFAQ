<?php

/**
 * Invalid or missing access declaration of a routed controller method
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

namespace phpMyFAQ\Security;

use LogicException;
use Throwable;

/**
 * A routed controller method does not say who may call it, says it twice, or declares it with invalid arguments.
 */
final class InvalidAccessDeclaration extends LogicException
{
    public static function missing(string $controllerMethod): self
    {
        return new self(sprintf(
            '%s declares no access requirement. Add exactly one of #[IsGranted], #[IsGrantedAny], '
            . '#[Authenticated], #[SuperAdmin] or #[PublicAccess] from phpMyFAQ\Security\Attribute to the method or its class.',
            $controllerMethod,
        ));
    }

    /**
     * @param list<string> $attributeNames
     */
    public static function ambiguous(string $controllerMethod, array $attributeNames): self
    {
        return new self(sprintf(
            '%s declares %s together. Keep exactly one access attribute and at most one credential attribute.',
            $controllerMethod,
            implode(', ', $attributeNames),
        ));
    }

    public static function invalid(string $controllerMethod, Throwable $previous): self
    {
        return new self(
            sprintf(
                '%s declares an access attribute with invalid arguments: %s',
                $controllerMethod,
                $previous->getMessage(),
            ),
            previous: $previous,
        );
    }
}
