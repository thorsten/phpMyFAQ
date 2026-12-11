<?php

/**
 * Migration allowlist of routed controller methods without an access declaration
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
 * @since     2026-12-11
 */

declare(strict_types=1);

namespace phpMyFAQ\Security;

/**
 * The routed controller methods that existed before access declarations became mandatory and
 * are not migrated yet. Temporary: removed together with its list once the list is empty.
 */
final class UndeclaredRoutes
{
    private const string FILE = __DIR__ . '/undeclared-routes.php';

    /** @var list<string>|null */
    private static ?array $controllerMethods = null;

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        if (self::$controllerMethods !== null) {
            return self::$controllerMethods;
        }

        /** @var list<string> $controllerMethods */
        $controllerMethods = require self::FILE;

        return self::$controllerMethods = array_values($controllerMethods);
    }

    public static function contains(string $controllerMethod): bool
    {
        return in_array($controllerMethod, self::all(), strict: true);
    }
}
