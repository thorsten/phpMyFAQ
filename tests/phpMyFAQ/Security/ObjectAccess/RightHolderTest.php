<?php

declare(strict_types=1);

namespace phpMyFAQ\Security\ObjectAccess;

use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Permission\RightGrant;
use phpMyFAQ\Permission\RightScope;
use phpMyFAQ\Security\AccessOutcome;
use phpMyFAQ\Security\AccessVerdict;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RightHolder::class)]
#[UsesClass(Placement::class)]
#[UsesClass(AccessVerdict::class)]
#[UsesClass(RightScope::class)]
#[UsesClass(RightGrant::class)]
#[UsesClass(\phpMyFAQ\Language::class)]
#[UsesClass(\phpMyFAQ\Language\LanguageCodes::class)]
final class RightHolderTest extends TestCase
{
    #[DataProvider('placementProvider')]
    public function testMayActIn(RightScope $scope, bool $isSuperAdmin, Placement $placement, string $expected): void
    {
        $verdict = new RightHolder(PermissionType::FAQ_EDIT, $scope, $isSuperAdmin)->mayActIn($placement);

        self::assertSame($expected, $verdict->reason);
        self::assertSame($expected === '' ? AccessOutcome::Granted : AccessOutcome::Forbidden, $verdict->outcome);
    }

    /**
     * @return iterable<string, array{RightScope, bool, Placement, string}> '' means granted
     */
    public static function placementProvider(): iterable
    {
        $everywhere = RightScope::unrestricted();
        $categoryOne = RightScope::ofGrants(new RightGrant([1]));
        $german = RightScope::ofGrants(new RightGrant(languages: ['de']));
        $categoryOneInGerman = RightScope::ofGrants(new RightGrant([1], ['de']));
        $twoGrants = RightScope::ofGrants(new RightGrant([1]), new RightGrant(languages: ['de']));

        yield 'unrestricted' => [$everywhere, false, Placement::in([1, 2], 'en'), ''];
        yield 'no grant at all' => [
            RightScope::none(),
            false,
            Placement::in([1], 'en'),
            'User has no "FAQ_EDIT" permission for language "en".',
        ];
        yield 'category outside the grant' => [
            $categoryOne,
            false,
            Placement::in([1, 2], 'en'),
            'User has no "FAQ_EDIT" permission for category 2 in language "en".',
        ];
        yield 'language outside the grant' => [
            $german,
            false,
            Placement::in([1], 'en'),
            'User has no "FAQ_EDIT" permission for language "en".',
        ];
        yield 'category and language in one grant' => [$categoryOneInGerman, false, Placement::in([1], 'de'), ''];
        yield 'two grants are not combined' => [
            $twoGrants,
            false,
            Placement::in([2], 'en'),
            'User has no "FAQ_EDIT" permission for category 2 in language "en".',
        ];
        yield 'each of two grants on its own' => [$twoGrants, false, Placement::in([2], 'de'), ''];
        yield 'uncategorized, category-restricted' => [
            $categoryOne,
            false,
            Placement::in([], 'en'),
            'User has no "FAQ_EDIT" permission for uncategorized content in language "en".',
        ];
        yield 'uncategorized, language-restricted only' => [$german, false, Placement::in([], 'de'), ''];
        yield 'unsupported language' => [
            $everywhere,
            false,
            Placement::in([1], 'xx'),
            'User has no "FAQ_EDIT" permission for language "xx".',
        ];
        yield 'unsupported language, superadmin' => [$everywhere, true, Placement::in([1], 'xx'), ''];

        yield 'categories only, covered in some language' => [
            $categoryOneInGerman,
            false,
            Placement::inAnyLanguage([1]),
            '',
        ];
        yield 'categories only, not covered' => [
            $categoryOneInGerman,
            false,
            Placement::inAnyLanguage([1, 2]),
            'User has no "FAQ_EDIT" permission for category 2.',
        ];
        yield 'categories only, none given, restricted' => [
            $categoryOne,
            false,
            Placement::inAnyLanguage([]),
            'User has no "FAQ_EDIT" permission for uncategorized content.',
        ];
        yield 'categories only, none given, unrestricted in categories' => [
            $german,
            false,
            Placement::inAnyLanguage([]),
            '',
        ];

        yield 'language only, covered' => [$categoryOneInGerman, false, Placement::inLanguage('de'), ''];
        yield 'language only, not covered' => [
            $categoryOneInGerman,
            false,
            Placement::inLanguage('en'),
            'User has no "FAQ_EDIT" permission for language "en".',
        ];
        yield 'language only, unsupported' => [
            $everywhere,
            false,
            Placement::inLanguage('xx'),
            'User has no "FAQ_EDIT" permission for language "xx".',
        ];
    }

    /**
     * Only a scope with one grant restricted neither by category nor by language covers the whole
     * category tree; the order of the tree applies to every language, so a restriction to
     * languages alone is refused as well.
     */
    #[DataProvider('wholeCategoryTreeProvider')]
    public function testMayActInTheWholeCategoryTree(RightScope $scope, bool $isSuperAdmin, string $expected): void
    {
        $verdict = new RightHolder(PermissionType::CATEGORY_EDIT, $scope, $isSuperAdmin)->mayActInWholeCategoryTree();

        self::assertSame($expected, $verdict->reason);
        self::assertSame($expected === '' ? AccessOutcome::Granted : AccessOutcome::Forbidden, $verdict->outcome);
    }

    /**
     * @return iterable<string, array{RightScope, bool, string}> '' means granted
     */
    public static function wholeCategoryTreeProvider(): iterable
    {
        $refused = 'User has no "CATEGORY_EDIT" permission to reorder the category tree.';

        yield 'unrestricted' => [RightScope::unrestricted(), false, ''];
        yield 'superadmin' => [RightScope::unrestricted(), true, ''];
        yield 'restricted to languages only' => [RightScope::ofGrants(new RightGrant(null, ['de'])), false, $refused];
        yield 'restricted to categories' => [RightScope::ofGrants(new RightGrant([1, 2])), false, $refused];
        yield 'restricted to categories in a language' => [
            RightScope::ofGrants(new RightGrant([1], ['de'])),
            false,
            $refused,
        ];
        yield 'one grant without category restriction, restricted to a language' => [
            RightScope::ofGrants(new RightGrant([1]), new RightGrant(null, ['en'])),
            false,
            $refused,
        ];
        yield 'one unrestricted grant among restricted ones' => [
            RightScope::ofGrants(new RightGrant([1]), new RightGrant(null, ['en']), new RightGrant()),
            false,
            '',
        ];
        yield 'no grant' => [RightScope::none(), false, $refused];
    }
}
