<?php

/**
 * Thrown when code of another version of a plugin is already loaded in this PHP process.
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

/**
 * The plugin itself is not broken: the process has to be restarted (a FrankenPHP worker), or the
 * next request of PHP-FPM or CGI loads it. A per-request loader must not count it as a failure.
 */
final class StalePluginCode extends PluginException {}
