<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use phpMyFAQ\Plugin\Testing\PluginTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * The bundled plugins live outside the measured source directory, so they are no coverage target.
 */
#[CoversNothing]
final class ReadingTimePluginTest extends PluginTestCase
{
    protected function manifestFile(): string
    {
        return PMF_ROOT_DIR . '/content/plugins/ReadingTime/plugin.json';
    }

    public function testBadgeEndsWithTheUnitForOneMinute(): void
    {
        $this->assertSame('<i class="bi bi-clock"></i>  ~ 1 min', $this->badgeFor('A short answer.'));
    }

    public function testBadgeEndsWithTheUnitForSeveralMinutes(): void
    {
        $this->assertSame('<i class="bi bi-clock"></i>  ~ 3 min', $this->badgeFor(str_repeat('word ', 600)));
    }

    public function testHtmlInTheAnswerIsNotCounted(): void
    {
        $this->assertSame(
            '<i class="bi bi-clock"></i>  ~ 1 min',
            $this->badgeFor('<p class="' . str_repeat('x ', 600) . '">Short.</p>'),
        );
    }

    public function testTheWordsPerMinuteSettingChangesTheEstimate(): void
    {
        $this->context()->saveSetting('wordsPerMinute', '100');

        $this->assertSame('<i class="bi bi-clock"></i>  ~ 6 min', $this->badgeFor(str_repeat('word ', 600)));
    }

    public function testTheIconCanBeSwitchedOff(): void
    {
        $this->context()->saveSetting('showIcon', 'false');

        $this->assertSame(' ~ 1 min', $this->badgeFor('A short answer.'));
    }

    public function testAnInvalidWordsPerMinuteSettingFallsBackToTheDefault(): void
    {
        $this->context()->saveSetting('wordsPerMinute', '0');

        $this->assertSame('<i class="bi bi-clock"></i>  ~ 3 min', $this->badgeFor(str_repeat('word ', 600)));
    }

    public function testDataWithoutAnAnswerRendersNothing(): void
    {
        $point = TemplateExtensionPoint::FaqBeforeAnswer->value;

        $this->assertSame('', $this->triggerTemplatePoint($point, null));
        $this->assertSame('', $this->triggerTemplatePoint($point, 'A short answer.'));
        $this->assertSame('', $this->triggerTemplatePoint($point, ['faqId' => 1, 'answer' => 42]));
    }

    public function testItDoesNotListenToItsOldCustomPoint(): void
    {
        $this->assertSame('', $this->triggerTemplatePoint('reading.time', ['answer' => 'A short answer.']));
    }

    public function testItDeclaresItsTwoSettings(): void
    {
        $keys = array_map(
            static fn(PluginSetting $setting): string => $setting->key,
            $this->registrations()->settings,
        );

        $this->assertSame(['wordsPerMinute', 'showIcon'], $keys);
    }

    public function testTheLabelsOfTheSettingsUseTheSlug(): void
    {
        $this->assertSame('plugin.reading-time.wordsPerMinute', $this->registrations()->settings[0]->labelKey);
    }

    public function testEveryFileOfThePluginIsListedInTheManifest(): void
    {
        $this->assertSame(
            ['ReadingTimePlugin.php', 'ReadingTimeSubscriber.php', 'translations/language_en.php'],
            array_keys($this->manifest()->files),
        );
    }

    private function badgeFor(string $answer): string
    {
        return $this->triggerTemplatePoint(TemplateExtensionPoint::FaqBeforeAnswer->value, [
            'faqId' => 1,
            'language' => 'en',
            'question' => 'How long does it take?',
            'answer' => $answer,
        ]);
    }
}
