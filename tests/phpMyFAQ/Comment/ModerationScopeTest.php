<?php

declare(strict_types=1);

namespace phpMyFAQ\Comment;

use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Permission\RightGrant;
use phpMyFAQ\Permission\RightScope;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ModerationScope::class)]
#[UsesClass(RightScope::class)]
#[UsesClass(RightGrant::class)]
final class ModerationScopeTest extends TestCase
{
    public function testTheScopeIsResolvedForTheCommentDeleteAndTheFaqEditRight(): void
    {
        $permission = $this->createMock(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(true);
        $permission->method('getUserGroups')->willReturn([3, 4]);
        $permission
            ->expects(self::exactly(2))
            ->method('getScopeForRight')
            ->willReturnCallback(static function (int $userId, mixed $right): RightScope {
                self::assertSame(5, $userId);
                self::assertContains($right, [PermissionType::COMMENT_DELETE->value, PermissionType::FAQ_EDIT->value]);

                return RightScope::unrestricted();
            });

        $scope = ModerationScope::forUser($permission, 5);

        self::assertTrue($scope->isUnrestricted());
        self::assertSame(5, $scope->userId);
        self::assertSame([3, 4], $scope->groupIds);
    }

    public function testRecordAclHidesCommentsFromModeratorsWhoMayNotEditTheFaq(): void
    {
        $scope = $this->scope(RightScope::unrestricted(), editScope: RightScope::none());

        self::assertFalse($scope->isUnrestricted());
        self::assertTrue($scope->allowsFaqComment(['en' => [1]], self::admitted()));
        self::assertFalse($scope->allowsFaqComment(['en' => [1]], self::hidden()));
    }

    public function testRecordAclIsNotAskedForFaqsTheModeratorMayEdit(): void
    {
        $scope = $this->scope(RightScope::unrestricted(), editScope: RightScope::ofGrants(new RightGrant([1])));
        $neverAsked = static fn(): bool => self::fail('The record ACL was looked up.');

        self::assertTrue($scope->allowsFaqComment(['en' => [1]], $neverAsked));
        self::assertFalse($scope->allowsFaqComment(['en' => [1], 'de' => [2]], self::hidden()));
    }

    public function testRecordAclDoesNotWidenTheCategoryScope(): void
    {
        $scope = $this->scope(RightScope::ofGrants(new RightGrant([1])), editScope: RightScope::none());

        self::assertFalse($scope->allowsFaqComment(['en' => [2]], self::admitted()));
    }

    public function testMissingRightAllowsNoComment(): void
    {
        $scope = $this->scope(RightScope::unrestricted(), hasRight: false);

        self::assertFalse($scope->isUnrestricted());
        self::assertFalse($scope->allowsFaqComment(['en' => [1]], self::admitted()));
        self::assertFalse($scope->allowsPageComment(['en']));
    }

    public function testUnrestrictedRightAllowsEveryComment(): void
    {
        $scope = $this->scope(RightScope::unrestricted());

        self::assertTrue($scope->allowsFaqComment(['en' => [2], 'de' => []], self::admitted()));
        self::assertTrue($scope->allowsFaqComment([], self::admitted()));
        self::assertTrue($scope->allowsPageComment(['en']));
        self::assertTrue($scope->allowsPageComment([]));
    }

    public function testCategoryRestrictedRightAllowsOnlyFaqsInItsCategories(): void
    {
        $scope = $this->scope(RightScope::ofGrants(new RightGrant([1])));

        self::assertFalse($scope->isUnrestricted());
        self::assertTrue($scope->allowsFaqComment(['en' => [1]], self::admitted()));
        self::assertFalse($scope->allowsFaqComment(['en' => [2]], self::admitted()));
        self::assertFalse($scope->allowsFaqComment(['en' => [1, 2]], self::admitted()));
        self::assertFalse($scope->allowsFaqComment(['en' => []], self::admitted()));
    }

    public function testEveryTranslationOfTheFaqHasToBeCovered(): void
    {
        $scope = $this->scope(RightScope::ofGrants(new RightGrant([1])));

        self::assertTrue($scope->allowsFaqComment(['en' => [1], 'de' => [1]], self::admitted()));
        self::assertFalse($scope->allowsFaqComment(['en' => [1], 'de' => [2]], self::admitted()));
    }

    public function testCategoryAndLanguageHaveToBeCoveredByTheSameGrant(): void
    {
        $scope = $this->scope(RightScope::ofGrants(new RightGrant(languages: ['de']), new RightGrant([1], ['en'])));

        self::assertTrue($scope->allowsFaqComment(['de' => [2]], self::admitted()));
        self::assertTrue($scope->allowsFaqComment(['en' => [1]], self::admitted()));
        self::assertFalse($scope->allowsFaqComment(['en' => [2]], self::admitted()));
    }

    public function testCommentsOfAMissingFaqNeedAnUnrestrictedRight(): void
    {
        self::assertFalse($this->scope(RightScope::ofGrants(new RightGrant([1])))->allowsFaqComment([], self::admitted()));
        self::assertFalse($this->scope(RightScope::ofGrants(new RightGrant(languages: ['en'])))->allowsFaqComment([], self::admitted()));
    }

    public function testPageCommentsNeedAGrantWithoutCategoryRestriction(): void
    {
        self::assertFalse($this->scope(RightScope::ofGrants(new RightGrant([1])))->allowsPageComment(['en']));

        $languageOnly = $this->scope(RightScope::ofGrants(new RightGrant(languages: ['en'])));
        self::assertTrue($languageOnly->allowsPageComment(['en']));
        self::assertFalse($languageOnly->allowsPageComment(['de']));
        self::assertFalse($languageOnly->allowsPageComment([]));
    }

    public function testEveryTranslationOfThePageHasToBeCovered(): void
    {
        $languageOnly = $this->scope(RightScope::ofGrants(new RightGrant(languages: ['en'])));

        self::assertFalse($languageOnly->allowsPageComment(['en', 'de']));
    }

    /**
     * @param RightScope|null $editScope the scope of the FAQ edit right; null means the same as $rightScope
     */
    private function scope(RightScope $rightScope, bool $hasRight = true, ?RightScope $editScope = null): ModerationScope
    {
        $permission = $this->createStub(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn($hasRight);
        $permission
            ->method('getScopeForRight')
            ->willReturnCallback(static fn(int $userId, mixed $right): RightScope => $right
            === PermissionType::FAQ_EDIT->value
                ? $editScope ?? $rightScope
                : $rightScope);

        return ModerationScope::forUser($permission, 5);
    }

    private static function admitted(): \Closure
    {
        return static fn(): bool => true;
    }

    private static function hidden(): \Closure
    {
        return static fn(): bool => false;
    }
}
