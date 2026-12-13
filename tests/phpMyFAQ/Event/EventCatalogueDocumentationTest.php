<?php

declare(strict_types=1);

namespace phpMyFAQ\Event;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

/**
 * docs/events.md is the contract plugin authors rely on. It has to list every event and every
 * payload field, and nothing that does not exist.
 */
#[CoversNamespace('phpMyFAQ\Event')]
#[UsesNamespace('phpMyFAQ')]
final class EventCatalogueDocumentationTest extends TestCase
{
    private const array NOT_COVERED = [
        'Category::updateParentCategory()',
        'Category::moveOwnership()',
        'News::activate()',
        'News::deactivate()',
        'CustomPage::activate()',
        'Question::reopen()',
    ];

    /**
     * @return iterable<string, array{DomainEvent}>
     */
    public static function events(): iterable
    {
        foreach (EventSamples::all() as $event) {
            yield $event->name() => [$event];
        }
    }

    private static function document(): string
    {
        $path = dirname(PMF_SRC_DIR, 2) . '/docs/events.md';
        $document = is_file($path) ? file_get_contents($path) : false;

        self::assertIsString($document, 'docs/events.md is missing.');

        return $document;
    }

    /**
     * The text below each "### `event.name`" heading, up to the next heading of any level.
     *
     * @return array<string, string>
     */
    private static function sections(): array
    {
        $sections = [];
        $current = null;

        foreach (explode("\n", self::document()) as $line) {
            if (preg_match('/^### `([^`]+)`\s*$/', $line, $match) === 1) {
                $current = $match[1];
                self::assertArrayNotHasKey($current, $sections, 'The event ' . $current . ' is documented twice.');
                $sections[$current] = '';
                continue;
            }

            if (str_starts_with($line, '#')) {
                $current = null;
                continue;
            }

            if ($current !== null) {
                $sections[$current] .= $line . "\n";
            }
        }

        return $sections;
    }

    /**
     * Every class below Event/<Domain>/ that has a NAME constant is an event, whether or not
     * EventSamples knows it.
     *
     * @return list<string>
     */
    private static function eventNamesInSource(): array
    {
        $names = [];
        foreach (glob(PMF_SRC_DIR . '/phpMyFAQ/Event/*/*.php') ?: [] as $file) {
            $source = (string) file_get_contents($file);
            if (preg_match("/public const string NAME = '([a-z_.]+)';/", $source, $match) === 1) {
                $names[] = $match[1];
            }
        }

        sort($names);

        return $names;
    }

    public function testEveryEventClassHasASample(): void
    {
        $sampled = array_map(static fn(DomainEvent $event): string => $event->name(), EventSamples::all());
        sort($sampled);

        $this->assertSame(self::eventNamesInSource(), $sampled);
    }

    public function testTheDocumentListsExactlyTheExistingEvents(): void
    {
        $existing = self::eventNamesInSource();
        $documented = array_keys(self::sections());
        sort($documented);

        $this->assertSame(
            [],
            array_values(array_diff($existing, $documented)),
            'An event class has no section in docs/events.md.',
        );
        $this->assertSame(
            [],
            array_values(array_diff($documented, $existing)),
            'docs/events.md documents an event that no class has.',
        );
    }

    #[DataProvider('events')]
    public function testThePayloadTableListsExactlyTheFieldsOfTheEvent(DomainEvent $event): void
    {
        $section = self::sections()[$event->name()] ?? '';
        preg_match_all('/^\| `([A-Za-z]+)` \| [^|]+ \| [^|]+ \|$/m', $section, $matches);

        $this->assertSame(
            array_keys($event->toArray()),
            $matches[1],
            'The payload table of ' . $event->name() . ' has to list the keys of toArray() in the same order.',
        );
    }

    public function testTheDocumentStatesTheDeliveryRules(): void
    {
        $document = self::document();

        $this->assertStringContainsString('AsynchronousSubscriber', $document);
        $this->assertStringContainsString('after the last successful write', $document);
        $this->assertStringContainsString('InvalidEventPayload', $document);
        $this->assertStringContainsString('## 19.3 Naming and versioning', $document);
    }

    public function testTheDocumentNamesTheWritePathsWithoutAnEvent(): void
    {
        $document = self::document();

        foreach (self::NOT_COVERED as $writePath) {
            $this->assertStringContainsString('`' . $writePath . '`', $document);
        }
    }
}
