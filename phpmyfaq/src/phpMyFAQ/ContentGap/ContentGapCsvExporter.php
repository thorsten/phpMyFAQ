<?php

/**
 * Content gap CSV export.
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
 * @since     2026-12-07
 */

declare(strict_types=1);

namespace phpMyFAQ\ContentGap;

use phpMyFAQ\Enums\RatingFeedbackReason;

/**
 * Turns the three content gap lists into one CSV document, one section per list.
 */
final class ContentGapCsvExporter
{
    /**
     * @param list<ZeroResultSearch>   $searches
     * @param list<LowRatedFaq>        $faqs
     * @param list<UnansweredQuestion> $questions
     */
    public static function export(array $searches, array $faqs, array $questions): string
    {
        $rows = [['Searches without results'], ['Search term', 'Language', 'Count', 'Last searched']];
        foreach ($searches as $search) {
            $rows[] = [$search->searchTerm, $search->language, $search->count, $search->lastSearched];
        }

        $reasons = array_map(
            static fn(RatingFeedbackReason $reason): string => $reason->value,
            RatingFeedbackReason::cases(),
        );
        $rows[] = [];
        $rows[] = ['FAQs with the lowest helpfulness'];
        $rows[] = ['FAQ ID', 'Language', 'Question', 'Average rating', 'Votes', ...$reasons];
        foreach ($faqs as $faq) {
            $rows[] = [
                $faq->faqId,
                $faq->language,
                $faq->question,
                $faq->averageRating,
                $faq->votes,
                ...array_map(static fn(string $reason): int => $faq->reasons[$reason] ?? 0, $reasons),
            ];
        }

        $rows[] = [];
        $rows[] = ['Open questions without an answer'];
        $rows[] = ['ID', 'Language', 'Category ID', 'Question', 'Created'];
        foreach ($questions as $question) {
            $rows[] = [
                $question->id,
                $question->language,
                $question->categoryId,
                $question->question,
                $question->created,
            ];
        }

        $handle = fopen(filename: 'php://temp', mode: 'r+');
        foreach ($rows as $row) {
            fputcsv(
                $handle,
                array_map(self::guard(...), $row),
                separator: ',',
                enclosure: '"',
                escape: '',
                eol: PHP_EOL,
            );
        }

        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        return $content === false ? '' : $content;
    }

    /**
     * A cell that starts with =, +, -, @, tab or carriage return would run as a formula in a
     * spreadsheet. A leading apostrophe makes it plain text; numbers pass unchanged.
     */
    private static function guard(int|float|string $cell): string
    {
        if (!is_string($cell)) {
            return (string) $cell;
        }

        return preg_match('/^[=+\-@\t\r]/', $cell) === 1 ? "'" . $cell : $cell;
    }
}
