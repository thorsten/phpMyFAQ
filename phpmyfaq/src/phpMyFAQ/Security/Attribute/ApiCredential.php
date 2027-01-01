<?php

/**
 * Attribute requiring an API token or a scoped API credential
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
use phpMyFAQ\Enums\ApiKeyScope;

/**
 * The request has to carry the installation-wide "x-pmf-token" header, or a bearer API key or
 * OAuth2 access token with the scope. With a bearer credential the request runs as its owner.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class ApiCredential implements CredentialAttribute
{
    public function __construct(
        public ApiKeyScope $scope,
    ) {
    }
}
