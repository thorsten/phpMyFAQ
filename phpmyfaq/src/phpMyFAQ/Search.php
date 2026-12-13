<?php

/**
 * The phpMyFAQ Search class.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @author    Matteo Scaramuccia <matteo@scaramuccia.com>
 * @author    Adrianna Musiol <musiol@imageaccess.de>
 * @copyright 2008-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2008-01-26
 */

declare(strict_types=1);

namespace phpMyFAQ;

use DateTime;
use Exception;
use phpMyFAQ\Database\DatabaseDriver;
use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Faq\EditScope;
use phpMyFAQ\Search\Search\Elasticsearch;
use phpMyFAQ\Search\Search\OpenSearch;
use phpMyFAQ\Search\SearchEvents;
use phpMyFAQ\Search\SearchFactory;
use stdClass;
use Throwable;

/**
 * Class Search
 *
 * @package phpMyFAQ
 */
class Search
{
    private ?int $categoryId = null;

    private ?Category $category = null;

    private readonly string $table;

    /**
     * Constructor.
     */
    public function __construct(
        private readonly Configuration $configuration,
    ) {
        $this->table = Database::getTablePrefix() . 'faqsearches';
    }

    /**
     * Setter for category.
     *
     * @param int|null $categoryId Entity ID
     */
    public function setCategoryId(?int $categoryId): void
    {
        $this->categoryId = $categoryId;
    }

    /**
     * Getter for category.
     */
    public function getCategoryId(): ?int
    {
        return $this->categoryId;
    }

    /**
     * The search function to handle the different search engines.
     *
     * @param string $searchTerm Text/Number (solution id)
     * @param bool   $allLanguages true to search over all languages
     * @return array<array-key, \stdClass>
     * @throws Exception
     */
    public function search(string $searchTerm, bool $allLanguages = true): array
    {
        if (
            is_numeric($searchTerm)
            && (int) $searchTerm >= PMF_SOLUTION_ID_START_VALUE
            && true === $this->configuration->get(item: 'search.searchForSolutionId')
        ) {
            return $this->searchDatabase($searchTerm, $allLanguages);
        }

        if (true === $this->configuration->get(item: 'search.enableElasticsearch') && $this->hasElasticsearchClient()) {
            try {
                return $this->searchElasticsearch($searchTerm, $allLanguages);
            } catch (Throwable $throwable) {
                // An engine that cannot be reached or does not answer in time must not take the search down
                $this->configuration
                    ->getLogger()
                    ->error(
                        'Elasticsearch search failed, falling back to database search: ' . $throwable->getMessage(),
                    );
            }
        }

        if (true === $this->configuration->get(item: 'search.enableOpenSearch') && $this->hasOpenSearchClient()) {
            try {
                return $this->searchOpenSearch($searchTerm, $allLanguages);
            } catch (Throwable $throwable) {
                // An engine that cannot be reached or does not answer in time must not take the search down
                $this->configuration
                    ->getLogger()
                    ->error('OpenSearch search failed, falling back to database search: ' . $throwable->getMessage());
            }
        }

        return $this->searchDatabase($searchTerm, $allLanguages);
    }

    /**
     * The auto complete function to handle the different search engines.
     *
     * @param string $searchTerm Text to auto complete
     * @throws Exception
     * @return \stdClass[]
     */
    public function autoComplete(string $searchTerm): array
    {
        if (true === $this->configuration->get(item: 'search.enableElasticsearch') && $this->hasElasticsearchClient()) {
            $elasticsearch = new Elasticsearch($this->configuration);
            $allCategories = $this->getCategory()->getAllCategoryIds();

            $elasticsearch->setCategoryIds($allCategories);
            $elasticsearch->setLanguage($this->configuration->getLanguage()->getLanguage());

            // Elasticsearch autoComplete now includes custom pages from the index
            try {
                return $this->keepVisibleFaqHits($elasticsearch->autoComplete($searchTerm));
            } catch (Throwable $throwable) {
                // An engine that cannot be reached or does not answer in time must not take the search down
                $this->configuration
                    ->getLogger()
                    ->error(
                        'Elasticsearch search failed, falling back to database search: ' . $throwable->getMessage(),
                    );
            }
        }

        if (true === $this->configuration->get(item: 'search.enableOpenSearch') && $this->hasOpenSearchClient()) {
            $opensearch = new OpenSearch($this->configuration);
            $allCategories = $this->getCategory()->getAllCategoryIds();

            $opensearch->setCategoryIds($allCategories);
            $opensearch->setLanguage($this->configuration->getLanguage()->getLanguage());

            // OpenSearch autoComplete will include custom pages once indexed
            try {
                return $this->keepVisibleFaqHits($opensearch->autoComplete($searchTerm));
            } catch (Throwable $throwable) {
                // An engine that cannot be reached or does not answer in time must not take the search down
                $this->configuration
                    ->getLogger()
                    ->error('OpenSearch search failed, falling back to database search: ' . $throwable->getMessage());
            }
        }

        return $this->searchDatabase($searchTerm, false);
    }

    /**
     * Returns true when the Elasticsearch client is available; logs a warning and
     * triggers the database fallback otherwise, so a missing or unreachable search
     * engine degrades search instead of breaking it.
     */
    private function hasElasticsearchClient(): bool
    {
        if ($this->configuration->hasElasticsearch()) {
            return true;
        }

        $this->configuration
            ->getLogger()
            ->warning('Elasticsearch is enabled, but no client is available. Falling back to database search.');

        return false;
    }

    private function hasOpenSearchClient(): bool
    {
        if ($this->configuration->hasOpenSearch()) {
            return true;
        }

        $this->configuration
            ->getLogger()
            ->warning('OpenSearch is enabled, but no client is available. Falling back to database search.');

        return false;
    }

    /**
     * The search function for the FAQ administration. It always uses the
     * database with a substring match over all languages and includes
     * inactive FAQs, so partially typed words find every FAQ an admin can edit.
     *
     * Only FAQs within the given edit scope are returned: the search matches the
     * answer text of unpublished FAQs, so a hit outside the scope would tell a
     * restricted editor what a draft they may not open contains.
     *
     * @param string $searchTerm Text to search for
     * @return stdClass[]
     * @throws Exception
     */
    public function searchForAdmin(string $searchTerm, EditScope $editScope): array
    {
        $fdTable = Database::getTablePrefix() . 'faqdata AS fd';
        $fcrTable = Database::getTablePrefix() . 'faqcategoryrelations';
        $searchDatabase = SearchFactory::create($this->configuration, ['database' => Database::getType()]);

        $searchDatabase
            ->setTable($fdTable)
            ->setResultColumns([
                'fd.id AS id',
                'fd.lang AS lang',
                'fd.solution_id AS solution_id',
                $fcrTable . '.category_id AS category_id',
                'fd.thema AS question',
                'fd.content AS answer',
            ])
            ->setJoinedTable($fcrTable)
            ->setJoinedColumns([
                'fd.id = ' . $fcrTable . '.record_id',
                'fd.lang = ' . $fcrTable . '.record_lang',
            ])
            ->setMatchingColumns(['fd.thema', 'fd.content', 'fd.keywords']);

        return self::keepRowsWithinEditScope(
            $this->fetchAdminRows($searchDatabase->searchSubstring($searchTerm)),
            $editScope,
        );
    }

    /**
     * The admin search query joins faqcategoryrelations without restricting it, so the rows of
     * one FAQ carry all of its categories — enough to decide the scope without another query.
     *
     * @param stdClass[] $rows
     * @return stdClass[]
     */
    private static function keepRowsWithinEditScope(array $rows, EditScope $editScope): array
    {
        $categoryIdsByFaq = [];
        foreach ($rows as $row) {
            $faq = (int) $row->id . '-' . (string) $row->lang;
            $categoryIdsByFaq[$faq] ??= [];

            // The left join yields a null category for an FAQ without any category.
            if ($row->category_id !== null) {
                $categoryIdsByFaq[$faq][] = (int) $row->category_id;
            }
        }

        return array_values(array_filter($rows, static fn(stdClass $row): bool => $editScope->allowsFaq(
            $categoryIdsByFaq[(int) $row->id . '-' . (string) $row->lang],
            (string) $row->lang,
        )));
    }

    /**
     * @return stdClass[]
     */
    private function fetchAdminRows(mixed $result): array
    {
        $db = $this->configuration->getDb();

        if ($db->numRows($result) === 0) {
            return [];
        }

        return $db->fetchAll($result) ?? [];
    }

    /**
     * The search function for the database powered full-text search.
     *
     * @param string $searchTerm Text/Number (solution id)
     * @param bool   $allLanguages true to search over all languages
     * @return array<array-key, \stdClass>
     * @throws Exception
     */
    public function searchDatabase(string $searchTerm, bool $allLanguages = true): array
    {
        $fdTable = Database::getTablePrefix() . 'faqdata AS fd';
        $fcrTable = Database::getTablePrefix() . 'faqcategoryrelations';
        $condition = ['fd.status' => FaqStatus::Published->value];
        $searchDatabase = SearchFactory::create($this->configuration, [
            'database' => $this->resolveSearchDatabaseType(),
        ]);

        $categoryId = $this->getCategoryId();
        if ($categoryId !== null && 0 < $categoryId) {
            $category = $this->getCategory();
            $selectedCategory = [
                $fcrTable . '.category_id' => array_merge([$categoryId], $category->getChildNodes($categoryId)),
            ];

            $condition = [...$selectedCategory, ...$condition];
        }

        if (!$allLanguages && !is_numeric($searchTerm)) {
            $selectedLanguage = ['fd.lang' => $this->configuration->getLanguage()->getLanguage()];
            $condition = [...$selectedLanguage, ...$condition];
        }

        $searchDatabase
            ->setTable($fdTable)
            ->setResultColumns([
                'fd.id AS id',
                'fd.lang AS lang',
                'fd.solution_id AS solution_id',
                $fcrTable . '.category_id AS category_id',
                'fd.thema AS question',
                'fd.content AS answer',
            ])
            ->setJoinedTable($fcrTable)
            ->setJoinedColumns([
                'fd.id = ' . $fcrTable . '.record_id',
                'fd.lang = ' . $fcrTable . '.record_lang',
            ])
            ->setConditions($condition)
            ->restrictToPublicationWindow('fd');

        if (is_numeric($searchTerm)) {
            $searchDatabase->setMatchingColumns(['fd.solution_id']);
        }

        if (!is_numeric($searchTerm)) {
            $searchDatabase->setMatchingColumns(['fd.thema', 'fd.content', 'fd.keywords']);
        }

        $result = $searchDatabase->search($searchTerm);

        $faqResults = [];
        if ($this->configuration->getDb()->numRows($result) > 0) {
            $faqResults = $this->configuration->getDb()->fetchAll($result) ?? [];
        }

        // Search custom pages (skip if searching by solution ID)
        $pageResults = [];
        if (!is_numeric($searchTerm)) {
            $pageResults = $this->searchCustomPages($searchTerm, $allLanguages);
        }

        // Merge FAQ and custom page results
        return array_merge($faqResults, $pageResults);
    }

    private function resolveSearchDatabaseType(): string
    {
        $driverClass = strtolower($this->getDatabaseDriverClassName($this->configuration->getDb()));

        return match ($driverClass) {
            'pdomysql' => 'pdo_mysql',
            'pdopgsql' => 'pdo_pgsql',
            'pdosqlite' => 'pdo_sqlite',
            'pdosqlsrv' => 'pdo_sqlsrv',
            default => $driverClass,
        };
    }

    private function getDatabaseDriverClassName(DatabaseDriver $databaseDriver): string
    {
        $classNameParts = explode('\\', $databaseDriver::class);

        return end($classNameParts);
    }

    /**
     * Search custom pages for the given search term.
     *
     * @param string $searchTerm Search term
     * @param bool $allLanguages Search all languages or current only
     * @return list<\stdClass> Custom page search results
     */
    private function searchCustomPages(string $searchTerm, bool $allLanguages = true): array
    {
        $cpTable = Database::getTablePrefix() . 'faqcustompages';
        $escapedSearchTerm = $this->configuration->getDb()->escape($searchTerm);

        // Build WHERE clause with LIKE for custom pages (no FULLTEXT index)
        $searchWords = explode(' ', $escapedSearchTerm);
        $searchConditions = [];

        foreach ($searchWords as $word) {
            if (strlen($word) <= 2) {
                continue;
            }

            // Escape LIKE metacharacters (%, _) to prevent wildcard injection
            $escapedWord = str_replace(['|', '%', '_'], ['||', '|%', '|_'], $word);
            $searchConditions[] = sprintf(
                "(page_title LIKE '%%%s%%' ESCAPE '|' OR content LIKE '%%%s%%' ESCAPE '|')",
                $escapedWord,
                $escapedWord,
            );
        }

        if ($searchConditions === []) {
            return [];
        }

        $searchClause = implode(' OR ', $searchConditions);

        // Build language condition
        $langCondition = '';
        if (!$allLanguages) {
            $langCondition = sprintf(
                " AND lang = '%s'",
                $this->configuration->getDb()->escape($this->configuration->getLanguage()->getLanguage()),
            );
        }

        // Build the query
        $query = sprintf("
            SELECT
                id,
                lang,
                0 AS solution_id,
                0 AS category_id,
                page_title AS question,
                content AS answer,
                slug,
                0.5 AS score
            FROM
                %s
            WHERE
                active = 'y'
                %s
                AND (%s)
            ", $cpTable, $langCondition, $searchClause);

        $result = $this->configuration->getDb()->query($query);

        if (!$result || $this->configuration->getDb()->numRows($result) === 0) {
            return [];
        }

        $pages = $this->configuration->getDb()->fetchAll($result) ?? [];

        // Mark results as custom pages for later identification
        foreach ($pages as $page) {
            $page->content_type = 'page';
        }

        return $pages;
    }

    /**
     * The search function for the Elasticsearch powered full text search.
     *
     * @param string $searchTerm Text/Number (solution id)
     * @param bool   $allLanguages true to search over all languages
     * @return stdClass[]
     */
    public function searchElasticsearch(string $searchTerm, bool $allLanguages = true): array
    {
        $elasticsearch = new Elasticsearch($this->configuration);

        $allCategories = $this->getCategory()->getAllCategoryIds();
        $elasticsearch->setCategoryIds($allCategories);

        $categoryId = $this->getCategoryId();
        if ($categoryId !== null && 0 < $categoryId) {
            $children = $this->getCategory()->getChildNodes($categoryId);
            $elasticsearch->setCategoryIds(array_merge([$categoryId], $children));
        }

        if (!$allLanguages) {
            $elasticsearch->setLanguage($this->configuration->getLanguage()->getLanguage());
        }

        // Elasticsearch search now includes custom pages in the index
        return $this->keepVisibleFaqHits($elasticsearch->search($searchTerm));
    }

    /**
     * @return stdClass[]
     */
    public function searchOpenSearch(string $searchTerm, bool $allLanguages = true): array
    {
        $opensearch = new OpenSearch($this->configuration);

        $allCategories = $this->getCategory()->getAllCategoryIds();
        $opensearch->setCategoryIds($allCategories);

        $categoryId = $this->getCategoryId();
        if ($categoryId !== null && 0 < $categoryId) {
            $children = $this->getCategory()->getChildNodes($categoryId);
            $opensearch->setCategoryIds(array_merge([$categoryId], $children));
        }

        if (!$allLanguages) {
            $opensearch->setLanguage($this->configuration->getLanguage()->getLanguage());
        }

        // OpenSearch search now includes custom pages in the index
        return $this->keepVisibleFaqHits($opensearch->search($searchTerm));
    }

    /**
     * The search engine index holds neither the status nor the publication window of a FAQ and
     * is only updated when a FAQ is saved, so a hit may be a FAQ that is scheduled, expired or
     * no longer published. Only FAQ hits the database reports as visible right now are kept;
     * custom page hits pass unchanged.
     *
     * @param stdClass[] $hits
     * @return stdClass[]
     */
    private function keepVisibleFaqHits(array $hits): array
    {
        $faqIds = [];
        foreach ($hits as $hit) {
            if (self::isCustomPageHit($hit)) {
                continue;
            }

            $faqIds[(int) $hit->id] = true;
        }

        if ($faqIds === []) {
            return $hits;
        }

        $now = date(format: 'YmdHis');
        $db = $this->configuration->getDb();
        $result = $db->query(sprintf(
            "SELECT id, lang FROM %sfaqdata WHERE id IN (%s) AND status = '%s' AND date_start <= '%s' AND date_end >= '%s'",
            Database::getTablePrefix(),
            implode(', ', array_keys($faqIds)),
            FaqStatus::Published->value,
            $now,
            $now,
        ));

        $visibleFaqs = [];
        foreach ($db->fetchAll($result) ?? [] as $row) {
            $visibleFaqs[(int) $row->id . '-' . (string) $row->lang] = true;
        }

        return array_values(array_filter(
            $hits,
            static fn(stdClass $hit): bool => (
                self::isCustomPageHit($hit)
                || array_key_exists((int) $hit->id . '-' . (string) $hit->lang, $visibleFaqs)
            ),
        ));
    }

    private static function isCustomPageHit(stdClass $hit): bool
    {
        return ($hit->content_type ?? null) === 'page';
    }

    /**
     * Logging of search terms for improvements.
     *
     * @param string   $searchTerm      Search term
     * @param int|null $numberOfResults Number of results the search returned, null when unknown
     * @param int|null $categoryId      Category the search was restricted to, null when unrestricted
     * @throws Exception
     */
    public function logSearchTerm(string $searchTerm, ?int $numberOfResults = null, ?int $categoryId = null): void
    {
        if (Strings::strlen($searchTerm) === 0) {
            return;
        }

        $sanitizedSearchTerm = htmlspecialchars($searchTerm, ENT_QUOTES | ENT_HTML5, encoding: 'UTF-8');

        $dateTime = new DateTime();
        $query = sprintf(
            "INSERT INTO %s (id, lang, searchterm, searchdate, results, category_id) VALUES (%d, '%s', '%s', '%s', %s, %s)",
            $this->table,
            $this->configuration->getDb()->nextId($this->table, 'id'),
            $this->configuration->getDb()->escape($this->configuration->getLanguage()->getLanguage()),
            $this->configuration->getDb()->escape($sanitizedSearchTerm),
            $dateTime->format('Y-m-d H:i:s'),
            $numberOfResults === null ? 'NULL' : (string) max(0, $numberOfResults),
            $categoryId === null || $categoryId < 1 ? 'NULL' : (string) $categoryId,
        );

        $stored = $this->configuration->getDb()->query($query) !== false;

        new SearchEvents($this->configuration)->performed($stored, $searchTerm, $numberOfResults, $categoryId);
    }

    /**
     * Deletes a search term.
     */
    public function deleteSearchTermById(int $searchTermId): bool
    {
        $query = sprintf("DELETE FROM %s WHERE id = '%d'", $this->table, $searchTermId);

        return (bool) $this->configuration->getDb()->query($query);
    }

    /**
     * Deletes all search terms.
     */
    public function deleteAllSearchTerms(): bool
    {
        $query = sprintf('DELETE FROM %s', $this->table);

        return (bool) $this->configuration->getDb()->query($query);
    }

    /**
     * Returns the most popular searches.
     *
     * @param int  $numResults Number of Results, default: 7
     * @param bool $withLang   Should the language be included in the result?
     * @param int  $timeWindow Number of days to look back for searches, 0 for all time
     *
     * @return array<string[]>
     */
    public function getMostPopularSearches(int $numResults = 7, bool $withLang = false, int $timeWindow = 0): array
    {
        $searchResult = [];

        $byLang = $withLang ? ', lang' : '';
        $timeCondition = '';
        if ($timeWindow > 0) {
            $dbType = Database::getType();
            $timeCondition = match ($dbType) {
                'pgsql', 'pdo_pgsql' => sprintf(" WHERE searchdate >= NOW() - INTERVAL '%d days'", $timeWindow),
                'sqlite3', 'pdo_sqlite' => sprintf(" WHERE searchdate >= datetime('now', '-%d days')", $timeWindow),
                'sqlsrv', 'pdo_sqlsrv' => sprintf(' WHERE searchdate >= DATEADD(day, -%d, GETDATE())', $timeWindow),
                default => sprintf(' WHERE searchdate >= DATE_SUB(NOW(), INTERVAL %d DAY)', $timeWindow),
            };
        }

        // Build database-specific LIMIT clause
        $dbType = Database::getType();
        $limitClause = match ($dbType) {
            'sqlsrv', 'pdo_sqlsrv' => sprintf('OFFSET 0 ROWS FETCH NEXT %d ROWS ONLY', $numResults),
            default => sprintf('LIMIT %d', $numResults),
        };

        $query = sprintf('
            SELECT
                MIN(id) as id, searchterm, COUNT(searchterm) AS number %s
            FROM
                %s%s
            GROUP BY
                searchterm %s
            ORDER BY
                number DESC
            %s', $byLang, $this->table, $timeCondition, $byLang, $limitClause);

        $result = $this->configuration->getDb()->query($query);

        if (false !== $result) {
            while (true) {
                $row = $this->configuration->getDb()->fetchObject($result);
                if (!$row instanceof \stdClass) {
                    break;
                }

                $searchResult[] = array_map(static fn(mixed $value): string => (string) $value, (array) $row);
            }
        }

        return $searchResult;
    }

    /**
     * Returns row count from the "faqsearches" table.
     */
    public function getSearchesCount(): int
    {
        $sql = sprintf('SELECT COUNT(*) AS count FROM %s', $this->table);

        $result = $this->configuration->getDb()->query($sql);
        $row = $this->configuration->getDb()->fetchObject($result);

        return $row instanceof \stdClass ? (int) ($row->count ?? 0) : 0;
    }

    public function setCategory(Category $category): void
    {
        $this->category = $category;
    }

    public function getCategory(): Category
    {
        return $this->category ?? throw new \LogicException('setCategory() must be called before use.');
    }
}
