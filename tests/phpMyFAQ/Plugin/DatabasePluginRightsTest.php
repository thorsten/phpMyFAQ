<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use phpMyFAQ\Configuration;
use phpMyFAQ\Permission\BasicPermission;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(DatabasePluginRights::class)]
#[UsesNamespace('phpMyFAQ')]
final class DatabasePluginRightsTest extends TestCase
{
    use TestDatabaseTrait;

    private Configuration $configuration;

    private BasicPermission $permission;

    private DatabasePluginRights $rights;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configuration = $this->createTestConfiguration();
        $this->permission = new BasicPermission($this->configuration);
        $this->rights = new DatabasePluginRights($this->permission);
    }

    private function rows(string $table, int $rightId): int
    {
        $db = $this->configuration->getDb();
        $row = $db->fetchObject($db->query(sprintf(
            'SELECT COUNT(*) AS cnt FROM %s WHERE right_id = %d',
            $table,
            $rightId,
        )));

        return (int) $row->cnt;
    }

    public function testAPermissionBecomesARight(): void
    {
        $this->assertTrue($this->rights->add(new PluginPermission(
            'reading-time',
            'manage',
            'Manage the reading time',
        )));

        $this->assertGreaterThan(0, $this->permission->getRightId('plugin.reading-time.manage'));
    }

    public function testAddingAnExistingRightSucceedsWithoutASecondRow(): void
    {
        $this->rights->add(new PluginPermission('reading-time', 'manage'));
        $rightId = $this->permission->getRightId('plugin.reading-time.manage');

        $this->assertTrue($this->rights->add(new PluginPermission('reading-time', 'manage')));

        $this->assertSame($rightId, $this->permission->getRightId('plugin.reading-time.manage'));
        $this->assertSame(1, $this->rows('faqright', $rightId));
    }

    public function testRemovingAPluginRemovesItsRightsAndEveryGrantOfThem(): void
    {
        $this->rights->add(new PluginPermission('reading-time', 'manage'));
        $this->rights->add(new PluginPermission('reading-time', 'view'));
        $this->rights->add(new PluginPermission('reading-time-pro', 'manage'));
        $this->rights->add(new PluginPermission('readingtime', 'manage'));
        $manage = $this->permission->getRightId('plugin.reading-time.manage');
        $view = $this->permission->getRightId('plugin.reading-time.view');
        $other = $this->permission->getRightId('plugin.reading-time-pro.manage');
        $glued = $this->permission->getRightId('plugin.readingtime.manage');
        $db = $this->configuration->getDb();
        $db->query(sprintf('INSERT INTO faquser_right (user_id, right_id) VALUES (1, %d)', $manage));
        $db->query(sprintf(
            "INSERT INTO faquser_right_language (user_id, right_id, language) VALUES (1, %d, 'en')",
            $manage,
        ));
        $db->query(sprintf('INSERT INTO faqgroup_right (group_id, right_id) VALUES (1, %d)', $view));
        $db->query(sprintf(
            'INSERT INTO faqgroup_right_category (group_id, right_id, category_id) VALUES (1, %d, 1)',
            $view,
        ));
        $db->query(sprintf(
            "INSERT INTO faqgroup_right_language (group_id, right_id, language) VALUES (1, %d, 'en')",
            $view,
        ));
        $db->query(sprintf('INSERT INTO faquser_right (user_id, right_id) VALUES (1, %d)', $other));
        $db->query(sprintf('INSERT INTO faquser_right (user_id, right_id) VALUES (1, %d)', $glued));

        $this->assertTrue($this->rights->removeAllOf('reading-time'));

        $this->assertSame(0, $this->permission->getRightId('plugin.reading-time.manage'));
        $this->assertSame(0, $this->permission->getRightId('plugin.reading-time.view'));
        foreach (['faquser_right', 'faquser_right_language'] as $table) {
            $this->assertSame(0, $this->rows($table, $manage), $table);
        }
        foreach (['faqgroup_right', 'faqgroup_right_category', 'faqgroup_right_language'] as $table) {
            $this->assertSame(0, $this->rows($table, $view), $table);
        }
        $this->assertSame($other, $this->permission->getRightId('plugin.reading-time-pro.manage'));
        $this->assertSame(1, $this->rows('faquser_right', $other));
        $this->assertSame($glued, $this->permission->getRightId('plugin.readingtime.manage'));
        $this->assertSame(1, $this->rows('faquser_right', $glued));
    }

    public function testRemovingAPluginWithoutRightsSucceeds(): void
    {
        $this->assertTrue($this->rights->removeAllOf('reading-time'));
    }

    public function testCoreRightsAreNeverRemoved(): void
    {
        $coreRights = count($this->permission->getAllRightsData());

        $this->assertFalse($this->rights->removeAllOf(''));

        $this->assertCount($coreRights, $this->permission->getAllRightsData());
    }

    private function throwingConfiguration(): Configuration
    {
        $databaseDriver = $this->createStub(\phpMyFAQ\Database\DatabaseDriver::class);
        $databaseDriver->method('escape')->willReturnArgument(0);
        $databaseDriver->method('query')->willThrowException(new \phpMyFAQ\Core\Exception('SQLSTATE[HY000]: failed'));
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($databaseDriver);

        return $configuration;
    }

    public function testAThrowingDriverMakesBothOperationsReportFailure(): void
    {
        $rights = new DatabasePluginRights(new BasicPermission($this->throwingConfiguration()));

        $this->assertFalse($rights->add(new PluginPermission('reading-time', 'manage')));
        $this->assertFalse($rights->removeAllOf('reading-time'));
    }
}
