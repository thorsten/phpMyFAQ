<?php

namespace phpMyFAQ\Search;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Faq\Permission;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\Strings;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Class ResultsetTest
 */
#[AllowMockObjectsWithoutExpectations]
class SearchResultSetTest extends TestCase
{
    /** @var SearchResultSet */
    private $SearchResultSet;

    protected function setUp(): void
    {
        parent::setUp();

        Strings::init('en');

        $dbHandle = new Sqlite3();
        $configuration = new Configuration($dbHandle);

        $userMock = $this->getMockBuilder('phpMyFAQ\User\CurrentUser')->disableOriginalConstructor()->getMock();
        $faqPermissionMock = $this->getMockBuilder('phpMyFAQ\Faq\Permission')->disableOriginalConstructor()->getMock();

        $this->SearchResultSet = new SearchResultSet($userMock, $faqPermissionMock, $configuration);
    }

    protected function tearDown(): void
    {
        $this->SearchResultSet = null;
        parent::tearDown();
    }

    public function testSetAndGetNumberOfResults(): void
    {
        $this->SearchResultSet->setNumberOfResults(array(1, 2));
        $this->assertEquals($this->SearchResultSet->getNumberOfResults(), 2);
        $this->SearchResultSet->setNumberOfResults(array());
        $this->assertEquals($this->SearchResultSet->getNumberOfResults(), 0);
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
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('get')->willReturn('medium');

        $permission = $this->createStub(MediumPermission::class);
        $permission->method('getUserGroups')->willReturn($userGroups);

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->method('getUserId')->willReturn($userId);
        $currentUser->perm = $permission;

        $faqPermission = $this->createStub(Permission::class);
        $faqPermission
            ->method('get')
            ->willReturnCallback(static fn(string $mode): array => $mode === Permission::USER
                ? $userPermission
                : $groupPermission);

        $result = new stdClass();
        $result->id = 1;
        $result->score = 1.0;

        $searchResultSet = new SearchResultSet($currentUser, $faqPermission, $configuration);
        $searchResultSet->reviewResultSet([$result]);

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
