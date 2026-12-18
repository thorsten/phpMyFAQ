<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(PluginOutput::class)]
final class PluginOutputTest extends TestCase
{
    public function testOutputIsDiscardedAndCounted(): void
    {
        $handler = new TestHandler();
        $level = ob_get_level();

        $this->expectOutputString('');
        $result = PluginOutput::discard('Demo', new Logger('t', [$handler]), static function (): int {
            echo 'four';

            return 42;
        });

        $this->assertSame(42, $result);
        $this->assertSame($level, ob_get_level());
        $this->assertSame(4, $handler->getRecords()[0]->context['bytes']);
    }

    /**
     * A buffer the plugin opened without the "removable" flag cannot be closed: discard() must stop,
     * warn and return, with or without an error handler that throws. It runs in a child process
     * that is killed after a fixed time, so a regression fails instead of hanging the suite.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testANonRemovableBufferOfThePluginEndsTheCleanUp(bool $throwingErrorHandler): void
    {
        $script = tempnam(sys_get_temp_dir(), 'pmf-output-');
        file_put_contents($script, sprintf(<<<'PHP'
            <?php
            require %s;
            if (%s) {
                set_error_handler(static function (int $severity, string $message): never {
                    throw new \ErrorException($message, 0, $severity);
                });
            }
            $handler = new \Monolog\Handler\TestHandler();
            try {
                \phpMyFAQ\Plugin\PluginOutput::discard('Demo', new \Monolog\Logger('t', [$handler]), static function (): void {
                    ob_start(null, 0, PHP_OUTPUT_HANDLER_STDFLAGS & ~PHP_OUTPUT_HANDLER_REMOVABLE);
                    echo 'stuck';
                });
                fwrite(STDERR, 'returned' . ($handler->hasWarningThatContains('could not be removed') ? ' warned' : '') . "\n");
            } catch (\Throwable $throwable) {
                fwrite(STDERR, 'threw ' . $throwable::class . "\n");
            }
            PHP, var_export(dirname(__DIR__, 3) . '/phpmyfaq/src/libs/autoload.php', true), $throwingErrorHandler ? 'true' : 'false'));

        $process = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $deadline = microtime(true) + 10;
        while (proc_get_status($process)['running'] && microtime(true) < $deadline) {
            usleep(50_000);
        }

        $running = proc_get_status($process)['running'];
        if ($running) {
            proc_terminate($process, 9);
        }

        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        unlink($script);

        $this->assertFalse($running, 'discard() did not return within 10 seconds.');
        $this->assertSame("returned warned\n", $stderr);
    }

    public function testAnOutputHandlerOfThePluginThatThrowsEndsTheCleanUpAndIsLogged(): void
    {
        $handler = new TestHandler();
        $level = ob_get_level();

        PluginOutput::discard('Demo', new Logger('t', [$handler]), static function (): void {
            ob_start(static function (): never {
                throw new \RuntimeException('handler failed');
            });
            echo 'x';
        });

        while (ob_get_level() > $level) {
            ob_end_clean();
        }

        $this->assertTrue($handler->hasWarningThatContains('could not be removed'));
    }

    public function testABufferOfTheCallerThatThePluginClosedIsOpenedAgain(): void
    {
        $handler = new TestHandler();
        ob_start();
        $level = ob_get_level();

        try {
            PluginOutput::discard('Demo', new Logger('t', [$handler]), static function (): void {
                ob_start();
                echo 'dropped';
                ob_end_clean();
                // the buffer discard() opened, then the buffer of the caller
                ob_end_clean();
                ob_end_clean();
            });

            $this->assertSame($level, ob_get_level());
        } finally {
            while (ob_get_level() >= $level) {
                ob_end_clean();
            }
        }
    }

    /**
     * A buffer that ob_end_clean() refuses to close ends the clean-up. A buffer PHPUnit could still remove
     * afterwards cannot be made to refuse, so ob_end_clean() of this namespace is replaced below (PHP prefers
     * it to the global one) by a stand-in that refuses while armed.
     */
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testABufferThatRefusesToBeClosedEndsTheCleanUpAndIsLogged(): void
    {
        $handler = new TestHandler();
        $level = ob_get_level();

        PluginOutput::discard('Demo', new Logger('t', [$handler]), static function (): void {
            ob_start();
            echo 'refused';
            RefusingBuffer::$refuse = true;
        });
        RefusingBuffer::$refuse = false;

        try {
            $this->assertSame($level + 2, ob_get_level());
            $this->assertTrue($handler->hasWarningThatContains('could not be removed'));
            $this->assertFalse($handler->hasWarningThatContains('Plugin output was discarded'));
        } finally {
            \ob_end_clean();
            \ob_end_clean();
        }
    }
}

/**
 * Whether the stand-in for ob_end_clean() refuses to close the buffer.
 */
final class RefusingBuffer
{
    public static bool $refuse = false;
}

function ob_end_clean(): bool
{
    return RefusingBuffer::$refuse ? false : \ob_end_clean();
}
