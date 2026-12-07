<?php

declare(strict_types=1);

namespace phpMyFAQ\ContentGap;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ContentGapFilter::class)]
final class ContentGapFilterTest extends TestCase
{
    public function testDefaultsToAnUnfilteredViewOfFiftyRows(): void
    {
        $filter = new ContentGapFilter();

        $this->assertNull($filter->language);
        $this->assertNull($filter->categoryId);
        $this->assertNull($filter->from);
        $this->assertNull($filter->to);
        $this->assertSame(50, $filter->limit);
    }

    public function testFromQueryReadsAllParameters(): void
    {
        $filter = ContentGapFilter::fromQuery([
            'language' => 'pt_br',
            'category' => '4',
            'from' => '2026-11-01',
            'to' => '2026-11-30',
            'limit' => '10',
        ]);

        $this->assertSame('pt_br', $filter->language);
        $this->assertSame(4, $filter->categoryId);
        $this->assertSame('2026-11-01 00:00:00', $filter->from?->format('Y-m-d H:i:s'));
        // "to" covers the whole day
        $this->assertSame('2026-11-30 23:59:59', $filter->to?->format('Y-m-d H:i:s'));
        $this->assertSame(10, $filter->limit);
    }

    public function testFromQueryTreatsEmptyStringsAsAbsent(): void
    {
        $filter = ContentGapFilter::fromQuery(['language' => '', 'category' => '', 'from' => '', 'to' => '', 'limit' => '']);

        $this->assertEquals(new ContentGapFilter(), $filter);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidQueries(): iterable
    {
        yield 'language with markup' => [['language' => '<en>'], 'language'];
        yield 'language too long' => [['language' => 'english'], 'language'];
        yield 'category not numeric' => [['category' => 'abc'], 'category'];
        yield 'category zero' => [['category' => '0'], 'category'];
        yield 'from not a date' => [['from' => 'yesterday'], 'from'];
        yield 'impossible date' => [['to' => '2026-02-31'], 'to'];
        yield 'from after to' => [['from' => '2026-12-02', 'to' => '2026-12-01'], 'from'];
        yield 'limit zero' => [['limit' => '0'], 'limit'];
        yield 'limit too large' => [['limit' => '501'], 'limit'];
        yield 'array instead of string' => [['language' => ['en']], 'language'];
    }

    /**
     * @param array<string, mixed> $query
     */
    #[DataProvider('invalidQueries')]
    public function testInvalidInputIsRejectedNamingTheParameter(array $query, string $parameter): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/' . $parameter . '/i');

        ContentGapFilter::fromQuery($query);
    }

    public function testConstructorRejectsFromAfterTo(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ContentGapFilter(from: new DateTimeImmutable('2026-12-02'), to: new DateTimeImmutable('2026-12-01'));
    }

    public function testTheLanguageIsLowerCased(): void
    {
        $this->assertSame('en', new ContentGapFilter(language: 'EN')->language);
        $this->assertSame('pt_br', ContentGapFilter::fromQuery(['language' => 'PT_BR'])->language);
    }
}
