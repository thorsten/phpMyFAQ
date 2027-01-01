<?php

/**
 * Contract of a controller that acts for the owner of an API credential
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

use phpMyFAQ\Enums\ApiKeyScope;
use phpMyFAQ\User\CurrentUser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

/**
 * A controller whose routes may be declared #[ApiCredential]. The controller takes part
 * because the rest of the request has to run as the owner of the credential.
 */
interface ActsForApiCredentialOwner
{
    /**
     * Verifies the credential of the request and makes its owner the acting user of the
     * controller. With the installation-wide "x-pmf-token" the acting user stays the user of
     * the session.
     *
     * @return CurrentUser the acting user the access requirement is evaluated for
     * @throws UnauthorizedHttpException if the request carries no valid credential with the scope
     */
    public function actAsApiCredentialOwner(Request $request, ApiKeyScope $scope): CurrentUser;
}
