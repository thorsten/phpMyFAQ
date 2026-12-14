<?php

/**
 * Test class for PluginTwigExtension.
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
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\HttpFoundation\Session\Session;
use Twig\Extension\AbstractExtension;

class PluginTwigExtensionTest extends TestCase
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
        $this->assertInstanceOf(AbstractExtension::class, new PluginTwigExtension());
    }

    public function testTriggerPluginEventReturnsString(): void
    {
        $result = PluginTwigExtension::triggerPluginEvent('test.event');
        $this->assertIsString($result);
    }

    public function testTriggerPluginEventWithDataReturnsString(): void
    {
        $result = PluginTwigExtension::triggerPluginEvent('test.event', ['key' => 'value']);
        $this->assertIsString($result);
    }

    public function testTriggerPluginEventWithNullDataReturnsString(): void
    {
        $result = PluginTwigExtension::triggerPluginEvent('test.event', null);
        $this->assertIsString($result);
    }

    public function testWithoutActivePluginsEveryExtensionPointRendersNothing(): void
    {
        foreach (\phpMyFAQ\Plugin\TemplateExtensionPoint::cases() as $point) {
            $this->assertSame('', PluginTwigExtension::triggerPluginEvent($point->value));
        }
    }

    public function testOnlyTheKnownExtensionPointsAreRendered(): void
    {
        $dispatcher = Configuration::getConfigurationInstance()->getEventDispatcher();
        $listener = static function (\phpMyFAQ\Plugin\PluginEvent $event): void {
            $event->setOutput('<p>rendered</p>');
        };
        $dispatcher->addListener('template.page.footer', $listener);
        $dispatcher->addListener('user.login', $listener);

        try {
            $this->assertSame('<p>rendered</p>', PluginTwigExtension::triggerPluginEvent('template.page.footer'));
            $this->assertSame('', PluginTwigExtension::triggerPluginEvent('user.login'));
            $this->assertSame('', PluginTwigExtension::triggerPluginEvent(''));
        } finally {
            // The Configuration is a singleton that later tests of this process share
            $dispatcher->removeListener('template.page.footer', $listener);
            $dispatcher->removeListener('user.login', $listener);
        }
    }

    public function testWithoutAConfigurationNothingIsRenderedAndNothingThrows(): void
    {
        new ReflectionClass(Configuration::class)->getProperty('configuration')->setValue(null, null);

        $this->assertSame('', PluginTwigExtension::triggerPluginEvent('template.page.footer'));
    }
}
