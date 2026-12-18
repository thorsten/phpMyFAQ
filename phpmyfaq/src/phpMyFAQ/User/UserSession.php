<?php

/**
 * The user cookie class.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2007-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2007-03-31
 */

declare(strict_types=1);

namespace phpMyFAQ\User;

use Closure;
use phpMyFAQ\Configuration;
use Symfony\Component\HttpFoundation\Request;

/**
 * Sets the cookies of a user, e.g. the "remember me" cookie. Visitors are not tracked:
 * visits are only counted per day, see phpMyFAQ\Visits\DailyVisits.
 *
 * @package phpMyFAQ
 */
class UserSession
{
    /** @var string Name of the "remember me" cookie */
    final public const string COOKIE_NAME_REMEMBER_ME = 'pmf-remember-me';

    public function __construct(
        private readonly Configuration $configuration,
        private readonly ?Request $request = null,
        private readonly ?Closure $cookieSetter = null,
    ) {
    }

    /**
     * Stores a value in a persistent cookie expiring
     * 3600 seconds after the page request.
     *
     * @param string          $name Cookie name
     * @param int|string|null $sessionId Cookie value
     * @param int             $timeout Cookie timeout
     */
    public function setCookie(string $name, int|string|null $sessionId, int $timeout = 3600, bool $strict = true): void
    {
        $request = $this->getRequest();

        $options = [
            'expires' => (int) $request->server->get('REQUEST_TIME') + $timeout,
            'path' => dirname((string) $request->server->get('SCRIPT_NAME')),
            'domain' => parse_url($this->configuration->getDefaultUrl(), PHP_URL_HOST),
            'secure' => $request->isSecure(),
            'httponly' => true,
            'samesite' => $strict ? 'strict' : '',
        ];

        if ($this->cookieSetter instanceof Closure) {
            ($this->cookieSetter)($name, (string) $sessionId, $options);
            return;
        }

        setcookie($name, (string) $sessionId, $options);
    }

    private function getRequest(): Request
    {
        return $this->request ?? Request::createFromGlobals();
    }
}
