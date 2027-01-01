<?php

/**
 * The files of the skeleton that phpmyfaq:plugin:create writes.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use InvalidArgumentException;
use JsonException;
use stdClass;

/**
 * A skeleton exists only for a name that PluginManifest accepts and an author that is safe to write.
 * The name is the only value that reaches PHP code, namespaces and file names, and it is limited to
 * what PluginManifest::NAME_PATTERN allows. The author is written to plugin.json only, through
 * json_encode(), and never into a PHP file.
 */
final readonly class PluginSkeleton
{
    public const string FIRST_VERSION = '0.1.0';

    public const int AUTHOR_MAX_LENGTH = 200;

    private const string NAME_MARKER = '__NAME__';

    private const string SLUG_MARKER = '__SLUG__';

    private function __construct(
        public string $name,
        public string $slug,
        public string $author,
    ) {
    }

    /**
     * @throws InvalidManifest when the name is not a valid plugin name
     * @throws InvalidArgumentException when the author cannot be written safely
     */
    public static function forName(string $name, string $author = 'Your name'): self
    {
        // The manifest rules decide: pattern, reserved names, and the length of the migration key
        PluginManifest::fromArray(self::manifestData($name, $author, []), '/' . $name);

        if (preg_match('/^[^\p{Cc}\p{Cf}\p{Zl}\p{Zp}]{0,' . self::AUTHOR_MAX_LENGTH . '}$/Du', $author) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'The author must be valid UTF-8 text of at most %d characters without control characters.',
                self::AUTHOR_MAX_LENGTH,
            ));
        }

        return new self($name, PluginManifest::slugOf($name), $author);
    }

    /**
     * @return array<string, string> relative path => contents, without plugin.json
     */
    public function files(): array
    {
        return [
            $this->name . 'Plugin.php' => $this->render(self::ENTRY_CLASS),
            $this->name . 'Subscriber.php' => $this->render(self::SUBSCRIBER_CLASS),
            'tests/' . $this->name . 'PluginTest.php' => $this->render(self::TEST_CLASS),
            'translations/language_en.php' => $this->render(self::TRANSLATION_FILE),
        ];
    }

    /**
     * @param array<string, string> $hashes the "files" block: PluginFileHashes::compute() of the written files
     * @throws JsonException
     */
    public function manifest(array $hashes): string
    {
        return json_encode(array_replace(self::manifestData($this->name, $this->author, $hashes), [
            'requires' => new stdClass(),
        ]), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * @param array<string, string> $hashes
     * @return array<string, mixed>
     */
    private static function manifestData(string $name, string $author, array $hashes): array
    {
        return [
            'name' => $name,
            'version' => self::FIRST_VERSION,
            'description' => 'Describe what ' . $name . ' does.',
            'author' => $author,
            'phpmyfaq' => '>=4.3 <5.0',
            'entry' => 'phpMyFAQ\\Plugin\\' . $name . '\\' . $name . 'Plugin',
            'requires' => [],
            'capabilities' => ['subscribers', 'translations'],
            'files' => $hashes,
        ];
    }

    private function render(string $template): string
    {
        return strtr($template, [self::NAME_MARKER => $this->name, self::SLUG_MARKER => $this->slug]);
    }

    private const string ENTRY_CLASS = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace phpMyFAQ\Plugin\__NAME__;

        use phpMyFAQ\Plugin\Plugin;
        use phpMyFAQ\Plugin\PluginRegistrar;

        /**
         * Entry class of the __NAME__ plugin. Everything the plugin adds to phpMyFAQ is registered here.
         * A call needs the matching capability in plugin.json, see docs/plugins.md.
         */
        final class __NAME__Plugin implements Plugin
        {
            public function register(PluginRegistrar $registrar): void
            {
                $registrar->addTranslations('translations');
                $registrar->addSubscriber(new __NAME__Subscriber());
            }
        }

        PHP;

    private const string SUBSCRIBER_CLASS = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace phpMyFAQ\Plugin\__NAME__;

        use phpMyFAQ\Plugin\PluginEvent;
        use phpMyFAQ\Plugin\TemplateExtensionSubscriber;
        use phpMyFAQ\Translation;

        /**
         * Renders the template point "__SLUG__.example". Add
         *
         *     {{ phpMyFAQPlugin('__SLUG__.example', 'World') | raw }}
         *
         * to a Twig template, or listen to a point phpMyFAQ triggers itself, for example
         * \phpMyFAQ\Plugin\TemplateExtensionPoint::FaqBeforeAnswer->value.
         *
         * To react to a domain event such as \phpMyFAQ\Event\Faq\FaqCreated::NAME, write a second
         * subscriber that implements EventSubscriberInterface without TemplateExtensionSubscriber;
         * docs/events.md lists all events.
         */
        final readonly class __NAME__Subscriber implements TemplateExtensionSubscriber
        {
            private const string GREETING = 'plugin.__SLUG__.greeting';

            public static function getSubscribedEvents(): array
            {
                return ['__SLUG__.example' => 'onExample'];
            }

            public function onExample(PluginEvent $event): void
            {
                $data = $event->getData();
                if (!is_scalar($data)) {
                    return;
                }

                $greeting = Translation::getString(self::GREETING);

                // A key without translation shows as the key itself, so a missing text is easy to spot
                // The output of a listener is printed raw: escape everything the plugin did not write itself
                $event->setOutput(sprintf(
                    '%s, %s!',
                    self::escape($greeting !== '' ? $greeting : self::GREETING),
                    self::escape((string) $data),
                ));
            }

            private static function escape(string $text): string
            {
                return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        PHP;

    private const string TEST_CLASS = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace phpMyFAQ\Plugin\__NAME__\Tests;

        use phpMyFAQ\Plugin\Testing\PluginTestCase;
        use PHPUnit\Framework\Attributes\CoversNothing;

        /**
         * PluginTestCase does not load translations: these tests see the fallback, which is the
         * translation key. The translation file is covered by the lifecycle of the installed plugin.
         */
        #[CoversNothing]
        final class __NAME__PluginTest extends PluginTestCase
        {
            protected function manifestFile(): string
            {
                return dirname(__DIR__) . '/plugin.json';
            }

            public function testItRegistersItsSubscriber(): void
            {
                $this->assertCount(1, $this->registrations()->subscribers);
            }

            public function testTheExampleTemplatePointGreets(): void
            {
                $this->assertSame('plugin.__SLUG__.greeting, World!', $this->triggerTemplatePoint('__SLUG__.example', 'World'));
            }

            public function testMarkupInTheDataIsEscaped(): void
            {
                $this->assertSame(
                    'plugin.__SLUG__.greeting, &lt;b&gt;&quot;x&quot;&lt;/b&gt;!',
                    $this->triggerTemplatePoint('__SLUG__.example', '<b>"x"</b>'),
                );
            }

            public function testDataThatIsNoScalarRendersNothing(): void
            {
                $this->assertSame('', $this->triggerTemplatePoint('__SLUG__.example', ['<b>']));
                $this->assertSame('', $this->triggerTemplatePoint('__SLUG__.example'));
            }
        }

        PHP;

    private const string TRANSLATION_FILE = <<<'PHP'
        <?php

        /**
         * English translation of the __NAME__ plugin. Read a key with
         * Translation::getString('plugin.__SLUG__.<key>').
         */

        $PMF_LANG['greeting'] = 'Hello';

        PHP;
}
