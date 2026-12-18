<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use InvalidArgumentException;
use Monolog\Logger;
use phpMyFAQ\Configuration;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(DatabasePluginContext::class)]
#[UsesNamespace('phpMyFAQ')]
final class DatabasePluginContextTest extends TestCase
{
    use TestDatabaseTrait;

    private Configuration $configuration;

    private Logger $logger;

    private DatabasePluginContext $context;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configuration = $this->createTestConfiguration();
        $this->logger = new Logger('plugin-test');
        $manifest = PluginManifest::fromArray([
            'name' => 'ReadingTime',
            'version' => '2.0.0',
            'phpmyfaq' => '>=4.3',
            'entry' => 'phpMyFAQ\\Plugin\\ReadingTime\\ReadingTimePlugin',
        ], '/srv/plugins/ReadingTime');
        $this->context = new DatabasePluginContext($this->configuration, $manifest, $this->logger);
    }

    public function testAnUnsetSettingIsNull(): void
    {
        $this->assertNull($this->context->setting('wordsPerMinute'));
    }

    public function testASettingIsStoredUnderThePluginPrefix(): void
    {
        $this->context->saveSetting('wordsPerMinute', '200');

        $this->assertSame('200', $this->context->setting('wordsPerMinute'));
        $this->assertSame('200', $this->configuration->get('plugin.reading-time.wordsPerMinute'));
    }

    public function testASettingIsOverwritten(): void
    {
        $this->context->saveSetting('wordsPerMinute', '200');
        $this->context->saveSetting('wordsPerMinute', '250');

        $this->assertSame('250', $this->context->setting('wordsPerMinute'));
    }

    public function testBooleanLookingValuesComeBackAsTheStringsThatWereSaved(): void
    {
        $this->context->saveSetting('enabled', 'true');
        $this->context->saveSetting('verbose', 'false');

        $this->assertSame('true', $this->context->setting('enabled'));
        $this->assertSame('false', $this->context->setting('verbose'));
    }

    public function testASettingSurvivesANewConfigurationObject(): void
    {
        $this->context->saveSetting('wordsPerMinute', '200');

        $reloaded = new Configuration($this->configuration->getDb());

        $this->assertSame('200', $reloaded->get('plugin.reading-time.wordsPerMinute'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidKeys(): iterable
    {
        yield 'empty' => [''];
        yield 'starts with a digit' => ['1st'];
        yield 'contains a blank' => ['words per minute'];
        yield 'contains a quote' => ["a'b"];
        yield 'too long' => [str_repeat('k', 65)];
    }

    #[DataProvider('invalidKeys')]
    public function testAnInvalidKeyIsRefused(string $key): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->context->saveSetting($key, 'value');
    }

    #[DataProvider('invalidKeys')]
    public function testAnInvalidKeyCannotBeRead(string $key): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->context->setting($key);
    }

    public function testItHandsOutTheLoggerAndThePluginDirectory(): void
    {
        $this->assertSame($this->logger, $this->context->logger());
        $this->assertSame('/srv/plugins/ReadingTime', $this->context->directory());
    }

    private function contextFor(string $name): DatabasePluginContext
    {
        $manifest = PluginManifest::fromArray([
            'name' => $name,
            'version' => '1.0.0',
            'phpmyfaq' => '>=4.3',
            'entry' => 'phpMyFAQ\\Plugin\\' . $name . '\\' . $name . 'Plugin',
        ], '/srv/plugins/' . $name);

        return new DatabasePluginContext($this->configuration, $manifest, $this->logger);
    }

    public function testAPluginWhoseSlugIsTheStartOfAnotherSeesNothingOfIt(): void
    {
        $faq = $this->contextFor('Faq');
        $faqtools = $this->contextFor('Faqtools');

        $faqtools->saveSetting('x', 'tools');
        $faq->saveSetting('tools.x', 'own');

        $this->assertNull($faq->setting('x'));
        $this->assertSame('tools', $faqtools->setting('x'));
        $this->assertSame('own', $faq->setting('tools.x'));
        $this->assertSame('own', $this->configuration->get('plugin.faq.tools.x'));
        $this->assertSame('tools', $this->configuration->get('plugin.faqtools.x'));
    }

    public function testKeysAreMatchedExactlyAndUnderscoreIsLiteral(): void
    {
        $this->context->saveSetting('axb', 'other');

        $this->assertNull($this->context->setting('a_b'));

        $this->context->saveSetting('a_b', 'own');

        $this->assertSame('own', $this->context->setting('a_b'));
        $this->assertSame('other', $this->context->setting('axb'));
        $this->assertSame('own', $this->configuration->get('plugin.reading-time.a_b'));
    }

    public function testPercentAndPathCharactersAreRefused(): void
    {
        foreach (['%', 'a%', '../main.language', 'a/b', "a\nb", 'a b'] as $key) {
            try {
                $this->context->saveSetting($key, 'value');
                $this->fail(sprintf('Key "%s" was accepted.', $key));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testACoreKeyIsNotReachableAndStaysUntouched(): void
    {
        $language = $this->configuration->get('main.language');

        $this->context->saveSetting('main.language', 'xx');

        $this->assertSame($language, $this->configuration->get('main.language'));
        $this->assertSame('xx', $this->configuration->get('plugin.reading-time.main.language'));
        $this->assertNull($this->context->setting('language'));
    }

    public function testTheLongestPossibleKeyFitsTheConfigurationColumn(): void
    {
        // the manifest limits "plugin.<slug>.<version>" to 50 characters, which bounds the slug
        $name = 'A' . str_repeat('a', 36);
        $context = $this->contextFor($name);
        $key = 'k' . str_repeat('x', 63);

        $context->saveSetting($key, 'v');

        $stored = 'plugin.' . PluginManifest::slugOf($name) . '.' . $key;
        $this->assertLessThanOrEqual(255, strlen($stored));
        $this->assertSame('v', $this->configuration->get($stored));
    }

    public function testAKeyWithATrailingNewlineIsRefusedAndNothingIsStored(): void
    {
        try {
            $this->context->saveSetting("abc\n", 'v');
            $this->fail('A key with a trailing newline was accepted.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->assertNull($this->configuration->get('plugin.reading-time.abc'));

        $this->expectException(InvalidArgumentException::class);
        $this->context->setting("abc\n");
    }

    public function testAValueIsTrimmedSoReadsAgreeBeforeAndAfterAReload(): void
    {
        $this->context->saveSetting('k', 'first');
        $this->context->saveSetting('k', ' x ');

        $this->assertSame('x', $this->context->setting('k'));

        $reloaded = new Configuration($this->configuration->getDb());
        $this->assertSame('x', $reloaded->get('plugin.reading-time.k'));
    }
}
