<?php

declare(strict_types=1);

namespace phpMyFAQ\Permission;

use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

#[CoversClass(MediumPermission::class)]
#[UsesNamespace('phpMyFAQ')]
final class MediumPermissionGroupDeletionTest extends TestCase
{
    use TestDatabaseTrait;

    private Configuration $configuration;

    private MediumPermission $permission;

    protected function setUp(): void
    {
        $this->configuration = $this->createTestConfiguration();
        $this->permission = new MediumPermission($this->configuration);
    }

    /**
     * A driver that throws instead of returning false (PDO, Mysqli) fails the deletion like a false
     * result: the group row stays for a retry.
     */
    public function testAThrowingCleanupFailsTheDeletionAndKeepsTheGroup(): void
    {
        $groupId = $this->groupWithRightAndMember();
        $categoryRepository = $this->createStub(GroupCategoryPermissionRepository::class);
        $categoryRepository
            ->method('deleteAllForGroup')
            ->willThrowException(new Exception('category restrictions could not be deleted'));
        new ReflectionProperty(MediumPermission::class, 'categoryPermissionRepository')->setValue(
            $this->permission,
            $categoryRepository,
        );

        self::assertFalse($this->permission->deleteGroup($groupId));
        self::assertNotSame([], $this->permission->getGroupData($groupId));
        self::assertSame([], $this->permission->getGroupRights($groupId));
        self::assertSame([1], $this->permission->getGroupMembers($groupId));
    }

    /**
     * A membership written by a concurrent request after the first membership cleanup, but before
     * the group row is gone, does not survive the deletion.
     */
    public function testAMembershipWrittenDuringTheDeletionDoesNotSurviveIt(): void
    {
        $groupId = $this->groupWithRightAndMember();
        $configuration = $this->configuration;
        $groups = $this
            ->getMockBuilder(MediumPermissionRepository::class)
            ->setConstructorArgs([$configuration])
            ->onlyMethods(['deleteGroup'])
            ->getMock();
        $groups
            ->expects($this->once())
            ->method('deleteGroup')
            ->with($groupId)
            ->willReturnCallback(static function (int $groupId) use ($configuration): bool {
                $database = $configuration->getDb();
                $prefix = Database::getTablePrefix();
                $database->query(sprintf(
                    'INSERT INTO %sfaquser_group (user_id, group_id) VALUES (1, %d)',
                    $prefix,
                    $groupId,
                ));

                return (bool) $database->query(sprintf(
                    'DELETE FROM %sfaqgroup WHERE group_id = %d',
                    $prefix,
                    $groupId,
                ));
            });
        new ReflectionProperty(MediumPermission::class, 'mediumRepository')->setValue($this->permission, $groups);

        self::assertTrue($this->permission->deleteGroup($groupId));
        self::assertSame([], $this->membershipRowsOf($groupId));
    }

    public function testAFailedFinalMembershipSweepFailsTheDeletion(): void
    {
        $groupId = $this->groupWithRightAndMember();
        $groups = $this
            ->getMockBuilder(MediumPermissionRepository::class)
            ->setConstructorArgs([$this->configuration])
            ->onlyMethods(['deleteGroupMemberships'])
            ->getMock();
        $groups
            ->expects($this->exactly(2))
            ->method('deleteGroupMemberships')
            ->with($groupId)
            ->willReturnOnConsecutiveCalls(true, false);
        new ReflectionProperty(MediumPermission::class, 'mediumRepository')->setValue($this->permission, $groups);

        self::assertFalse($this->permission->deleteGroup($groupId));
    }

    /**
     * A deletion whose final membership sweep failed leaves memberships of a group that no longer
     * exists. A group created later under the same id starts without them.
     */
    public function testANewGroupDoesNotInheritWhatADeletedGroupLeftBehind(): void
    {
        $leftBehindId = new MediumPermissionRepository($this->configuration)->nextGroupId();
        $database = $this->configuration->getDb();
        $prefix = Database::getTablePrefix();
        $rightId = $this->permission->getRightId(PermissionType::FAQ_ADD->value);
        $database->query(sprintf(
            'INSERT INTO %sfaquser_group (user_id, group_id) VALUES (1, %d)',
            $prefix,
            $leftBehindId,
        ));
        $database->query(sprintf(
            'INSERT INTO %sfaqgroup_right (group_id, right_id) VALUES (%d, %d)',
            $prefix,
            $leftBehindId,
            $rightId,
        ));

        $groupId = $this->permission->addGroup(['name' => 'Group ' . uniqid(), 'description' => '', 'auto_join' => 0]);

        self::assertSame($leftBehindId, $groupId);
        self::assertSame([], $this->membershipRowsOf($groupId));
        self::assertSame([], $this->permission->getGroupRights($groupId));
    }

    public function testNoGroupIsCreatedWhenTheLeftoversOfItsIdCannotBeRemoved(): void
    {
        $groups = $this
            ->getMockBuilder(MediumPermissionRepository::class)
            ->setConstructorArgs([$this->configuration])
            ->onlyMethods(['deleteGroupMemberships', 'addGroup'])
            ->getMock();
        $groups->method('deleteGroupMemberships')->willReturn(false);
        $groups->expects($this->never())->method('addGroup');
        new ReflectionProperty(MediumPermission::class, 'mediumRepository')->setValue($this->permission, $groups);

        self::assertSame(0, $this->permission->addGroup(['name' => 'Group ' . uniqid()]));
    }

    private function groupWithRightAndMember(): int
    {
        $groupId = $this->permission->addGroup(['name' => 'Group ' . uniqid(), 'description' => '', 'auto_join' => 0]);
        self::assertGreaterThan(0, $groupId);
        $rightId = $this->permission->getRightId(PermissionType::FAQ_ADD->value);
        self::assertTrue($this->permission->grantGroupRight($groupId, $rightId));
        self::assertTrue($this->permission->setCategoryRestrictions($groupId, $rightId, [1]));
        self::assertTrue($this->permission->addToGroup(1, $groupId));

        return $groupId;
    }

    /**
     * @return list<int>
     */
    private function membershipRowsOf(int $groupId): array
    {
        $database = $this->configuration->getDb();
        $result = $database->query(sprintf(
            'SELECT user_id FROM %sfaquser_group WHERE group_id = %d',
            Database::getTablePrefix(),
            $groupId,
        ));
        self::assertNotFalse($result);

        return array_map(static fn(object $row): int => (int) $row->user_id, $database->fetchAll($result) ?? []);
    }
}
