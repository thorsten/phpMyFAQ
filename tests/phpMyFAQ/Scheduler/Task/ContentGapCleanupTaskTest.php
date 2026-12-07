<?php

declare(strict_types=1);

namespace phpMyFAQ\Scheduler\Task;

use phpMyFAQ\Configuration;
use phpMyFAQ\ContentGap\ContentGapRepository;
use phpMyFAQ\ContentGap\ContentGapService;
use phpMyFAQ\Scheduler\TaskResult;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

#[CoversClass(ContentGapCleanupTask::class)]
#[UsesClass(TaskResult::class)]
#[UsesNamespace('phpMyFAQ')]
final class ContentGapCleanupTaskTest extends TestCase
{
    use TestDatabaseTrait;

    private Configuration $configuration;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configuration = $this->createTestConfiguration();
        $db = $this->configuration->getDb();
        $db->query('DELETE FROM faqsearches');
        $db->query('DELETE FROM faqrating_feedback');
        $old = date('Y-m-d H:i:s', time() - 40 * 86_400);
        $recent = date('Y-m-d H:i:s', time() - 5 * 86_400);
        $db->query("INSERT INTO faqsearches (id, lang, searchterm, searchdate, results) VALUES (1, 'en', 'old gap', '{$old}', 0)");
        $db->query("INSERT INTO faqsearches (id, lang, searchterm, searchdate, results) VALUES (2, 'en', 'recent gap', '{$recent}', 0)");
        $db->query("INSERT INTO faqsearches (id, lang, searchterm, searchdate, results) VALUES (3, 'en', 'old hit', '{$old}', 3)");
        $db->query("INSERT INTO faqrating_feedback (id, faq_id, lang, reason, created) VALUES (1, 1, 'en', 'outdated', '{$old}')");
    }

    private function task(mixed $retentionDays): ContentGapCleanupTask
    {
        $property = new ReflectionProperty(Configuration::class, 'config');
        $config = $property->getValue($this->configuration);
        $config['main.contentGapRetentionDays'] = $retentionDays;
        $property->setValue($this->configuration, $config);

        return new ContentGapCleanupTask(
            $this->configuration,
            new ContentGapService(new ContentGapRepository($this->configuration)),
        );
    }

    private function searchRows(): int
    {
        $db = $this->configuration->getDb();

        return (int) $db->fetchObject($db->query('SELECT COUNT(*) AS number FROM faqsearches'))->number;
    }

    public function testDescribesItself(): void
    {
        $task = $this->task('30');

        $this->assertSame('content_gap_cleanup', $task->getName());
        $this->assertSame(86_400, $task->getIntervalSeconds());
    }

    public function testDeletesGapDataOlderThanTheRetention(): void
    {
        $result = $this->task('30')->run();

        $this->assertTrue($result->success);
        $this->assertSame(2, $result->details['deleted']);
        $this->assertSame(30, $result->details['retentionDays']);
        $this->assertSame(2, $this->searchRows());
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function disabledSettings(): array
    {
        return ['zero' => ['0'], 'missing' => [null], 'negative' => ['-5'], 'garbage' => ['forever']];
    }

    #[DataProvider('disabledSettings')]
    public function testKeepsEverythingWhenRetentionIsOff(mixed $setting): void
    {
        $result = $this->task($setting)->run();

        $this->assertTrue($result->success);
        $this->assertSame(0, $result->details['deleted']);
        $this->assertSame(3, $this->searchRows());
    }

    public function testReportsFailureWhenTheDatabaseRejectsTheCleanup(): void
    {
        $this->configuration->getDb()->query('DROP TABLE faqrating_feedback');

        $result = $this->task('30')->run();

        $this->assertFalse($result->success);
        $this->assertSame(30, $result->details['retentionDays']);
    }
}
