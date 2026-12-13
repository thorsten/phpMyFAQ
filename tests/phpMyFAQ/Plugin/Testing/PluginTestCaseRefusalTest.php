<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\Testing;

use phpMyFAQ\Plugin\PluginRegistrations;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(PluginTestCase::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginTestCaseRefusalTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedSubscribers(): iterable
    {
        yield 'template subscriber on an unknown point' => [
            'RefusesUnknownPoint',
            '"template.does_not_exist" is not a template extension point',
        ];
        yield 'domain subscriber on a template point' => [
            'RefusesDomainOnTemplatePoint',
            '"template.page.footer" is a template extension point',
        ];
        yield 'non-public listener method' => ['RefusesPrivateListener', 'is not a public method'];
    }

    #[DataProvider('refusedSubscribers')]
    public function testASubscriberProductionRefusesFailsTheTest(string $fixture, string $reason): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage($reason);

        $harness = self::harness($fixture);

        try {
            $harness->registered();
        } finally {
            $harness->finish();
        }
    }

    public function testItRegistersOneLoaderEvenWhenAskedTwice(): void
    {
        $harness = self::harness('TestingFixture');
        $before = count(spl_autoload_functions());

        $first = $harness->registered();
        $afterFirst = count(spl_autoload_functions());
        $second = $harness->registered();

        $this->assertSame($before + 1, $afterFirst);
        $this->assertCount($afterFirst, spl_autoload_functions());
        $this->assertSame($first, $second);
        $harness->finish();
    }

    public function testTheLoaderIsGoneAfterTearDown(): void
    {
        $harness = self::harness('TestingFixture');
        $before = count(spl_autoload_functions());
        $harness->registered();

        $harness->finish();

        $this->assertCount($before, spl_autoload_functions());
    }

    public function testItDoesNotLoadAFileOutsideThePluginDirectory(): void
    {
        $harness = self::harness('TestingFixture');
        $harness->registered();

        // class_exists() never autoloads such a name, so call the loaders as a hostile autoload request would
        foreach (spl_autoload_functions() as $loader) {
            $loader('phpMyFAQ\Plugin\TestingFixture\..\..\TraversalMarker');
        }
        $harness->finish();

        $this->assertFalse(defined('PMF_TRAVERSAL_MARKER_LOADED'));
    }

    private static function harness(string $fixture): object
    {
        $harness = new class('registered') extends PluginTestCase {
            public static string $file = '';

            protected function manifestFile(): string
            {
                return self::$file;
            }

            public function registered(): PluginRegistrations
            {
                return $this->registrations();
            }

            public function finish(): void
            {
                $this->tearDown();
            }
        };
        $harness::$file = PMF_TEST_DIR . '/fixtures/plugins/' . $fixture . '/plugin.json';

        return $harness;
    }
}
