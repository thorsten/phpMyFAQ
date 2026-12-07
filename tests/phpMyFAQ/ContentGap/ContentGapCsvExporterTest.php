<?php

declare(strict_types=1);

namespace phpMyFAQ\ContentGap;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ContentGapCsvExporter::class)]
#[UsesClass(ZeroResultSearch::class)]
#[UsesClass(LowRatedFaq::class)]
#[UsesClass(UnansweredQuestion::class)]
final class ContentGapCsvExporterTest extends TestCase
{
    private const array REASONS = ['outdated' => 2, 'incomplete' => 0, 'hard_to_understand' => 1, 'did_not_answer' => 0];

    /**
     * @return list<list<string|null>>
     */
    private function parse(string $csv): array
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $csv);
        rewind($handle);
        $rows = [];
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $rows[] = $row;
        }
        fclose($handle);

        return $rows;
    }

    public function testExportsOneSectionPerList(): void
    {
        $rows = $this->parse(ContentGapCsvExporter::export(
            [new ZeroResultSearch('sso, saml', 'en', 3, '2026-12-01 10:00:00')],
            [new LowRatedFaq(7, 'en', 'How do I "log in"?', 1.5, 2, self::REASONS)],
            [new UnansweredQuestion(4, 'de', 2, 'Wie exportiere ich?', '20261201100000')],
        ));

        $this->assertSame(['Searches without results'], $rows[0]);
        $this->assertSame(['Search term', 'Language', 'Count', 'Last searched'], $rows[1]);
        $this->assertSame(['sso, saml', 'en', '3', '2026-12-01 10:00:00'], $rows[2]);
        $this->assertContains(
            ['7', 'en', 'How do I "log in"?', '1.5', '2', '2', '0', '1', '0'],
            $rows,
        );
        $this->assertContains(['4', 'de', '2', 'Wie exportiere ich?', '20261201100000'], $rows);
    }

    public function testCellsThatLookLikeFormulasAreQuoted(): void
    {
        $csv = ContentGapCsvExporter::export(
            [new ZeroResultSearch('=HYPERLINK("http://evil.example","x")', 'en', 1, '2026-12-01 10:00:00')],
            [],
            [new UnansweredQuestion(1, 'en', 1, '@SUM(A1:A9)', '20261201100000')],
        );

        $rows = $this->parse($csv);
        foreach ($rows as $row) {
            foreach ($row as $cell) {
                $this->assertDoesNotMatchRegularExpression('/^[=+\-@\t\r]/', (string) $cell);
            }
        }
        $this->assertSame("'=HYPERLINK(\"http://evil.example\",\"x\")", $rows[2][0]);
    }

    public function testOrdinaryTextWithDashesAndPlusSignsIsUntouched(): void
    {
        $rows = $this->parse(ContentGapCsvExporter::export(
            [new ZeroResultSearch('c++ e-mail', 'en', 1, '2026-12-01 10:00:00')],
            [],
            [],
        ));

        $this->assertSame(['c++ e-mail', 'en', '1', '2026-12-01 10:00:00'], $rows[2]);
    }

    public function testEmptyListsStillProduceHeaders(): void
    {
        $rows = $this->parse(ContentGapCsvExporter::export([], [], []));

        $this->assertContains(['Search term', 'Language', 'Count', 'Last searched'], $rows);
        $this->assertContains(['ID', 'Language', 'Category ID', 'Question', 'Created'], $rows);
    }
}
