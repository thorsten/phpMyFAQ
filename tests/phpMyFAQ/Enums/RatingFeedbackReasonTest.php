<?php

declare(strict_types=1);

namespace phpMyFAQ\Enums;

use phpMyFAQ\Translation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RatingFeedbackReason::class)]
#[UsesClass(Translation::class)]
final class RatingFeedbackReasonTest extends TestCase
{
    public function testValuesAreStableBecauseTheyAreStored(): void
    {
        $this->assertSame(
            ['outdated', 'incomplete', 'hard_to_understand', 'did_not_answer'],
            array_map(static fn(RatingFeedbackReason $reason): string => $reason->value, RatingFeedbackReason::cases()),
        );
    }

    public function testUnknownReasonIsRejected(): void
    {
        $this->assertNull(RatingFeedbackReason::tryFrom('boring'));
        $this->assertNull(RatingFeedbackReason::tryFrom(''));
    }

    public function testEveryReasonHasAnEnglishTranslation(): void
    {
        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();

        foreach (RatingFeedbackReason::cases() as $reason) {
            $this->assertNotSame('', (string) Translation::get(key: $reason->translationKey()), $reason->value);
        }
    }
}
