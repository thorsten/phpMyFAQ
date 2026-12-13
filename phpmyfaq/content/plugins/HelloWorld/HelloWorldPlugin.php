<?php

/**
 * The Hello World plugin: the smallest possible plugin.
 *
 * Add
 *
 *     {{ phpMyFAQPlugin('hello.world', 'World') | raw }}
 *
 * to a Twig template.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2024-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2024-07-10
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin\HelloWorld;

use phpMyFAQ\Plugin\Plugin;
use phpMyFAQ\Plugin\PluginEvent;
use phpMyFAQ\Plugin\PluginRegistrar;
use phpMyFAQ\Plugin\TemplateExtensionSubscriber;

final class HelloWorldPlugin implements Plugin, TemplateExtensionSubscriber
{
    public function register(PluginRegistrar $registrar): void
    {
        $registrar->addSubscriber($this);
    }

    public static function getSubscribedEvents(): array
    {
        return ['hello.world' => 'onContentLoaded'];
    }

    public function onContentLoaded(PluginEvent $event): void
    {
        $data = $event->getData();
        if (!is_scalar($data)) {
            return;
        }

        // The output of a listener is printed raw: escape what the plugin did not create itself
        $name = htmlspecialchars((string) $data, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $event->setOutput('phpMyFAQ says ' . $name . '<br>');
    }
}
