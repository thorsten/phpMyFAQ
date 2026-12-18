<?php

declare(strict_types=1);

namespace phpMyFAQ\Event\DispatchSites;

use phpMyFAQ\Event\EventSamples;
use phpMyFAQ\Event\InvalidEventPayload;
use phpMyFAQ\Event\Search\SearchPerformed;
use phpMyFAQ\Search;
use phpMyFAQ\Search\SearchEvents;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;

#[CoversClass(Search::class)]
#[CoversClass(SearchEvents::class)]
#[UsesNamespace('phpMyFAQ')]
final class SearchEventsTest extends DispatchSiteTestCase
{
    private Search $search;

    protected function setUp(): void
    {
        parent::setUp();

        $this->search = new Search($this->configuration);
    }

    public function testALoggedSearchDispatchesSearchPerformed(): void
    {
        $this->search->logSearchTerm('reset <password>', 3, 2);

        $events = $this->events->of(SearchPerformed::class);
        $this->assertCount(1, $events);
        $this->assertSame('reset <password>', $events[0]->searchTerm);
        $this->assertSame('en', $events[0]->language);
        $this->assertSame(3, $events[0]->resultCount);
        $this->assertSame(2, $events[0]->categoryId);
    }

    public function testAFailedSearchInAllCategoriesHasNoResultCountAndNoCategory(): void
    {
        $this->search->logSearchTerm('reset password', null, 0);

        $events = $this->events->of(SearchPerformed::class);
        $this->assertCount(1, $events);
        $this->assertNull($events[0]->resultCount);
        $this->assertNull($events[0]->categoryId);
    }

    public function testANegativeResultCountIsReportedAsZero(): void
    {
        $this->search->logSearchTerm('reset password', -4);

        $this->assertSame(0, $this->events->of(SearchPerformed::class)[0]->resultCount);
    }

    public function testAnEmptySearchTermDispatchesNothing(): void
    {
        $this->search->logSearchTerm('');

        $this->assertSame([], $this->events->all());
    }

    public function testASearchThatCouldNotBeLoggedDispatchesNothing(): void
    {
        $this->breakColumn('faqsearches', 'searchterm');

        $this->search->logSearchTerm('reset password', 3);

        $this->assertSame([], $this->events->all());
    }

    public function testTheEventKeepsNullsThroughTheRoundTrip(): void
    {
        $event = new SearchPerformed('reset password', 'en', null, null);

        $restored = SearchPerformed::fromArray($event->toArray());

        $this->assertNull($restored->resultCount);
        $this->assertNull($restored->categoryId);
    }

    public function testAMissingNullableKeyIsRejected(): void
    {
        $payload = EventSamples::all()[array_key_last(EventSamples::all())]->toArray();
        unset($payload['categoryId']);

        $this->expectException(InvalidEventPayload::class);
        $this->expectExceptionMessage('"categoryId"');

        SearchPerformed::fromArray($payload);
    }

    public function testANullableKeyOfTheWrongTypeIsRejected(): void
    {
        $payload = new SearchPerformed('reset password', 'en', 3, null)->toArray();
        $payload['resultCount'] = 'three';

        $this->expectException(InvalidEventPayload::class);
        $this->expectExceptionMessage('"resultCount"');

        SearchPerformed::fromArray($payload);
    }
}
