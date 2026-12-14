<?php

namespace phpMyFAQ\Core;

use ErrorException;
use Exception;
use phpMyFAQ\Environment;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

#[AllowMockObjectsWithoutExpectations]
class ErrorTest extends TestCase
{
    private int $originalErrorReporting;
    private string $originalLogErrors;
    private string $originalErrorLog;
    private bool $originalDebugMode;

    protected function setUp(): void
    {
        $this->originalErrorReporting = error_reporting();
        $this->originalLogErrors = ini_get('log_errors');
        $this->originalErrorLog = ini_get('error_log');
        $this->originalDebugMode = Environment::isDebugMode();

        error_reporting(E_ALL);
    }

    protected function tearDown(): void
    {
        error_reporting($this->originalErrorReporting);
        ini_set('log_errors', $this->originalLogErrors);
        ini_set('error_log', $this->originalErrorLog);
        $this->setDebugMode($this->originalDebugMode);
    }

    private function setDebugMode(bool $debugMode): void
    {
        $reflectionProperty = new ReflectionProperty(Environment::class, 'debugMode');
        $reflectionProperty->setValue(null, $debugMode);
    }

    public function testErrorHandlerThrowsExceptionWhenErrorReportingIsEnabled(): void
    {
        $level = E_NOTICE;
        $message = 'Undefined variable: x';
        $filename = 'test.php';
        $line = 10;

        error_reporting(E_ALL);

        $this->expectException(ErrorException::class);
        $this->expectExceptionMessage($message);

        Error::errorHandler($level, $message, $filename, $line);
    }

    /**
     * @throws ErrorException
     */
    public function testErrorHandlerDoesNotThrowExceptionWhenErrorReportingIsDisabled(): void
    {
        $level = E_NOTICE;
        $message = 'Undefined variable: x';
        $filename = 'test.php';
        $line = 10;

        error_reporting(0);

        Error::errorHandler($level, $message, $filename, $line);

        $this->assertTrue(true);
    }

    public function testErrorHandlerUsesCorrectFilenameInDebugMode(): void
    {
        if (!method_exists(Environment::class, 'isDebugMode')) {
            $this->markTestSkipped('Environment::isDebugMode method not available');
        }

        $level = E_WARNING;
        $message = 'Test warning';
        $filename = '/path/to/test.php';
        $line = 15;

        try {
            Error::errorHandler($level, $message, $filename, $line);
            $this->fail('Expected ErrorException was not thrown');
        } catch (ErrorException $exception) {
            $expectedFilename = Environment::isDebugMode() ? $filename : basename($filename);
            $this->assertSame($expectedFilename, $exception->getFile());
            $this->assertSame($level, $exception->getSeverity());
            $this->assertSame($line, $exception->getLine());
            $this->assertSame(0, $exception->getCode());
        }
    }

    public function testErrorHandlerWithDifferentErrorLevels(): void
    {
        $errorLevelsThatThrow = [
            E_ERROR,
            E_WARNING,
            E_NOTICE,
            E_USER_ERROR,
            E_USER_WARNING,
            E_USER_NOTICE,
            E_RECOVERABLE_ERROR,
        ];

        foreach ($errorLevelsThatThrow as $level) {
            try {
                Error::errorHandler($level, 'Test message', 'test.php', 1);
                $this->fail("Expected ErrorException was not thrown for level: $level");
            } catch (ErrorException $exception) {
                $this->assertSame($level, $exception->getSeverity());
            }
        }

        // Deprecation warnings should not throw exceptions
        ini_set('log_errors', '0');
        Error::errorHandler(E_DEPRECATED, 'Test deprecated', 'test.php', 1);
        Error::errorHandler(E_USER_DEPRECATED, 'Test user deprecated', 'test.php', 1);
        $this->assertTrue(true); // If we reach here, no exception was thrown
    }

    /**
     * @throws ErrorException
     */
    public function testErrorHandlerDoesNotThrowExceptionForDeprecations(): void
    {
        ini_set('log_errors', '0');

        Error::errorHandler(E_DEPRECATED, 'Deprecated feature', 'test.php', 1);
        Error::errorHandler(
            E_USER_DEPRECATED,
            'Since twig/twig 3.27: Using the "macro" tag outside the root of a template is deprecated',
            'test.php',
            1,
        );

        $this->assertTrue(true);
    }

    /**
     * @throws ErrorException
     */
    public function testErrorHandlerLogsDeprecationsWhenLogErrorsIsEnabled(): void
    {
        ini_set('log_errors', '1');

        $logFile = tempnam(sys_get_temp_dir(), 'phpunit_error_log');
        ini_set('error_log', $logFile);

        try {
            Error::errorHandler(E_USER_DEPRECATED, 'Deprecated feature', 'test.php', 42);

            $logContent = file_get_contents($logFile);
            $this->assertStringContainsString(
                'phpMyFAQ Deprecation: Deprecated feature in test.php on line 42',
                $logContent,
            );
        } finally {
            if (file_exists($logFile)) {
                unlink($logFile);
            }
        }
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testExceptionHandlerSets404ResponseCode(): void
    {
        $exception = new Exception('Not found', 404);

        ini_set('log_errors', '0');

        $this->expectOutputRegex('/The requested page could not be found\./');

        Error::exceptionHandler($exception);

        $this->assertSame(404, http_response_code());
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testExceptionHandlerSets500ResponseCodeForNon404Errors(): void
    {
        $exception = new Exception('Test error', 200);

        ini_set('log_errors', '0');
        $this->setDebugMode(true);

        $this->expectOutputRegex('/phpMyFAQ Fatal error/');

        Error::exceptionHandler($exception);

        $this->assertSame(500, http_response_code());
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testExceptionHandlerOutputContainsExpectedElementsInDebugMode(): void
    {
        $exception = new Exception("Test message with <script>alert('xss')</script>", 500);

        ini_set('log_errors', '0');
        $this->setDebugMode(true);

        ob_start();
        Error::exceptionHandler($exception);
        $output = ob_get_clean();

        $this->assertStringContainsString('<h1>phpMyFAQ Fatal error</h1>', $output);
        $this->assertStringContainsString("Uncaught exception: 'Exception'", $output);
        $this->assertStringContainsString("Message: '", $output);
        $this->assertStringContainsString('Stack trace:', $output);
        $this->assertStringContainsString("Thrown in '", $output);
        $this->assertStringContainsString('on line ', $output);

        $this->assertStringNotContainsString('<script>', $output);
        $this->assertStringContainsString('&lt;script&gt;', $output);
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testExceptionHandlerHidesDetailsOutsideDebugMode(): void
    {
        $exception = new Exception('Secret database password in message', 500);

        ini_set('log_errors', '0');
        $this->setDebugMode(false);

        ob_start();
        Error::exceptionHandler($exception);
        $output = ob_get_clean();

        $this->assertSame(500, http_response_code());
        $this->assertStringNotContainsString('Secret database password', $output);
        $this->assertStringNotContainsString('Stack trace', $output);
        $this->assertStringNotContainsString(__FILE__, $output);
        $this->assertStringNotContainsString('Uncaught exception', $output);
        $this->assertStringContainsString('internal error', $output);
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testExceptionHandlerLogsFullDetailsOutsideDebugMode(): void
    {
        ini_set('log_errors', '1');
        $this->setDebugMode(false);

        $logFile = tempnam(sys_get_temp_dir(), 'phpunit_error_log');
        ini_set('error_log', $logFile);

        $exception = new Exception('Secret details for the log only', 500);

        try {
            ob_start();
            Error::exceptionHandler($exception);
            $output = ob_get_clean();

            $logContent = file_get_contents($logFile);
            $this->assertStringContainsString('Secret details for the log only', $logContent);
            $this->assertStringContainsString(__FILE__, $logContent);
            $this->assertStringContainsString('Stack trace:', $logContent);
            $this->assertStringNotContainsString('Secret details for the log only', $output);
        } finally {
            if (file_exists($logFile)) {
                unlink($logFile);
            }
        }
    }

    /**
     * Regression test for an exception raised after the response was sent, e.g. during
     * session_write_close() at shutdown: http_response_code() must not be called once
     * the headers are out, otherwise its warning becomes a second uncaught ErrorException.
     * headers_sent() can only become true in a separate CLI process without output buffering.
     */
    public function testExceptionHandlerDoesNotCascadeWhenHeadersAreAlreadySent(): void
    {
        $fixture = PMF_TEST_DIR . '/fixtures/exception-handler-headers-sent.php';

        exec(sprintf('%s %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg($fixture)), $outputLines, $exitCode);
        $output = implode("\n", $outputLines);

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('page output', $output);
        $this->assertStringContainsString('An internal error occurred.', $output);
        $this->assertStringContainsString('HANDLER RETURNED', $output);
        $this->assertStringNotContainsString('headers already sent', $output);
        $this->assertStringNotContainsString('Uncaught ErrorException', $output);
        $this->assertStringNotContainsString('late failure', $output);
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testExceptionHandlerWithCustomException(): void
    {
        $customException = new class('Custom error message', 123) extends Exception {
            // Custom exception class for testing
        };

        ini_set('log_errors', '0');
        $this->setDebugMode(true);

        $this->expectOutputRegex('/Custom error message/');

        Error::exceptionHandler($customException);

        $this->assertSame(500, http_response_code());
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testExceptionHandlerLogsErrorWhenLogErrorsIsEnabled(): void
    {
        ini_set('log_errors', '1');

        $logFile = tempnam(sys_get_temp_dir(), 'phpunit_error_log');
        ini_set('error_log', $logFile);

        $exception = new Exception('Test log message', 500);

        try {
            ob_start();
            Error::exceptionHandler($exception);
            ob_get_contents();
            ob_end_clean();

            $this->assertFileExists($logFile);
            $logContent = file_get_contents($logFile);
            $this->assertStringContainsString('phpMyFAQ Exception', $logContent);
            $this->assertStringContainsString('Test log message', $logContent);
            $this->assertStringContainsString('Stack trace:', $logContent);
        } finally {
            if (file_exists($logFile)) {
                unlink($logFile);
            }
        }
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testExceptionHandlerDoesNotLogWhenLogErrorsIsDisabled(): void
    {
        ini_set('log_errors', '0');

        $logFile = tempnam(sys_get_temp_dir(), 'phpunit_error_log');
        ini_set('error_log', $logFile);

        file_put_contents($logFile, '');

        $exception = new Exception('Test message', 500);

        try {
            ob_start();
            Error::exceptionHandler($exception);
            ob_get_contents();
            ob_end_clean();

            $logContent = file_get_contents($logFile);
            $this->assertEmpty($logContent);
        } finally {
            if (file_exists($logFile)) {
                unlink($logFile);
            }
        }
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testExceptionHandlerWithErrorException(): void
    {
        $errorException = new ErrorException('Test error exception', 0, E_ERROR, 'test.php', 42);

        ini_set('log_errors', '0');
        $this->setDebugMode(true);

        $this->expectOutputRegex('/Test error exception/');

        Error::exceptionHandler($errorException);

        $this->assertSame(500, http_response_code());
    }

    /**
     * The template engine may itself be the cause of the fatal error. The error page is rendered from a
     * template directory that has gone missing for the request, and the fixed minimal page is sent instead.
     */
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testExceptionHandlerFallsBackToTheFixedPageWhenTheErrorTemplateCannotBeRendered(): void
    {
        ini_set('log_errors', '0');
        $this->setDebugMode(false);

        // Load every class involved first: no file may be included while the wrapper is in place.
        ob_start();
        Error::exceptionHandler(new Exception('Warm-up', 500));
        ob_end_clean();
        clearstatcache();

        MissingErrorTemplatesWrapper::$hiddenPath = PMF_ROOT_DIR . '/assets/templates/error';
        stream_wrapper_unregister('file');
        stream_wrapper_register('file', MissingErrorTemplatesWrapper::class);
        try {
            ob_start();
            Error::exceptionHandler(new Exception('Template engine is down', 500));
            $output = (string) ob_get_clean();
        } finally {
            stream_wrapper_restore('file');
        }

        $this->assertSame(500, http_response_code());
        $this->assertStringContainsString('<h1>phpMyFAQ</h1><p>An internal error occurred.</p>', $output);
        $this->assertStringNotContainsString('Service Unavailable', $output);
    }
}

/**
 * Stand-in for the file stream wrapper that denies the existence of one directory.
 */
final class MissingErrorTemplatesWrapper
{
    public static string $hiddenPath = '';

    /** @var resource|null */
    public $context;

    /**
     * @return array<int|string, int>|false
     */
    public function url_stat(string $path, int $flags): array|false
    {
        if (str_starts_with($path, self::$hiddenPath)) {
            return false;
        }

        stream_wrapper_restore('file');
        try {
            return $flags & STREAM_URL_STAT_LINK ? @lstat($path) : @stat($path);
        } finally {
            stream_wrapper_unregister('file');
            stream_wrapper_register('file', self::class);
        }
    }
}
