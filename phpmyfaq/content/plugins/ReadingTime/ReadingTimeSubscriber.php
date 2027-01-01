<?php

/**
 * Renders the reading time badge above the answer of an FAQ.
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

namespace phpMyFAQ\Plugin\ReadingTime;

use phpMyFAQ\Plugin\PluginContext;
use phpMyFAQ\Plugin\PluginEvent;
use phpMyFAQ\Plugin\TemplateExtensionPoint;
use phpMyFAQ\Plugin\TemplateExtensionSubscriber;

final readonly class ReadingTimeSubscriber implements TemplateExtensionSubscriber
{
    public const int DEFAULT_WORDS_PER_MINUTE = 200;

    public function __construct(
        private PluginContext $context,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [TemplateExtensionPoint::FaqBeforeAnswer->value => 'addReadingTime'];
    }

    public function addReadingTime(PluginEvent $event): void
    {
        $data = $event->getData();
        $answer = is_array($data) ? $data['answer'] ?? null : null;
        if (!is_string($answer)) {
            return;
        }

        $icon = $this->showsIcon() ? '<i class="bi bi-clock"></i> ' : '';
        $event->setOutput(sprintf('%s ~ %d min', $icon, $this->minutesFor($answer)));
    }

    private function minutesFor(string $content): int
    {
        $wordCount = str_word_count(strip_tags($content));

        return max(1, (int) ceil($wordCount / $this->wordsPerMinute()));
    }

    /** A setting that is missing, not a number or below one would divide by zero: use the default. */
    private function wordsPerMinute(): int
    {
        $configured = (int) ($this->context->setting('wordsPerMinute') ?? '');

        return $configured > 0 ? $configured : self::DEFAULT_WORDS_PER_MINUTE;
    }

    private function showsIcon(): bool
    {
        return ($this->context->setting('showIcon') ?? 'true') !== 'false';
    }
}
