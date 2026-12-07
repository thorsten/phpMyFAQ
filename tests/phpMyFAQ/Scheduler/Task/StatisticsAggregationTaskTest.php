<?php

namespace phpMyFAQ\Scheduler\Task;

use Monolog\Logger;
use phpMyFAQ\Configuration;
use phpMyFAQ\Faq\Statistics;
use phpMyFAQ\Scheduler\TaskResult;
use phpMyFAQ\Translation;
use phpMyFAQ\Visits\DailyVisits;
use phpMyFAQ\Visits\DailyVisitsRepositoryInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

#[CoversClass(StatisticsAggregationTask::class)]
#[UsesClass(TaskResult::class)]
#[UsesClass(Translation::class)]
#[UsesClass(DailyVisits::class)]
class StatisticsAggregationTaskTest extends TestCase
{
    private ?Translation $savedTranslation = null;

    protected function setUp(): void
    {
        parent::setUp();

        $property = new ReflectionProperty(Translation::class, 'translation');
        $this->savedTranslation = $property->getValue();
        Translation::resetInstance();
    }

    protected function tearDown(): void
    {
        new ReflectionProperty(Translation::class, 'translation')->setValue(null, $this->savedTranslation);

        parent::tearDown();
    }

    public function testAggregateStatisticsReturnsFailureWhenExceptionThrown(): void
    {
        $configuration = $this->createConfigurationStub([]);

        $logger = $this->createMock(Logger::class);
        $logger
            ->expects($this->once())
            ->method('error')
            ->with($this->stringContains('statistics aggregation failed'), $this->arrayHasKey('message'));
        $configuration->method('getLogger')->willReturn($logger);

        $statistics = $this->createStub(Statistics::class);
        $statistics->method('totalFaqs')->willThrowException(new RuntimeException('Query failed'));

        $task = new StatisticsAggregationTask(
            $configuration,
            $this->createDailyVisits(),
            static fn(): Statistics => $statistics,
        );
        $result = $task->run();

        $this->assertFalse($result->success);
        $this->assertArrayHasKey('generatedAt', $result->details);
        $this->assertNull($result->details['totalFaqs']);
        $this->assertNull($result->details['totalVisits']);
        $this->assertSame('Query failed', $result->details['error']);
    }

    public function testStatisticsAreNotBuiltBeforeTheTaskRuns(): void
    {
        $built = false;
        $task = new StatisticsAggregationTask(
            $this->createConfigurationStub([]),
            $this->createDailyVisits(),
            function () use (&$built): Statistics {
                $built = true;

                return $this->createStub(Statistics::class);
            },
        );

        $this->assertFalse($built);

        $task->run();

        $this->assertTrue($built);
    }

    public function testRunWithoutARequestLanguageFallsBackToTheDefaultLanguage(): void
    {
        $statistics = $this->createStub(Statistics::class);
        $statistics->method('totalFaqs')->willReturn(7);

        $result = new StatisticsAggregationTask(
            $this->createConfigurationStub([]),
            $this->createDailyVisits(totalVisits: 3),
            static fn(): Statistics => $statistics,
        )->run();

        $this->assertTrue($result->success);
        $this->assertSame(7, $result->details['totalFaqs']);
        $this->assertSame(3, $result->details['totalVisits']);
        $this->assertSame('en', Translation::getInstance()->getCurrentLanguage());
    }

    public function testRunKeepsTheLanguageOfTheRequest(): void
    {
        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage(defaultLanguage: 'en')
            ->setCurrentLanguage(currentLanguage: 'de');

        new StatisticsAggregationTask(
            $this->createConfigurationStub([]),
            $this->createDailyVisits(),
            fn(): Statistics => $this->createStub(Statistics::class),
        )->run();

        $this->assertSame('de', Translation::getInstance()->getCurrentLanguage());
    }

    private function createDailyVisits(int $totalVisits = 0): DailyVisits
    {
        $repository = $this->createStub(DailyVisitsRepositoryInterface::class);
        $repository->method('countTotal')->willReturn($totalVisits);

        return new DailyVisits($repository);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createConfigurationStub(array $values): Configuration
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('get')->willReturnCallback(static fn(string $item): mixed => $values[$item] ?? null);

        return $configuration;
    }
}
