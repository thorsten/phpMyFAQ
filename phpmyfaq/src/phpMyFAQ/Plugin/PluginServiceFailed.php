<?php

/**
 * A plugin service that could not be provided.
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

namespace phpMyFAQ\Plugin;

use Psr\Container\ContainerExceptionInterface;

/**
 * What PluginServices throws when a service cannot be built, so that a caller can catch it as a
 * PSR-11 container exception or as a PluginException.
 */
final class PluginServiceFailed extends PluginException implements ContainerExceptionInterface {}
