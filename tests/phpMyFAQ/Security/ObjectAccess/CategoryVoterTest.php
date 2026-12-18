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

#[CoversClass(CategoryVoter::class)]
#[UsesNamespace('phpMyFAQ')]
final class CategoryVoterTest extends TestCase
{
    public function testSupportsCategoryActionsOnPlacementsOnly(): void
    {
        $voter = new CategoryVoter();

        self::assertTrue($voter->supports(CategoryAction::Edit, Placement::in([1], 'en')));
        self::assertFalse($voter->supports(CategoryAction::Edit, new StoredFaq(1)));
        self::assertFalse($voter->supports(FaqAction::Edit, Placement::in([1], 'en')));
    }

    public function testACategoryIsItsOwnPlacement(): void
    {
        $holder = new RightHolder(
            PermissionType::CATEGORY_EDIT,
            RightScope::ofGrants(new RightGrant([1], ['de'])),
            false,
        );
        $voter = new CategoryVoter();

        self::assertSame(
            AccessOutcome::Granted,
            $voter->decide($holder, CategoryAction::Edit, Placement::in([1], 'de'))->outcome,
        );
        self::assertSame(
            'User has no "CATEGORY_EDIT" permission for language "en".',
            $voter->decide($holder, CategoryAction::Edit, Placement::in([1], 'en'))->reason,
        );
    }

    public function testARootCategoryNeedsARightWithoutCategoryRestriction(): void
    {
        $holder = new RightHolder(PermissionType::CATEGORY_ADD, RightScope::ofGrants(new RightGrant([1])), false);

        self::assertSame(
            'User has no "CATEGORY_ADD" permission for uncategorized content in language "en".',
            new CategoryVoter()->decide($holder, CategoryAction::Create, Placement::in([0], 'en'))->reason,
        );
    }

    public function testSupportsCategoryActionsOnTheWholeCategoryTree(): void
    {
        $voter = new CategoryVoter();

        self::assertTrue($voter->supports(CategoryAction::Edit, new WholeCategoryTree()));
        self::assertFalse($voter->supports(FaqAction::Edit, new WholeCategoryTree()));
        self::assertFalse($voter->supports(CategoryAction::Delete, new WholeCategoryTree()));
        self::assertFalse($voter->supports(CategoryAction::Create, new WholeCategoryTree()));
    }

    public function testTheWholeCategoryTreeNeedsARightWithoutCategoryRestriction(): void
    {
        $voter = new CategoryVoter();
        $unrestricted = new RightHolder(PermissionType::CATEGORY_EDIT, RightScope::unrestricted(), false);
        $restricted = new RightHolder(
            PermissionType::CATEGORY_EDIT,
            RightScope::ofGrants(new RightGrant([10], ['en'])),
            false,
        );

        self::assertSame(
            AccessOutcome::Granted,
            $voter->decide($unrestricted, CategoryAction::Edit, new WholeCategoryTree())->outcome,
        );
        self::assertSame(
            'User has no "CATEGORY_EDIT" permission to reorder the category tree.',
            $voter->decide($restricted, CategoryAction::Edit, new WholeCategoryTree())->reason,
        );
    }
}
