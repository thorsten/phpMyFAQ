<?php

namespace phpMyFAQ\Queue;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(WorkerArguments::class)]
#[UsesClass(RunBudget::class)]
class WorkerArgumentsTest extends TestCase
{
    /**
     * @return array<string, array{list<string>, int, int, list<string>}>
     */
    public static function validArguments(): array
    {
        return [
            'nothing' => [[], 0, 0, []],
            'legacy max jobs' => [['25'], 25, 0, []],
            'legacy max jobs and queue' => [['25', 'mail'], 25, 0, ['mail']],
            'legacy empty queue' => [['0', ''], 0, 0, []],
            'options' => [['--queues=mail,export', '--max-jobs=10', '--time-limit=30'], 10, 30, ['mail', 'export']],
            'spaces in queue list' => [['--queues=mail, export ,'], 0, 0, ['mail', 'export']],
            'time limit only' => [['--time-limit=5'], 0, 5, []],
        ];
    }

    /**
     * @param list<string> $arguments
     * @param list<string> $queues
     */
    #[DataProvider('validArguments')]
    public function testParses(array $arguments, int $maxJobs, int $maxSeconds, array $queues): void
    {
        $budget = WorkerArguments::toBudget($arguments);

        $this->assertSame($maxJobs, $budget->maxJobs);
        $this->assertSame($maxSeconds, $budget->maxSeconds);
        $this->assertSame($queues, $budget->queues);
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function invalidArguments(): array
    {
        return [
            'unknown option' => [['--speed=fast']],
            'not a number' => [['--max-jobs=many']],
            'negative' => [['--time-limit=-3']],
            'option without value' => [['--queues']],
        ];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('invalidArguments')]
    public function testRejectsWithUsage(array $arguments): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Usage: php bin\/worker\.php/');

        WorkerArguments::toBudget($arguments);
    }
}
