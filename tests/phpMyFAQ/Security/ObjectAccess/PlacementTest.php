<?php

declare(strict_types=1);

namespace phpMyFAQ\Security\ObjectAccess;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Placement::class)]
#[CoversClass(StoredFaq::class)]
#[CoversClass(StoredFaqInLanguage::class)]
#[CoversClass(StoredAttachment::class)]
final class PlacementTest extends TestCase
{
    public function testCategoriesInALanguageAreDistinctAndPositive(): void
    {
        $placement = Placement::in([3, 0, 3, -1, 7], 'de');

        self::assertSame([3, 7], $placement->categoryIds);
        self::assertSame('de', $placement->language);
    }

    public function testNoCategoryInALanguageIsUncategorizedContent(): void
    {
        self::assertSame([], Placement::in([0], 'en')->categoryIds);
    }

    public function testCategoriesWithoutALanguage(): void
    {
        $placement = Placement::inAnyLanguage([5, 5]);

        self::assertSame([5], $placement->categoryIds);
        self::assertNull($placement->language);
    }

    public function testALanguageWithoutCategories(): void
    {
        $placement = Placement::inLanguage('en');

        self::assertNull($placement->categoryIds);
        self::assertSame('en', $placement->language);
    }

    public function testStoredSubjectsCarryWhatTheRequestNamed(): void
    {
        self::assertSame(7, new StoredFaq(7)->id);
        self::assertSame(0, new StoredFaq(0)->id);

        $translation = new StoredFaqInLanguage(7, 'de');
        self::assertSame(7, $translation->id);
        self::assertSame('de', $translation->language);

        self::assertSame(9, new StoredAttachment(9)->id);
    }
}
