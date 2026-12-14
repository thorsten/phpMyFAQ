<?php

declare(strict_types=1);

namespace phpMyFAQ\Security\ObjectAccess;

use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Permission\RightGrant;
use phpMyFAQ\Permission\RightScope;
use phpMyFAQ\Security\AccessOutcome;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(FaqVoter::class)]
#[UsesNamespace('phpMyFAQ')]
final class FaqVoterTest extends TestCase
{
    public function testSupportsFaqActionsOnFaqSubjectsOnly(): void
    {
        $voter = new FaqVoter(new FixedPlacements());

        self::assertTrue($voter->supports(FaqAction::Edit, new StoredFaq(1)));
        self::assertTrue($voter->supports(FaqAction::Edit, new StoredFaqInLanguage(1, 'en')));
        self::assertTrue($voter->supports(FaqAction::Create, Placement::in([1], 'en')));
        self::assertFalse($voter->supports(FaqAction::Edit, new StoredAttachment(1)));
        self::assertFalse($voter->supports(CategoryAction::Edit, Placement::in([1], 'en')));
    }

    public function testAPlacementIsJudgedAsGiven(): void
    {
        $verdict = new FaqVoter(new FixedPlacements())->decide(
            self::holder(PermissionType::FAQ_ADD, new RightGrant([1])),
            FaqAction::Create,
            Placement::in([2], 'en'),
        );

        self::assertSame('User has no "FAQ_ADD" permission for category 2 in language "en".', $verdict->reason);
    }

    public function testEveryPlacementOfAStoredFaqHasToBeCovered(): void
    {
        $voter = new FaqVoter(new FixedPlacements(Placement::in([1], 'en'), Placement::in([1], 'de')));

        $verdict = $voter->decide(
            self::holder(PermissionType::FAQ_EDIT, new RightGrant([1], ['en'])),
            FaqAction::Edit,
            new StoredFaq(5),
        );

        self::assertSame('User has no "FAQ_EDIT" permission for language "de".', $verdict->reason);
        self::assertSame(AccessOutcome::Granted, $voter->decide(
            self::holder(PermissionType::FAQ_EDIT, new RightGrant([1], ['en', 'de'])),
            FaqAction::Edit,
            new StoredFaq(5),
        )->outcome);
    }

    public function testAStoredFaqWithoutTranslationIsForbiddenForARestrictedRight(): void
    {
        $verdict = new FaqVoter(new FixedPlacements())->decide(
            self::holder(PermissionType::FAQ_EDIT, new RightGrant(languages: ['en'])),
            FaqAction::Edit,
            new StoredFaq(999999),
        );

        self::assertSame(AccessOutcome::Forbidden, $verdict->outcome);
        self::assertSame('User has no "FAQ_EDIT" permission for FAQ 999999.', $verdict->reason);
    }

    public function testAStoredFaqWithoutTranslationIsLeftToTheControllerForAnUnrestrictedRight(): void
    {
        $verdict = new FaqVoter(new FixedPlacements())->decide(
            self::holder(PermissionType::FAQ_EDIT, new RightGrant()),
            FaqAction::Edit,
            new StoredFaq(999999),
        );

        self::assertSame(AccessOutcome::Granted, $verdict->outcome);
    }

    public function testTranslatingChecksTheCategoriesOfTheSourceButNotItsLanguage(): void
    {
        $voter = new FaqVoter(new FixedPlacements(Placement::in([1], 'en')));
        $translatorIntoGerman = self::holder(PermissionType::FAQ_TRANSLATE, new RightGrant([1], ['de']));

        self::assertSame(AccessOutcome::Granted, $voter->decide(
            $translatorIntoGerman,
            FaqAction::Translate,
            new StoredFaqInLanguage(5, 'en'),
        )->outcome);

        $otherCategory = new FaqVoter(new FixedPlacements(Placement::in([2], 'en')));
        self::assertSame(
            'User has no "FAQ_TRANSLATE" permission for category 2.',
            $otherCategory->decide($translatorIntoGerman, FaqAction::Translate, new StoredFaqInLanguage(5, 'en'))->reason,
        );
    }

    public function testASubjectTheVoterDoesNotKnowIsForbidden(): void
    {
        $verdict = new FaqVoter(new FixedPlacements())->decide(
            self::holder(PermissionType::FAQ_EDIT, new RightGrant()),
            FaqAction::Edit,
            new StoredAttachment(1),
        );

        self::assertSame(AccessOutcome::Forbidden, $verdict->outcome);
        self::assertSame('The FAQ voter does not judge this subject.', $verdict->reason);
    }

    private static function holder(PermissionType $right, RightGrant ...$grants): RightHolder
    {
        return new RightHolder($right, RightScope::ofGrants(...$grants), false);
    }
}
