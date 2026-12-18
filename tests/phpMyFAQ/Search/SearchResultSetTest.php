<?php

namespace phpMyFAQ\Search;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Faq\Permission;
use phpMyFAQ\Faq\ReadScope;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Permission\RightGrant;
use phpMyFAQ\Permission\RightScope;
use phpMyFAQ\Strings;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Class SearchResultSetTest
 */
#[AllowMockObjectsWithoutExpectations]
class SearchResultSetTest extends TestCase
{
    private SearchResultSet $searchResultSet;

    protected function setUp(): void
    {
        parent::setUp();

        Strings::init('en');

        $dbHandle = new Sqlite3();
        $configuration = new Configuration($dbHandle);

        $userMock = $this->createMock(CurrentUser::class);
        $faqPermissionMock = $this->createMock(Permission::class);

        $this->searchResultSet = new SearchResultSet($userMock, $faqPermissionMock, $configuration);
    }

    /**
     * Builds a SearchResultSet whose permission level, permission lookups, current user id
     * and read scope are fully controlled, so reviewResultSet() can be exercised
     * deterministically without touching the database. Every FAQ hit sits in a category the
     * requester may enter: these tests are about the record ACL and the read scope.
     *
     * @param int[] $permissionResult value returned by Permission::get() for every lookup
     * @param int[]|null $groupPermissionResult group ACL, when it differs from the user ACL
     */
    private function makeReviewableResultSet(
        string $permLevel = 'basic',
        array $permissionResult = [-1],
        int $userId = 1,
        ?ReadScope $readScope = null,
        array $storedFaqRows = [],
        ?PermissionInterface $userPermission = null,
        ?array $groupPermissionResult = null,
    ): SearchResultSet {
        $configuration = $this->createMock(Configuration::class);
        $configuration->method('get')->willReturn($permLevel);

        if ($storedFaqRows !== []) {
            $database = $this->createMock(Sqlite3::class);
            $database->method('queryPrepared')->willReturn(true);
            $database->method('fetchAll')->willReturn($storedFaqRows);
            $configuration->method('getDb')->willReturn($database);
        }

        $currentUser = $this->createMock(CurrentUser::class);
        $currentUser->method('getUserId')->willReturn($userId);
        if ($userPermission instanceof PermissionInterface) {
            $currentUser->perm = $userPermission;
        }

        $faqPermission = $this->createMock(Permission::class);
        $faqPermission
            ->method('get')
            ->willReturnCallback(static fn(string $mode): array => $mode === Permission::GROUP
                ? $groupPermissionResult ?? $permissionResult
                : $permissionResult);

        return new class($currentUser, $faqPermission, $configuration, $readScope) extends SearchResultSet {
            public function __construct(
                CurrentUser $currentUser,
                Permission $faqPermission,
                Configuration $configuration,
                private readonly ?ReadScope $readScope,
            ) {
                parent::__construct($currentUser, $faqPermission, $configuration);
            }

            protected function resolveReadScope(): ReadScope
            {
                return $this->readScope ?? ReadScope::unrestricted();
            }

            protected function loadFaqsInReadableCategories(
                array $results,
                ReadScope $readScope,
                array $currentGroupIds,
            ): array {
                $readable = [];
                foreach ($results as $result) {
                    $readable[(int) $result->id][strtolower((string) ($result->lang ?? ''))][] = (int) (
                        $result->category_id ?? 0
                    );
                }

                return $readable;
            }
        };
    }

    /**
     * A scope granting FAQS_VIEW restricted to the given categories and languages.
     *
     * @param int[]|null    $categoryIds
     * @param string[]|null $languages
     */
    private function makeRestrictedScope(?array $categoryIds, ?array $languages): ReadScope
    {
        return $this->makeScopeOf(
            $categoryIds === null && $languages === null
                ? RightScope::unrestricted()
                : RightScope::ofGrants(new RightGrant($categoryIds, $languages)),
        );
    }

    /**
     * A scope granting FAQS_VIEW through the given grants.
     */
    private function makeScopeOf(RightScope $rightScope): ReadScope
    {
        $permission = $this->createMock(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(true);
        $permission->method('getScopeForRight')->willReturn($rightScope);

        return ReadScope::forUser($permission, 1);
    }

    private function makeResult(int $id, array $properties = []): stdClass
    {
        $result = new stdClass();
        $result->id = $id;
        foreach ($properties as $key => $value) {
            $result->{$key} = $value;
        }

        return $result;
    }

    public function testSetAndGetNumberOfResults(): void
    {
        $this->searchResultSet->setNumberOfResults([1, 2]);
        $this->assertSame(2, $this->searchResultSet->getNumberOfResults());

        $this->searchResultSet->setNumberOfResults([]);
        $this->assertSame(0, $this->searchResultSet->getNumberOfResults());
    }

    public function testGetResultSetIsEmptyBeforeReview(): void
    {
        $this->assertSame([], $this->searchResultSet->getResultSet());
        $this->assertSame(0, $this->searchResultSet->getNumberOfResults());
    }

    public function testGetScoreSumsAllThreeRelevanceFields(): void
    {
        $searchResultSet = $this->makeReviewableResultSet();
        $object = $this->makeResult(1, [
            'relevance_thema' => 0.9,
            'relevance_content' => 0.6,
            'relevance_keywords' => 0.3,
        ]);

        // (0.9 + 0.6 + 0.3) / 3 * 100 = 60
        $this->assertSame(60.0, $searchResultSet->getScore($object));
    }

    public function testGetScoreReturnsZeroWhenNoRelevanceFields(): void
    {
        $searchResultSet = $this->makeReviewableResultSet();

        $this->assertSame(0.0, $searchResultSet->getScore($this->makeResult(1)));
    }

    public function testGetScoreIgnoresMissingFields(): void
    {
        $searchResultSet = $this->makeReviewableResultSet();
        $object = $this->makeResult(1, ['relevance_thema' => 1.5]);

        // 1.5 / 3 * 100 = 50
        $this->assertSame(50.0, $searchResultSet->getScore($object));
    }

    public function testGetScoreIgnoresNullFields(): void
    {
        $searchResultSet = $this->makeReviewableResultSet();
        $object = $this->makeResult(1, [
            'relevance_thema' => 1.5,
            'relevance_content' => null,
            'relevance_keywords' => null,
        ]);

        $this->assertSame(50.0, $searchResultSet->getScore($object));
    }

    public function testGetScoreRoundsToNearestInteger(): void
    {
        $searchResultSet = $this->makeReviewableResultSet();
        $object = $this->makeResult(1, ['relevance_thema' => 1]);

        // 1 / 3 * 100 = 33.33… -> 33
        $this->assertSame(33.0, $searchResultSet->getScore($object));
    }

    public function testReviewResultSetIncludesPermittedResultForBasicPermLevel(): void
    {
        $searchResultSet = $this->makeReviewableResultSet('basic', [-1], 1);

        $searchResultSet->reviewResultSet([$this->makeResult(1)]);

        $this->assertCount(1, $searchResultSet->getResultSet());
        $this->assertSame(1, $searchResultSet->getNumberOfResults());
    }

    public function testReviewResultSetExcludesUnpermittedResultForBasicPermLevel(): void
    {
        // Result is restricted to user 5, current user is 1 and -1 (everyone) is absent.
        $searchResultSet = $this->makeReviewableResultSet('basic', [5], 1);

        $searchResultSet->reviewResultSet([$this->makeResult(1)]);

        $this->assertSame([], $searchResultSet->getResultSet());
        $this->assertSame(0, $searchResultSet->getNumberOfResults());
    }

    public function testReviewResultSetIncludesResultRestrictedToCurrentUser(): void
    {
        $searchResultSet = $this->makeReviewableResultSet('basic', [7], 7);

        $searchResultSet->reviewResultSet([$this->makeResult(1)]);

        $this->assertCount(1, $searchResultSet->getResultSet());
    }

    public function testReviewResultSetIncludesPermittedGroupForMediumPermLevel(): void
    {
        $searchResultSet = $this->makeReviewableResultSet('medium', [-1], 1);

        $searchResultSet->reviewResultSet([$this->makeResult(1)]);

        $this->assertCount(1, $searchResultSet->getResultSet());
    }

    public function testReviewResultSetExcludesUnpermittedGroupForMediumPermLevel(): void
    {
        $searchResultSet = $this->makeReviewableResultSet('medium', [99], 1);

        $searchResultSet->reviewResultSet([$this->makeResult(1)]);

        $this->assertSame([], $searchResultSet->getResultSet());
    }

    public function testReviewResultSetRemovesDuplicateIds(): void
    {
        $searchResultSet = $this->makeReviewableResultSet('basic', [-1], 1);

        $searchResultSet->reviewResultSet([
            $this->makeResult(1),
            $this->makeResult(1),
            $this->makeResult(2),
        ]);

        $this->assertCount(2, $searchResultSet->getResultSet());
        $this->assertSame(2, $searchResultSet->getNumberOfResults());
    }

    /**
     * Custom page IDs come from another table: a page is kept whatever ACL a FAQ with the
     * same ID has, and a FAQ with the same ID is not treated as its duplicate.
     */
    public function testReviewResultSetKeepsCustomPagesApartFromFaqsWithTheSameId(): void
    {
        // Every FAQ lookup answers "restricted to user 5", the current user is 1.
        $restricted = $this->makeReviewableResultSet('basic', [5], 1);
        $restricted->reviewResultSet([
            $this->makeResult(1),
            $this->makeResult(1, ['content_type' => 'page', 'lang' => 'en', 'slug' => 'imprint']),
        ]);

        $this->assertSame(['imprint'], array_column($restricted->getResultSet(), 'slug'));

        $public = $this->makeReviewableResultSet('basic', [-1], 1);
        $public->reviewResultSet([
            $this->makeResult(1, ['content_type' => 'page', 'lang' => 'en', 'slug' => 'imprint']),
            $this->makeResult(1, ['content_type' => 'page', 'lang' => 'en', 'slug' => 'imprint']),
            $this->makeResult(1, ['content_type' => 'page', 'lang' => 'de', 'slug' => 'impressum']),
            $this->makeResult(1, ['question' => 'FAQ']),
        ]);

        $this->assertCount(3, $public->getResultSet());
        $this->assertSame(3, $public->getNumberOfResults());
    }

    public function testReviewResultSetKeepsCustomPagesUnderARestrictedReadScope(): void
    {
        $searchResultSet = $this->makeReviewableResultSet(readScope: $this->makeRestrictedScope([3], ['en']));

        $searchResultSet->reviewResultSet([
            $this->makeResult(1, ['content_type' => 'page', 'lang' => 'en', 'category_id' => 0, 'slug' => 'imprint']),
        ]);

        $this->assertCount(1, $searchResultSet->getResultSet());
    }

    public function testReviewResultSetAssignsScoreWhenMissing(): void
    {
        $searchResultSet = $this->makeReviewableResultSet('basic', [-1], 1);
        $result = $this->makeResult(1, [
            'relevance_thema' => 1,
            'relevance_content' => 1,
            'relevance_keywords' => 1,
        ]);

        $searchResultSet->reviewResultSet([$result]);

        $reviewed = $searchResultSet->getResultSet();
        $this->assertSame(100.0, $reviewed[0]->score);
    }

    public function testReviewResultSetPreservesExistingScore(): void
    {
        $searchResultSet = $this->makeReviewableResultSet('basic', [-1], 1);
        $result = $this->makeResult(1, [
            'score' => 42.0,
            'relevance_thema' => 1,
            'relevance_content' => 1,
            'relevance_keywords' => 1,
        ]);

        $searchResultSet->reviewResultSet([$result]);

        $reviewed = $searchResultSet->getResultSet();
        $this->assertSame(42.0, $reviewed[0]->score);
    }

    public function testReviewResultSetWithEmptyInputYieldsNoResults(): void
    {
        $searchResultSet = $this->makeReviewableResultSet('basic', [-1], 1);

        $searchResultSet->reviewResultSet([]);

        $this->assertSame([], $searchResultSet->getResultSet());
        $this->assertSame(0, $searchResultSet->getNumberOfResults());
    }

    public function testReviewResultSetKeepsScopedHitWithinScope(): void
    {
        $scope = $this->makeRestrictedScope([3], ['en']);
        $searchResultSet = $this->makeReviewableResultSet('basic', [-1], 1, $scope);

        $searchResultSet->reviewResultSet([$this->makeResult(1, ['lang' => 'en', 'category_id' => 3])]);

        $this->assertCount(1, $searchResultSet->getResultSet());
    }

    public function testReviewResultSetDropsScopedHitOutsideScope(): void
    {
        $scope = $this->makeRestrictedScope([3], ['en']);
        $searchResultSet = $this->makeReviewableResultSet('basic', [-1], 1, $scope);

        $searchResultSet->reviewResultSet([$this->makeResult(1, ['lang' => 'en', 'category_id' => 9])]);

        $this->assertSame([], $searchResultSet->getResultSet());
    }

    /**
     * "German only" through one grant and "category 3 only" through another do not add up to
     * "category 9 in English": a hit must lie within a single grant.
     */
    public function testReviewResultSetDoesNotMergeTheRestrictionsOfSeparateGrants(): void
    {
        $scope = $this->makeScopeOf(RightScope::ofGrants(new RightGrant(languages: ['de']), new RightGrant([3])));
        $searchResultSet = $this->makeReviewableResultSet('basic', [-1], 1, $scope);

        $searchResultSet->reviewResultSet([
            $this->makeResult(1, ['lang' => 'en', 'category_id' => 9]),
            $this->makeResult(2, ['lang' => 'de', 'category_id' => 9]),
            $this->makeResult(3, ['lang' => 'en', 'category_id' => 3]),
        ]);

        $this->assertSame([2, 3], array_map(
            static fn(stdClass $result): int => (int) $result->id,
            array_values($searchResultSet->getResultSet()),
        ));
    }

    public function testReviewResultSetDoesNotMergeSeparateGrantsForIncompleteHit(): void
    {
        $scope = $this->makeScopeOf(RightScope::ofGrants(new RightGrant(languages: ['de']), new RightGrant([3])));
        $storedRow = new stdClass();
        $storedRow->id = 1;
        $storedRow->lang = 'en';
        $storedRow->category_id = 9;

        $searchResultSet = $this->makeReviewableResultSet('basic', [-1], 1, $scope, [$storedRow]);

        // The hit carries neither language nor category; its only stored row is category 9 in English.
        $searchResultSet->reviewResultSet([$this->makeResult(1)]);

        $this->assertSame([], $searchResultSet->getResultSet());
    }

    public function testReviewResultSetFailsClosedForScopedHitWithoutLanguageAndCategory(): void
    {
        // The hit carries neither language nor category, and the record cannot be resolved
        // from storage either (the mocked driver returns nothing) — it must not pass.
        $scope = $this->makeRestrictedScope([3], ['en']);
        $searchResultSet = $this->makeReviewableResultSet('basic', [-1], 1, $scope);

        $searchResultSet->reviewResultSet([$this->makeResult(1)]);

        $this->assertSame([], $searchResultSet->getResultSet());
        $this->assertSame(0, $searchResultSet->getNumberOfResults());
    }

    public function testReviewResultSetAuthorizesIncompleteHitFromStoredRows(): void
    {
        $scope = $this->makeRestrictedScope([3], ['en']);
        $storedRow = new stdClass();
        $storedRow->id = 1;
        $storedRow->lang = 'en';
        $storedRow->category_id = 3;

        $searchResultSet = $this->makeReviewableResultSet('basic', [-1], 1, $scope, [$storedRow]);

        // The hit carries an allowed category but no language; the stored row supplies it.
        $searchResultSet->reviewResultSet([$this->makeResult(1, ['category_id' => 3])]);

        $this->assertCount(1, $searchResultSet->getResultSet());
    }

    public function testReviewResultSetDropsIncompleteHitClaimingDeniedCategory(): void
    {
        $scope = $this->makeRestrictedScope([3], ['en']);

        // The FAQ also belongs to an allowed category and language — but the hit itself
        // claims the denied category 9, so another membership must not admit it.
        $storedRow = new stdClass();
        $storedRow->id = 1;
        $storedRow->lang = 'en';
        $storedRow->category_id = 3;

        $searchResultSet = $this->makeReviewableResultSet('basic', [-1], 1, $scope, [$storedRow]);

        $searchResultSet->reviewResultSet([$this->makeResult(1, ['category_id' => 9])]);

        $this->assertSame([], $searchResultSet->getResultSet());
    }

    public function testReviewResultSetUsesTheCurrentUsersGroupsForMediumPermLevel(): void
    {
        $userPermission = $this->createMock(PermissionInterface::class);
        $userPermission->expects($this->once())->method('getUserGroups')->with(7)->willReturn([-1, 5]);

        // Open to all users, restricted to group 5: both dimensions have to match.
        $searchResultSet = $this->makeReviewableResultSet('medium', [-1], 7, null, [], $userPermission, [5]);

        $searchResultSet->reviewResultSet([$this->makeResult(1)]);

        $this->assertCount(1, $searchResultSet->getResultSet());
    }

    public function testReviewResultSetSkipsStoredRowsOfOtherLanguagesForIncompleteHit(): void
    {
        $scope = $this->makeRestrictedScope([3], ['de']);
        $englishRow = new stdClass();
        $englishRow->id = 1;
        $englishRow->lang = 'en';
        $englishRow->category_id = 3;
        $germanRow = new stdClass();
        $germanRow->id = 1;
        $germanRow->lang = 'de';
        $germanRow->category_id = 3;

        $searchResultSet = $this->makeReviewableResultSet('basic', [-1], 1, $scope, [$englishRow, $germanRow]);

        // The hit carries a language but no category; only the stored row of that language may admit it.
        $searchResultSet->reviewResultSet([$this->makeResult(1, ['lang' => 'de'])]);

        $this->assertCount(1, $searchResultSet->getResultSet());
    }

    public function testReviewResultSetWithoutRightFailsClosedForIncompleteHit(): void
    {
        $permission = $this->createMock(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(false);
        $scope = ReadScope::forUser($permission, 1);

        $searchResultSet = $this->makeReviewableResultSet('basic', [-1], 1, $scope);

        $searchResultSet->reviewResultSet([$this->makeResult(1)]);

        $this->assertSame([], $searchResultSet->getResultSet());
    }

    /**
     * @param int[] $userGroups
     * @param int[] $userPermission
     * @param int[] $groupPermission
     */
    #[DataProvider('mediumPermissionProvider')]
    public function testReviewResultSetWithMediumPermissions(
        string $case,
        bool $expected,
        int $userId,
        array $userGroups,
        array $userPermission,
        array $groupPermission,
    ): void {
        $permission = $this->createStub(PermissionInterface::class);
        $permission->method('getUserGroups')->willReturn($userGroups);

        $searchResultSet = $this->makeReviewableResultSet(
            'medium',
            $userPermission,
            $userId,
            null,
            [],
            $permission,
            $groupPermission,
        );
        $searchResultSet->reviewResultSet([$this->makeResult(1, ['score' => 1.0])]);

        $this->assertSame($expected ? 1 : 0, $searchResultSet->getNumberOfResults(), $case);
    }

    /**
     * @return array<int, array{0: string, 1: bool, 2: int, 3: int[], 4: int[], 5: int[]}>
     */
    public static function mediumPermissionProvider(): array
    {
        return [
            // case, expected, userId, userGroups, userPermission, groupPermission
            ['guest, public FAQ', true, -1, [-1], [-1], [-1]],
            ['guest, user-restricted FAQ with all groups', false, -1, [-1], [2], [-1]],
            ['other user, user-restricted FAQ with all groups', false, 3, [-1], [2], [-1]],
            ['owner, user-restricted FAQ with all groups', true, 2, [-1], [2], [-1]],
            ['member, group-restricted FAQ', true, 3, [-1, 7], [-1], [7]],
            ['non-member, group-restricted FAQ', false, 3, [-1], [-1], [7]],
            ['owner outside the restricted group', false, 2, [-1], [2], [7]],
        ];
    }
}
