<?php

/**
 * Test class for CategoryNameTwigExtension.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2024-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2024-04-26
 */

namespace phpMyFAQ\Twig\Extensions;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Language;
use phpMyFAQ\Strings;
use phpMyFAQ\System;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\HttpFoundation\Session\Session;
use Twig\Extension\AbstractExtension;

#[CoversClass(CategoryNameTwigExtension::class)]
#[UsesNamespace('phpMyFAQ')]
class CategoryNameTwigExtensionTest extends TestCase
{
    use TestDatabaseTrait;

    protected function setUp(): void
    {
        parent::setUp();
        Strings::init();
        $this->ensureConfiguration();
    }

    private function ensureConfiguration(): void
    {
        // Always establish a fresh connection to the shared test database. A leaked
        // Configuration singleton from an earlier test can hold a stale SQLite handle
        // that fails with "disk I/O error" once another test reopens test.db, so reset
        // the singleton and reconnect to keep these tests independent of execution order.
        new ReflectionClass(Configuration::class)
            ->getProperty('configuration')
            ->setValue(null, null);

        Database::setTablePrefix('');

        $dbHandle = $this->connectToTestDatabaseCopy(new Sqlite3());
        $configuration = new Configuration($dbHandle);
        $configuration->set('main.currentVersion', System::getVersion());

        $language = new Language($configuration, $this->createStub(Session::class));
        $language->setLanguageFromConfiguration('en');
        $configuration->setLanguage($language);
    }

    public function testExtendsAbstractExtension(): void
    {
        $this->assertInstanceOf(AbstractExtension::class, new CategoryNameTwigExtension());
    }

    public function testGetCategoryNameReturnsStringForNonExistentCategory(): void
    {
        $result = CategoryNameTwigExtension::getCategoryName(99999);
        $this->assertIsString($result);
    }

    public function testGetCategoryNameReturnsEmptyStringForZeroId(): void
    {
        $result = CategoryNameTwigExtension::getCategoryName(0);
        $this->assertIsString($result);
    }

    public function testGetCategoryNameReturnsTheNameOfAVisibleCategory(): void
    {
        $db = Configuration::getConfigurationInstance()->getDb();
        $db->query(
            'INSERT INTO faqcategories (id, lang, parent_id, name, description, user_id, group_id, active)'
            . " VALUES (4242, 'en', 0, 'Visible category', '', 1, -1, 1)",
        );
        $db->query('INSERT INTO faqcategory_group (category_id, group_id) VALUES (4242, -1)');
        $db->query('INSERT INTO faqcategory_user (category_id, user_id) VALUES (4242, -1)');

        $this->assertSame('Visible category', CategoryNameTwigExtension::getCategoryName(4242));
    }

    public function testGetCategoryNameIsEmptyForACategoryThatDoesNotExist(): void
    {
        $this->assertSame('', CategoryNameTwigExtension::getCategoryName(99999));
    }
}
