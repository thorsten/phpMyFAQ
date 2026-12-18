<?php

declare(strict_types=1);

namespace phpMyFAQ\Widget;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(WidgetFaqRepository::class)]
#[UsesNamespace('phpMyFAQ')]
final class WidgetFaqRepositoryTest extends TestCase
{
    use TestDatabaseTrait;

    private Configuration $configuration;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuration = $this->createTestConfiguration();

        $db = $this->configuration->getDb();
        $db->query(sprintf('DELETE FROM %sfaqvisits', Database::getTablePrefix()));
        foreach ([[901, 'en', 5], [902, 'en', 50], [903, 'de', 500], [904, 'en', 20]] as [$id, $lang, $visits]) {
            $db->query(sprintf(
                "INSERT INTO %sfaqvisits (id, lang, visits, last_visit) VALUES (%d, '%s', %d, %d)",
                Database::getTablePrefix(),
                $id,
                $lang,
                $visits,
                time(),
            ));
        }
    }

    public function testReturnsTheIdsOfOneLanguageByVisitsDescending(): void
    {
        $this->assertSame(
            [902, 904, 901],
            new WidgetFaqRepository($this->configuration)->fetchMostVisitedFaqIds('en', 10),
        );
    }

    public function testHonoursTheLimit(): void
    {
        $this->assertSame([902, 904], new WidgetFaqRepository($this->configuration)->fetchMostVisitedFaqIds('en', 2));
    }

    public function testTheOffsetSkipsToTheNextBatch(): void
    {
        $this->assertSame([901], new WidgetFaqRepository($this->configuration)->fetchMostVisitedFaqIds('en', 2, 2));
    }

    public function testALanguageWithoutVisitsYieldsNothing(): void
    {
        $this->assertSame([], new WidgetFaqRepository($this->configuration)->fetchMostVisitedFaqIds('fr', 10));
    }

    public function testTheLanguageIsEscaped(): void
    {
        $this->assertSame(
            [],
            new WidgetFaqRepository($this->configuration)->fetchMostVisitedFaqIds("en' OR '1'='1", 10),
        );
    }
}
