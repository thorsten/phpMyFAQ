<?php

/**
 * Marks a subscriber of template extension points.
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

use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Marks a subscriber that listens to template extension points. Its listeners receive a
 * PluginEvent and add output with PluginEvent::setOutput(). It listens to a TemplateExtensionPoint
 * value or to a point of its own, whose name does not start with "template."; a site owner places
 * such a point with {{ phpMyFAQPlugin('name', data) }}. A subscriber without this marker listens to
 * domain events.
 */
interface TemplateExtensionSubscriber extends EventSubscriberInterface {}
