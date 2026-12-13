<?php

declare(strict_types=1);

namespace phpMyFAQ\Event\DispatchSites;

use phpMyFAQ\Configuration;
use phpMyFAQ\Event\EventRecorder;
use phpMyFAQ\Language;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\Translation;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;

/**
 * A write path under test, on a private copy of the SQLite test database, with every domain event
 * recorded.
 */
abstract class DispatchSiteTestCase extends TestCase
{
    use TestDatabaseTrait;

    protected Configuration $configuration;

    protected EventRecorder $events;

    protected function setUp(): void
    {
        parent::setUp();

        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();
        Language::$language = 'en';

        $this->configuration = $this->createTestConfiguration();
        $this->configuration->set('security.permLevel', 'basic');
        $this->configuration->set('search.enableElasticsearch', false);

        $language = new Language($this->configuration, $this->createStub(Session::class));
        $language->setLanguageFromConfiguration('en');
        $this->configuration->setLanguage($language);

        $this->events = new EventRecorder();
        $this->events->attachTo($this->configuration);
    }

    protected function tearDown(): void
    {
        Language::$language = '';

        parent::tearDown();
    }

    /**
     * Makes every statement that names the column fail, while the table and nextId() keep working.
     */
    protected function breakColumn(string $table, string $column): void
    {
        $renamed = $this->configuration
            ->getDb()
            ->query(sprintf('ALTER TABLE %s RENAME COLUMN %s TO %s_gone', $table, $column, $column));

        $this->assertNotFalse($renamed, sprintf('The test could not rename %s.%s.', $table, $column));
    }

    protected function dropTable(string $table): void
    {
        $dropped = $this->configuration->getDb()->query(sprintf('DROP TABLE %s', $table));

        $this->assertNotFalse($dropped, sprintf('The test could not drop the table %s.', $table));
    }
}
