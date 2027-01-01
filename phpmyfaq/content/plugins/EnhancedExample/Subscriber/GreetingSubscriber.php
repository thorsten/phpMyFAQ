<?php

/**
 * Renders the greeting for the template extension point "enhanced.greeting".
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

namespace phpMyFAQ\Plugin\EnhancedExample\Subscriber;

use phpMyFAQ\Plugin\PluginEvent;
use phpMyFAQ\Plugin\TemplateExtensionSubscriber;
use phpMyFAQ\Translation;

/**
 * "enhanced.greeting" is a point of this plugin, not of phpMyFAQ: a site owner adds
 *
 *     {{ phpMyFAQPlugin('enhanced.greeting', 'John Doe') | raw }}
 *
 * to a Twig template. The points phpMyFAQ triggers itself are the cases of
 * \phpMyFAQ\Plugin\TemplateExtensionPoint.
 */
final readonly class GreetingSubscriber implements TemplateExtensionSubscriber
{
    public static function getSubscribedEvents(): array
    {
        return ['enhanced.greeting' => 'onGreeting'];
    }

    public function onGreeting(PluginEvent $event): void
    {
        $data = $event->getData();
        if (!is_scalar($data)) {
            return;
        }

        // The output of a listener is printed raw: escape everything, the translations included
        $event->setOutput(sprintf(
            '<div class="pmf-plugin-enhanced-greeting"><h3>%s, %s!</h3><p>%s</p></div>',
            self::escape(Translation::getString('plugin.enhanced-example.greeting')),
            self::escape((string) $data),
            self::escape(Translation::getString('plugin.enhanced-example.welcomeMessage')),
        ));
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
