<?php

/**
 * The ReadingTime plugin shows the estimated reading time above the answer of an FAQ.
 * It uses the template extension point "template.faq.before_answer"; no template change is needed.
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

namespace phpMyFAQ\Plugin\ReadingTime;

use phpMyFAQ\Plugin\Plugin;
use phpMyFAQ\Plugin\PluginRegistrar;
use phpMyFAQ\Plugin\PluginSetting;
use phpMyFAQ\Plugin\PluginSettingType;

final class ReadingTimePlugin implements Plugin
{
    public function register(PluginRegistrar $registrar): void
    {
        $registrar->addTranslations('translations');
        $registrar->addSetting(new PluginSetting(
            'wordsPerMinute',
            (string) ReadingTimeSubscriber::DEFAULT_WORDS_PER_MINUTE,
            'plugin.reading-time.wordsPerMinute',
            PluginSettingType::Number,
        ));
        $registrar->addSetting(new PluginSetting(
            'showIcon',
            'true',
            'plugin.reading-time.showIcon',
            PluginSettingType::Toggle,
        ));
        $registrar->addSubscriber(new ReadingTimeSubscriber($registrar->context()));
    }
}
