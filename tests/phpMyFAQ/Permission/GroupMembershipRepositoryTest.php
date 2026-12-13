<?php

declare(strict_types=1);

namespace phpMyFAQ\Permission;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(GroupMembershipRepository::class)]
#[UsesNamespace('phpMyFAQ')]
final class GroupMembershipRepositoryTest extends TestCase
{
    use TestDatabaseTrait;

    private Sqlite3 $dbHandle;

    private GroupMembershipRepository $repository;

    private MediumPermissionRepository $groups;

    protected function setUp(): void
    {
        $this->dbHandle = $this->connectToTestDatabaseCopy(new Sqlite3());
        $configuration = new Configuration($this->dbHandle);
        $this->repository = new GroupMembershipRepository($configuration);
        $this->groups = new MediumPermissionRepository($configuration);
    }

    public function testAnInvalidGroupIdIsRefused(): void
    {
        self::assertFalse($this->repository->removeMembershipsOfVanishedAccounts(0));
        self::assertFalse($this->repository->removeMembershipsOfVanishedAccounts(-1));
    }

    public function testOnlyTheMembershipsOfVanishedAccountsInTheGroupAreRemoved(): void
    {
        $groupId = $this->groups->nextGroupId();
        self::assertTrue($this->groups->addGroup([
            'name' => 'vanished',
            'description' => '',
            'auto_join' => 0,
        ], $groupId));
        $otherGroupId = $this->groups->nextGroupId();
        self::assertTrue($this->groups->addGroup([
            'name' => 'other',
            'description' => '',
            'auto_join' => 0,
        ], $otherGroupId));
        self::assertTrue($this->groups->addToGroup(1, $groupId));
        self::assertTrue($this->groups->addToGroup(987654, $groupId));
        self::assertTrue($this->groups->addToGroup(987654, $otherGroupId));

        self::assertTrue($this->repository->removeMembershipsOfVanishedAccounts($groupId));

        self::assertSame([1], $this->memberIdsOf($groupId));
        self::assertSame([987654], $this->memberIdsOf($otherGroupId));
    }

    /**
     * @return list<int>
     */
    private function memberIdsOf(int $groupId): array
    {
        $result = $this->dbHandle->query(sprintf(
            'SELECT user_id FROM faquser_group WHERE group_id = %d ORDER BY user_id',
            $groupId,
        ));

        return array_map(static fn(object $row): int => (int) $row->user_id, $this->dbHandle->fetchAll($result) ?? []);
    }

    public function testListGroupMembersTellsAFailedReadFromAnEmptyGroup(): void
    {
        $groupId = $this->groups->nextGroupId();
        self::assertTrue($this->groups->addGroup(['name' => 'listed', 'description' => '', 'auto_join' => 0], $groupId));

        self::assertSame([], $this->repository->listGroupMembers($groupId));
        self::assertNull($this->repository->listGroupMembers(0));

        self::assertTrue($this->groups->addToGroup(1, $groupId));
        self::assertTrue($this->groups->addToGroup(987654, $groupId));
        self::assertSame([1], $this->repository->listGroupMembers($groupId));

        self::assertNotFalse($this->dbHandle->query('ALTER TABLE faquser_group RENAME TO faquser_group_stored'));
        self::assertNull($this->repository->listGroupMembers($groupId));
        self::assertNotFalse($this->dbHandle->query('ALTER TABLE faquser_group_stored RENAME TO faquser_group'));
    }
}
