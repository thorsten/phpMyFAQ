<?php

/**
 * SQL statements of the content gap analytics.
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

use DateTimeImmutable;
use DateTimeInterface;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Enums\RatingFeedbackReason;
use phpMyFAQ\Faq\QueryHelper;
use phpMyFAQ\Faq\StatusScope;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * Every SQL statement of the content gap analytics. Dates are compared against literals
 * formatted in PHP, so the statements are the same on all supported databases; only the
 * row limit differs for SQL Server.
 */
final readonly class ContentGapRepository
{
    private const string DATE_FORMAT = 'Y-m-d H:i:s';

    /** faqquestions.created is a "YmdHis" string */
    private const string QUESTION_DATE_FORMAT = 'YmdHis';

    /** How often addFeedback() tries to insert before it gives up */
    private const int INSERT_ATTEMPTS = 3;

    public function __construct(
        private Configuration $configuration,
    ) {
    }

    /**
     * @return list<ZeroResultSearch>
     */
    public function findZeroResultSearches(ContentGapFilter $filter): array
    {
        $conditions = ['results = 0'];
        if ($filter->language !== null) {
            $conditions[] = sprintf("lang = '%s'", $this->configuration->getDb()->escape($filter->language));
        }

        if ($filter->categoryId !== null) {
            $conditions[] = sprintf('category_id = %d', $filter->categoryId);
        }

        $conditions = [...$conditions, ...$this->dateConditions('searchdate', $filter, self::DATE_FORMAT)];

        $query = sprintf(
            'SELECT searchterm, lang, COUNT(*) AS number, MAX(searchdate) AS last_searched FROM %sfaqsearches '
            . 'WHERE %s GROUP BY searchterm, lang ORDER BY number DESC, last_searched DESC %s',
            Database::getTablePrefix(),
            implode(' AND ', $conditions),
            $this->limitClause($filter->limit),
        );

        return array_map(
            static fn(stdClass $row): ZeroResultSearch => new ZeroResultSearch(
                // Search::logSearchTerm() stores the term HTML-encoded
                htmlspecialchars_decode((string) $row->searchterm, ENT_QUOTES | ENT_HTML5),
                (string) $row->lang,
                (int) $row->number,
                self::formatTimestamp($row->last_searched),
            ),
            $this->fetchRows($query, 'zero-result searches'),
        );
    }

    /**
     * Published FAQs that have votes, worst average first. faqvoting keeps one aggregated row per
     * FAQ (vote = sum of stars, usr = number of votes) without a per-vote date, so the time
     * range of the filter cannot apply here. Only FAQs the requester may read are listed: the
     * record ACL and the FAQ read right apply as in Faq\Statistics, and so does the publication
     * window, so a scheduled or expired FAQ is not disclosed.
     *
     * @return list<array{faqId: int, language: string, question: string, averageRating: float, votes: int}>
     */
    public function findLowestRatedFaqs(ContentGapFilter $filter, QueryHelper $requester): array
    {
        $prefix = Database::getTablePrefix();
        $conditions = ['fv.usr > 0'];
        if ($filter->language !== null) {
            $conditions[] = sprintf("fd.lang = '%s'", $this->configuration->getDb()->escape($filter->language));
        }

        if ($filter->categoryId !== null) {
            $conditions[] = sprintf(
                'EXISTS (SELECT 1 FROM %sfaqcategoryrelations fcr WHERE fcr.record_id = fd.id '
                . 'AND fcr.record_lang = fd.lang AND fcr.category_id = %d)',
                $prefix,
                $filter->categoryId,
            );
        }

        $query = sprintf(
            'SELECT fd.id AS id, fd.lang AS lang, fd.thema AS question, (fv.vote * 1.0 / fv.usr) AS average, '
            . 'fv.usr AS votes FROM %sfaqvoting fv INNER JOIN %sfaqdata fd ON fd.id = fv.artikel '
            . 'WHERE %s%s %s%s ORDER BY average ASC, votes DESC, fd.id ASC %s',
            $prefix,
            $prefix,
            implode(' AND ', $conditions),
            StatusScope::visibleToReaders()->toSqlFragment('fd'),
            $requester->queryPermissionExistsAll($this->configuration->get(item: 'security.permLevel') !== 'basic'),
            $requester->queryReadScope(),
            $this->limitClause($filter->limit),
        );

        return array_map(
            static fn(stdClass $row): array => [
                'faqId' => (int) $row->id,
                'language' => (string) $row->lang,
                'question' => trim((string) $row->question),
                'averageRating' => round(is_numeric($row->average) ? (float) $row->average : 0.0, precision: 2),
                'votes' => (int) $row->votes,
            ],
            $this->fetchRows($query, 'lowest-rated FAQs'),
        );
    }

    /**
     * @param list<int> $faqIds
     * @return array<string, array<string, int>> reason counts keyed by "<faqId>:<language>"
     */
    public function countFeedbackReasons(array $faqIds, ContentGapFilter $filter): array
    {
        if ($faqIds === []) {
            return [];
        }

        $conditions = [sprintf('faq_id IN (%s)', implode(', ', array_map(intval(...), $faqIds)))];
        $conditions = [...$conditions, ...$this->dateConditions('created', $filter, self::DATE_FORMAT)];

        $query = sprintf(
            'SELECT faq_id, lang, reason, COUNT(*) AS number FROM %sfaqrating_feedback WHERE %s '
            . 'GROUP BY faq_id, lang, reason',
            Database::getTablePrefix(),
            implode(' AND ', $conditions),
        );

        $counts = [];
        foreach ($this->fetchRows($query, 'feedback reason counts') as $row) {
            $counts[self::feedbackKey((int) $row->faq_id, (string) $row->lang)][(string) $row->reason] =
                (int) $row->number;
        }

        return $counts;
    }

    public static function feedbackKey(int $faqId, string $language): string
    {
        return $faqId . ':' . $language;
    }

    /**
     * The latest comments of each FAQ, newest first, read with one query for all FAQs.
     *
     * @param list<array{int, string}> $faqs FAQ id and language pairs
     * @return array<string, list<string>> at most $limit comments keyed by "<faqId>:<language>"
     */
    public function findFeedbackComments(array $faqs, int $limit): array
    {
        if ($faqs === []) {
            return [];
        }

        $requested = [];
        foreach ($faqs as [$faqId, $language]) {
            $requested[self::feedbackKey($faqId, $language)] = true;
        }

        // A comment is among the latest $limit of its FAQ when fewer than $limit newer ones exist.
        // The query matches on the FAQ id alone; other languages of a listed id are dropped below.
        $table = Database::getTablePrefix() . 'faqrating_feedback';
        $query = sprintf(
            'SELECT f.faq_id, f.lang, f.comment FROM %s f WHERE f.comment IS NOT NULL AND f.faq_id IN (%s) '
            . 'AND (SELECT COUNT(*) FROM %s n WHERE n.faq_id = f.faq_id AND n.lang = f.lang '
            . 'AND n.comment IS NOT NULL AND (n.created > f.created OR (n.created = f.created AND n.id > f.id))) < %d '
            . 'ORDER BY f.created DESC, f.id DESC',
            $table,
            implode(', ', array_map(intval(...), array_column($faqs, 0))),
            $table,
            $limit,
        );

        $comments = [];
        foreach ($this->fetchRows($query, 'feedback comments') as $row) {
            $key = self::feedbackKey((int) $row->faq_id, (string) $row->lang);
            if (!array_key_exists($key, $requested)) {
                continue;
            }

            $comments[$key][] = (string) $row->comment;
        }

        return $comments;
    }

    /**
     * @return list<UnansweredQuestion>
     */
    public function findUnansweredQuestions(ContentGapFilter $filter): array
    {
        $conditions = ['answer_id = 0'];
        if ($filter->language !== null) {
            $conditions[] = sprintf("lang = '%s'", $this->configuration->getDb()->escape($filter->language));
        }

        if ($filter->categoryId !== null) {
            $conditions[] = sprintf('category_id = %d', $filter->categoryId);
        }

        $conditions = [...$conditions, ...$this->dateConditions('created', $filter, self::QUESTION_DATE_FORMAT)];

        $query = sprintf(
            'SELECT id, lang, category_id, question, created FROM %sfaqquestions WHERE %s ORDER BY created DESC, id DESC %s',
            Database::getTablePrefix(),
            implode(' AND ', $conditions),
            $this->limitClause($filter->limit),
        );

        return array_map(
            static fn(stdClass $row): UnansweredQuestion => new UnansweredQuestion(
                (int) $row->id,
                (string) $row->lang,
                (int) $row->category_id,
                (string) $row->question,
                (string) $row->created,
            ),
            $this->fetchRows($query, 'unanswered questions'),
        );
    }

    /**
     * The id comes from nextId(), so two visitors submitting at the same moment can be given the
     * same one and the later INSERT hits the primary key. It is repeated with a fresh id.
     *
     * @throws RuntimeException if the feedback could not be stored
     */
    public function addFeedback(int $faqId, string $language, RatingFeedbackReason $reason, ?string $comment): void
    {
        $db = $this->configuration->getDb();
        $table = Database::getTablePrefix() . 'faqrating_feedback';

        for ($attempt = 1; $attempt <= self::INSERT_ATTEMPTS; $attempt++) {
            try {
                $stored = $db->query(sprintf(
                    "INSERT INTO %s (id, faq_id, lang, reason, comment, created) VALUES (%d, %d, '%s', '%s', %s, '%s')",
                    $table,
                    $db->nextId($table, 'id'),
                    $faqId,
                    $db->escape($language),
                    $db->escape($reason->value),
                    $comment === null ? 'NULL' : "'" . $db->escape($comment) . "'",
                    new DateTimeImmutable()->format(self::DATE_FORMAT),
                ));
            } catch (Throwable $throwable) {
                // Some drivers throw instead of returning false; the last failure is the caller's.
                if ($attempt === self::INSERT_ATTEMPTS) {
                    throw $throwable;
                }

                continue;
            }

            if ($stored !== false) {
                return;
            }
        }

        throw new RuntimeException('Storing the rating feedback failed: ' . $db->error());
    }

    /**
     * Deletes searches without results, all of them or those before the given time. Searches
     * with results and searches with an unknown result count are never touched.
     *
     * @throws RuntimeException if the database rejects the statement
     */
    public function deleteZeroResultSearches(?DateTimeImmutable $before = null): int
    {
        $db = $this->configuration->getDb();
        $result = $db->query(sprintf(
            'DELETE FROM %sfaqsearches WHERE results = 0%s',
            Database::getTablePrefix(),
            $before === null ? '' : sprintf(" AND searchdate < '%s'", $before->format(self::DATE_FORMAT)),
        ));
        if ($result === false) {
            throw new RuntimeException('Deleting content gap data failed: ' . $db->error());
        }

        return $db->affectedRows();
    }

    /**
     * @throws RuntimeException if the database rejects the statement
     */
    public function deleteFeedback(?DateTimeImmutable $before = null): int
    {
        $db = $this->configuration->getDb();
        $result = $db->query(sprintf(
            'DELETE FROM %sfaqrating_feedback%s',
            Database::getTablePrefix(),
            $before === null ? '' : sprintf(" WHERE created < '%s'", $before->format(self::DATE_FORMAT)),
        ));
        if ($result === false) {
            throw new RuntimeException('Deleting content gap data failed: ' . $db->error());
        }

        return $db->affectedRows();
    }

    /**
     * @return list<string>
     */
    private function dateConditions(string $column, ContentGapFilter $filter, string $format): array
    {
        $conditions = [];
        if ($filter->from !== null) {
            $conditions[] = sprintf("%s >= '%s'", $column, $filter->from->format($format));
        }

        if ($filter->to !== null) {
            $conditions[] = sprintf("%s <= '%s'", $column, $filter->to->format($format));
        }

        return $conditions;
    }

    private function limitClause(int $limit): string
    {
        return match (Database::getType()) {
            'sqlsrv', 'pdo_sqlsrv' => sprintf('OFFSET 0 ROWS FETCH NEXT %d ROWS ONLY', $limit),
            default => sprintf('LIMIT %d', $limit),
        };
    }

    /**
     * The drivers return timestamps as DateTime objects (sqlsrv), as 'Y-m-d H:i:s.000' (PDO SQL Server)
     * or as 'Y-m-d H:i:s'; callers get the last form.
     */
    private static function formatTimestamp(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format(self::DATE_FORMAT);
        }

        return substr(is_scalar($value) ? (string) $value : '', offset: 0, length: 19);
    }

    /**
     * @return list<stdClass>
     * @throws RuntimeException if the database rejects the query
     */
    private function fetchRows(string $query, string $list): array
    {
        $db = $this->configuration->getDb();
        $result = $db->query($query);
        if ($result === false) {
            throw new RuntimeException(sprintf('Reading the content gap list "%s" failed: %s', $list, $db->error()));
        }

        $rows = [];
        while (true) {
            $row = $db->fetchObject($result);
            if (!$row instanceof stdClass) {
                break;
            }

            $rows[] = $row;
        }

        return $rows;
    }
}
