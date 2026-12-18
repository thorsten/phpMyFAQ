<?php

/**
 * Twig extension to trigger plugin events.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ\Template
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2024-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2024-04-26
 */

declare(strict_types=1);

namespace phpMyFAQ\Twig\Extensions;

use phpMyFAQ\Configuration;
use Throwable;
use Twig\Attribute\AsTwigFunction;
use Twig\Extension\AbstractExtension;

class PluginTwigExtension extends AbstractExtension
{
    /**
     * Renders a template extension point; the name is one of TemplateExtensionPoint or a point an
     * active plugin defined, and is set by the template, never by a request. The result is printed
     * unescaped by the templates: only the output of active, verified plugins reaches it. Any other
     * name, and any failure, renders nothing.
     */
    #[AsTwigFunction(name: 'phpMyFAQPlugin')]
    public static function triggerPluginEvent(string $eventName, mixed $data = null): string
    {
        try {
            $pluginManager = Configuration::getConfigurationInstance()->getPluginManager();
            if (!$pluginManager->definesTemplatePoint($eventName)) {
                return '';
            }

            return $pluginManager->triggerEvent($eventName, $data);
        } catch (Throwable) {
            return '';
        }
    }
}
