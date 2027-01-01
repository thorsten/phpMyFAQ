<?php

/**
 * Pseudonym that stands in for a login name in log entries.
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

namespace phpMyFAQ\Auth;

use phpMyFAQ\Configuration;
use Random\RandomException;

/**
 * Log entries about failed single sign-on logins name the login by a keyed pseudonym, so a
 * reader of the log can tell entries of the same login apart without learning the login.
 */
final readonly class LoginPseudonym
{
    private const string SECRET_KEY = 'security.loginPseudonymSecret';

    private const string EMPTY_LOGIN = '<empty>';

    private const int LENGTH = 12;

    public function __construct(
        private Configuration $configuration,
    ) {
    }

    /**
     * @throws RandomException
     */
    public function of(string $login): string
    {
        $login = trim($login);
        if ($login === '') {
            return self::EMPTY_LOGIN;
        }

        return 'hmac:' . substr(hash_hmac('sha256', $login, $this->secret()), offset: 0, length: self::LENGTH);
    }

    /**
     * Random per-installation key for the pseudonyms, created on first use.
     *
     * security.salt must not be used here: installations set up before 4.2 carry
     * md5(main.referenceURL) as salt, which anyone can compute from the public URL, and with it
     * the pseudonym of any login. The salt cannot be rotated either, stored password hashes depend on it.
     *
     * @throws RandomException
     */
    private function secret(): string
    {
        $secret = (string) $this->configuration->get(self::SECRET_KEY);
        if ($secret !== '') {
            return $secret;
        }

        // A concurrent request may have stored its secret first; reading the stored value back
        // instead of using the generated one keeps the pseudonym identical across both requests.
        $generated = bin2hex(random_bytes(32));
        $this->configuration->add(self::SECRET_KEY, $generated);
        $stored = (string) $this->configuration->get(self::SECRET_KEY);

        return $stored !== '' ? $stored : $generated;
    }
}
