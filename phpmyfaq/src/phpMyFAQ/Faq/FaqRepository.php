<?php

/**
 * FAQ repository: database access for FAQ lookups.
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
 * @since     2026-06-29
 */

declare(strict_types=1);

namespace phpMyFAQ\Faq;

use DateTime;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Entity\CommentType;
use phpMyFAQ\Entity\FaqEntity;
use phpMyFAQ\Enums\FaqStatus;

/* @mago-expect lint:too-many-methods - one query method per FAQ lookup; a split is planned with the Faq facade rework */
final class FaqRepository implements FaqRepositoryInterface
{
    /**
     * Resolved once by Faq::setUser(), rather than per query. Null means no requester was
     * established, which leaves the read gate off and the record ACL at its anonymous default.
     */
    private ?ReadScope $readScope = null;

    public function __construct(
        private readonly Configuration $configuration,
    ) {
    }

    /**
     * Columns callers may order by, keyed by table alias. Everything else falls back to fd.id.
     *
     * @var array<string, list<string>>
     */
    private const array SORTABLE_COLUMNS = [
        'fd' => ['id', 'thema', 'updated', 'created', 'sticky', 'sticky_order', 'author', 'solution_id'],
        'fv' => ['visits'],
        'fcr' => ['category_id'],
    ];

    public function setReadScope(?ReadScope $readScope): void
    {
        $this->readScope = $readScope;
    }

    /**
     * Allow-lists the sort direction: anything but DESC sorts ascending.
     */
    private function normalizeSortDirection(string $sortDirection): string
    {
        return strtoupper(trim($sortDirection)) === 'DESC' ? 'DESC' : 'ASC';
    }

    /**
     * Allow-lists a "table.column" sort expression; unknown expressions fall back to fd.id.
     *
     * @return array{string, string}
     */
    private function normalizeOrderColumn(string $table, string $column): array
    {
        $table = strtolower(trim($table));
        $column = strtolower(trim($column));

        if (in_array($column, self::SORTABLE_COLUMNS[$table] ?? [], strict: true)) {
            return [$table, $column];
        }

        return ['fd', 'id'];
    }

    /**
     * Allow-lists a "table.column" sort expression given as one string.
     */
    private function normalizeOrderExpression(string $orderExpression): string
    {
        $parts = explode('.', $orderExpression, limit: 2);
        [$table, $column] = count($parts) === 2 ? $parts : ['fd', $parts[0]];

        return implode('.', $this->normalizeOrderColumn($table, $column));
    }

    /**
     * Reduces a full ORDER BY clause to allow-listed "table.column DIRECTION" pairs. Any token
     * outside the allow-list drops the entire clause rather than reaching the database.
     */
    private function normalizeOrderByClause(string $orderBy): string
    {
        $orderBy = trim($orderBy);
        if ($orderBy === '') {
            return '';
        }

        $matches = [];
        if (preg_match('/^ORDER\s+BY\s+(.+)$/is', $orderBy, $matches) !== 1) {
            return '';
        }

        $terms = [];
        foreach (explode(',', $matches[1]) as $term) {
            $tokens = preg_split('/\s+/', trim($term));
            if ($tokens === false) {
                return '';
            }

            if (count($tokens) > 2 || $tokens === [] || $tokens[0] === '') {
                return '';
            }

            $expression = strtolower($tokens[0]);
            if ($this->normalizeOrderExpression($expression) !== $expression) {
                return '';
            }

            $direction = $tokens[1] ?? 'ASC';
            if (!in_array(strtoupper($direction), ['ASC', 'DESC'], strict: true)) {
                return '';
            }

            $terms[] = $expression . ' ' . strtoupper($direction);
        }

        return 'ORDER BY ' . implode(', ', $terms);
    }

    /**
     * Int-casts a comma-separated ID list; an empty list yields "0" so IN () stays valid.
     */
    private function normalizeIdList(string $records): string
    {
        $ids = [];
        foreach (explode(',', $records) as $record) {
            $record = trim($record);
            if ($record === '' || preg_match('/^-?\d+$/', $record) !== 1) {
                continue;
            }

            $ids[] = (int) $record;
        }

        return $ids === [] ? '0' : implode(', ', $ids);
    }

    /**
     * Column identifiers of a condition map are interpolated as-is, so only plain
     * "[alias.]column" identifiers are acceptable.
     */
    private function assertColumnIdentifier(string $field): void
    {
        if (preg_match('/^(?:(?:fd|fcr|fv|fdg|fdu)\.)?[a-z_]+$/', $field) !== 1) {
            throw new \InvalidArgumentException(sprintf(
                'Invalid column identifier "%s" in FAQ query condition.',
                $field,
            ));
        }
    }

    public function getNextSolutionId(): int
    {
        $latestId = 0;

        $query = sprintf('SELECT MAX(solution_id) AS solution_id FROM %sfaqdata', Database::getTablePrefix());

        $result = $this->configuration->getDb()->query($query);
        if ($result) {
            $row = $this->configuration->getDb()->fetchObject($result);
            if ($row instanceof \stdClass) {
                $latestId = (int) $row->solution_id;
            }
        }

        if ($latestId < PMF_SOLUTION_ID_START_VALUE) {
            return PMF_SOLUTION_ID_START_VALUE;
        }

        return $latestId + PMF_SOLUTION_ID_INCREMENT_VALUE;
    }

    public function getSolutionIdFromId(int $faqId, string $faqLang): int
    {
        $query = sprintf(
            "SELECT solution_id FROM %sfaqdata WHERE id = %d AND lang = '%s'",
            Database::getTablePrefix(),
            $faqId,
            $this->configuration->getDb()->escape($faqLang),
        );

        $result = $this->configuration->getDb()->query($query);

        $row = $this->configuration->getDb()->fetchObject($result);
        if ($row) {
            return (int) $row->solution_id;
        }

        return $this->getNextSolutionId();
    }

    public function exists(int $faqId): bool
    {
        $query = sprintf('
            SELECT
                id
            FROM
                %sfaqdata
            WHERE
                id = %d', Database::getTablePrefix(), $faqId);

        $result = $this->configuration->getDb()->query($query);
        return (bool) $this->configuration->getDb()->numRows($result);
    }

    public function hasTranslation(int $faqId, string $faqLang): bool
    {
        $query = sprintf(
            "
            SELECT
                id, lang
            FROM
                %sfaqdata
            WHERE
                id = %d
            AND
                lang = '%s'",
            Database::getTablePrefix(),
            $faqId,
            $this->configuration->getDb()->escape($faqLang),
        );

        $result = $this->configuration->getDb()->query($query);
        return (bool) $this->configuration->getDb()->numRows($result);
    }

    /**
     * Checks whether a FAQ record is visible to the given user and groups in the
     * given language: active, within its active date window, and permitted.
     *
     * @param int[] $groups
     */
    public function isFaqVisibleForUser(
        int $faqId,
        string $faqLang,
        int $userId,
        array $groups,
        bool $groupSupport,
    ): bool {
        $queryHelper = new QueryHelper($userId, $groups, $this->readScope);
        $now = date(format: 'YmdHis');

        $query = sprintf(
            "
            SELECT
                fd.id
            FROM
                %sfaqdata AS fd
            LEFT JOIN
                %sfaqdata_group AS fdg
            ON
                fd.id = fdg.record_id
            LEFT JOIN
                %sfaqdata_user AS fdu
            ON
                fd.id = fdu.record_id
            WHERE
                fd.id = %d
            AND
                fd.lang = '%s'
            AND
                fd.status = '%s'
            AND
                fd.date_start <= '%s'
            AND
                fd.date_end >= '%s'
                %s",
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            $faqId,
            $this->configuration->getDb()->escape($faqLang),
            FaqStatus::Published->value,
            $now,
            $now,
            $queryHelper->queryPermission($groupSupport) . $queryHelper->queryReadScope(),
        );

        $result = $this->configuration->getDb()->query($query);

        return $this->configuration->getDb()->numRows($result) > 0;
    }

    /**
     * Checks whether a FAQ is listed in the given category and the requester may enter that
     * category. For the pages that name the category in their URL: the permissions of a category
     * override those of its FAQs, so a FAQ that is public elsewhere is not shown under a category
     * that is restricted to other users or groups.
     *
     * @param int[] $groups
     */
    public function isFaqReadableInCategory(
        int $faqId,
        string $faqLang,
        int $categoryId,
        int $userId,
        array $groups,
        bool $groupSupport,
    ): bool {
        $queryHelper = new QueryHelper($userId, $groups, $this->readScope);

        $query = sprintf(
            "SELECT fcr.record_id FROM %sfaqcategoryrelations fcr
            JOIN %sfaqdata fd ON fd.id = fcr.record_id AND fd.lang = fcr.record_lang
            WHERE fcr.record_id = %d AND fcr.record_lang = '%s' AND fcr.category_id = %d %s%s",
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            $faqId,
            $this->configuration->getDb()->escape($faqLang),
            $categoryId,
            $queryHelper->queryCategoryPermission($groupSupport),
            // The full read scope, languages included: a language-only grant sets no category constraint.
            $queryHelper->queryReadScope('fd', 'fcr'),
        );

        $result = $this->configuration->getDb()->query($query);

        return $this->configuration->getDb()->numRows($result) > 0;
    }

    /**
     * The lowest category the requester may enter that lists this translation of the FAQ, or
     * null when there is none. For links and redirects that have to name a category the FAQ page
     * will accept.
     *
     * @param int[] $groups
     */
    public function fetchReadableCategoryId(
        int $faqId,
        string $faqLang,
        int $userId,
        array $groups,
        bool $groupSupport,
    ): ?int {
        $queryHelper = new QueryHelper($userId, $groups, $this->readScope);

        $query = sprintf(
            "SELECT MIN(fcr.category_id) AS category_id FROM %sfaqcategoryrelations fcr
            JOIN %sfaqdata fd ON fd.id = fcr.record_id AND fd.lang = fcr.record_lang
            WHERE fcr.record_id = %d AND fcr.record_lang = '%s' %s%s",
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            $faqId,
            $this->configuration->getDb()->escape($faqLang),
            $queryHelper->queryCategoryPermission($groupSupport),
            // The full read scope, languages included: a language-only grant sets no category constraint.
            $queryHelper->queryReadScope('fd', 'fcr'),
        );

        $row = $this->configuration->getDb()->fetchObject($this->configuration->getDb()->query($query));
        if (!$row instanceof \stdClass || $row->category_id === null) {
            return null;
        }

        return (int) $row->category_id;
    }

    /**
     * Checks whether a FAQ record may be modified by the given user and groups.
     *
     * Applies the same user/group ACL as the read paths but deliberately ignores the
     * publication state: an editor must be able to work on draft, not yet published
     * or expired records they are permitted to access. A non-existing record is
     * reported as not editable.
     *
     * @param int[] $groups
     */
    public function isFaqEditableForUser(
        int $faqId,
        string $faqLang,
        int $userId,
        array $groups,
        bool $groupSupport,
    ): bool {
        $queryHelper = new QueryHelper($userId, $groups, $this->readScope);

        $query = sprintf(
            "
            SELECT
                fd.id
            FROM
                %sfaqdata AS fd
            LEFT JOIN
                %sfaqdata_group AS fdg
            ON
                fd.id = fdg.record_id
            LEFT JOIN
                %sfaqdata_user AS fdu
            ON
                fd.id = fdu.record_id
            WHERE
                fd.id = %d
            AND
                fd.lang = '%s'
                %s",
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            $faqId,
            $this->configuration->getDb()->escape($faqLang),
            $queryHelper->queryRecordPermission($groupSupport),
        );

        $result = $this->configuration->getDb()->query($query);

        return $this->configuration->getDb()->numRows($result) > 0;
    }

    public function isActive(int $faqId, string $faqLang): bool
    {
        return $this->getStatus($faqId, $faqLang) === FaqStatus::Published;
    }

    public function getStatus(int $faqId, string $faqLang): FaqStatus
    {
        $query = sprintf(
            "SELECT status FROM %sfaqdata WHERE id = %d AND lang = '%s'",
            Database::getTablePrefix(),
            $faqId,
            $this->configuration->getDb()->escape($faqLang),
        );

        $result = $this->configuration->getDb()->query($query);
        $row = $this->configuration->getDb()->fetchObject($result);
        if (!$row) {
            return FaqStatus::Draft;
        }

        return FaqStatus::tryFrom((string) $row->status) ?? FaqStatus::Draft;
    }

    public function getIdFromSolutionId(int $solutionId, int $userId, array $groups, bool $groupSupport): array
    {
        $queryHelper = new QueryHelper($userId, $groups, $this->readScope);
        $query = sprintf(
            '
            SELECT
                fd.id,
                fd.lang,
                fd.thema AS question,
                fd.content,
                fcr.category_id AS category_id
            FROM
                %sfaqdata fd
            LEFT JOIN
                %sfaqcategoryrelations fcr
            ON
                fd.id = fcr.record_id
            AND
                fd.lang = fcr.record_lang
            LEFT JOIN
                %sfaqdata_group fdg
            ON
                fd.id = fdg.record_id
            LEFT JOIN
                %sfaqdata_user fdu
            ON
                fd.id = fdu.record_id
            WHERE
                fd.solution_id = %d
                %s',
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            $solutionId,
            $queryHelper->queryPermission($groupSupport) . $queryHelper->queryReadScope('fd', 'fcr') . ' '
                . $queryHelper->queryCategoryPermission($groupSupport),
        );

        $result = $this->configuration->getDb()->query($query);

        $row = $this->configuration->getDb()->fetchObject($result);
        if ($row) {
            return [
                'id' => $row->id,
                'lang' => $row->lang,
                'question' => $row->question,
                'content' => $row->content,
                'category_id' => $row->category_id,
            ];
        }

        return [];
    }

    public function fetchQuestion(int $faqId, string $language): ?string
    {
        $query = sprintf(
            "SELECT thema AS question FROM %sfaqdata WHERE id = %d AND lang = '%s'",
            Database::getTablePrefix(),
            $faqId,
            $this->configuration->getDb()->escape($language),
        );
        $result = $this->configuration->getDb()->query($query);

        if ($this->configuration->getDb()->numRows($result) === 0) {
            return null;
        }

        $question = null;
        while (true) {
            $row = $this->configuration->getDb()->fetchObject($result);
            if (!$row instanceof \stdClass) {
                break;
            }

            $question = (string) $row->question;
        }

        return $question;
    }

    public function fetchKeywords(int $faqId, string $language): ?string
    {
        $query = sprintf(
            "SELECT keywords FROM %sfaqdata WHERE id = %d AND lang = '%s'",
            Database::getTablePrefix(),
            $faqId,
            $this->configuration->getDb()->escape($language),
        );

        $result = $this->configuration->getDb()->query($query);

        if ($this->configuration->getDb()->numRows($result) === 0) {
            return null;
        }

        $row = $this->configuration->getDb()->fetchObject($result);

        return $row instanceof \stdClass ? (string) $row->keywords : null;
    }

    public function getFaqResult(
        int $faqId,
        string $faqLanguage,
        ?int $faqRevisionId,
        bool $isAdmin,
        int $userId,
        array $groups,
        bool $groupSupport,
    ): mixed {
        $queryHelper = new QueryHelper($userId, $groups, $this->readScope);
        $query = sprintf(
            "SELECT
                 id, lang, solution_id, revision_id, status, sticky, keywords,
                 thema, content, author, email, comment, updated, date_start,
                 date_end, created, notes
            FROM
                %s%s fd
            LEFT JOIN
                %sfaqdata_group fdg
            ON
                fd.id = fdg.record_id
            LEFT JOIN
                %sfaqdata_user fdu
            ON
                fd.id = fdu.record_id
            WHERE
                fd.id = %d
            %s
            AND
                fd.lang = '%s'
                %s",
            Database::getTablePrefix(),
            $faqRevisionId !== null ? 'faqdata_revisions' : 'faqdata',
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            $faqId,
            $faqRevisionId !== null ? 'AND revision_id = ' . $faqRevisionId : '',
            $this->configuration->getDb()->escape($faqLanguage),
            // An admin context skips the record ACL but not the read scope: a category-restricted
            // editor is exactly who that scope exists for.
            ($isAdmin ? 'AND 1=1' : $queryHelper->queryPermission($groupSupport)) . $queryHelper->queryReadScope(),
        );

        return $this->configuration->getDb()->query($query);
    }

    public function fetchFaqByIdAndCategoryId(
        int $faqId,
        int $categoryId,
        bool $onlyActive,
        int $userId,
        array $groups,
        bool $groupSupport,
    ): ?object {
        $queryHelper = new QueryHelper($userId, $groups, $this->readScope);
        $now = date(format: 'YmdHis');
        $query = sprintf(
            "
            SELECT
                fd.id AS id,
                fd.lang AS lang,
                fd.solution_id AS solution_id,
                fd.revision_id AS revision_id,
                fd.status AS status,
                fd.sticky AS sticky,
                fd.keywords AS keywords,
                fd.thema AS question,
                fd.content AS answer,
                fd.author AS author,
                fd.email AS email,
                fd.comment AS comment,
                fd.updated AS updated,
                fd.date_start AS date_start,
                fd.date_end AS date_end,
                fd.created AS created,
                fcr.category_id AS category_id
            FROM
                %sfaqdata AS fd
            LEFT JOIN
                %sfaqcategoryrelations AS fcr
            ON
                fd.id = fcr.record_id
            AND
                fd.lang = fcr.record_lang
            LEFT JOIN
                %sfaqdata_group AS fdg
            ON
                fd.id = fdg.record_id
            LEFT JOIN
                %sfaqdata_user AS fdu
            ON
                fd.id = fdu.record_id
            WHERE
                fd.id = %d
            AND
                fcr.category_id = %d
            AND
                fd.lang = '%s'
                %s
                %s",
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            $faqId,
            $categoryId,
            $this->configuration->getDb()->escape($this->configuration->getLanguage()->getLanguage()),
            $onlyActive
                ? sprintf(
                    "AND fd.status = '%s' AND fd.date_start <= '%s' AND fd.date_end >= '%s'",
                    FaqStatus::Published->value,
                    $now,
                    $now,
                )
                : '',
            $queryHelper->queryPermission($groupSupport) . $queryHelper->queryReadScope('fd', 'fcr') . ' '
                . $queryHelper->queryCategoryPermission($groupSupport),
        );

        $result = $this->configuration->getDb()->query($query);
        $row = $this->configuration->getDb()->fetchObject($result);

        return $row instanceof \stdClass ? $row : null;
    }

    public function fetchRowBySolutionId(int $solutionId, int $userId, array $groups, bool $groupSupport): ?\stdClass
    {
        $queryHelper = new QueryHelper($userId, $groups, $this->readScope);
        $query = sprintf(
            'SELECT
                fd.*, COALESCE(fdg.group_id, -1) AS group_id, fdu.user_id
            FROM
                %sfaqdata fd
            LEFT JOIN
                %sfaqdata_group fdg
            ON
                fd.id = fdg.record_id
            LEFT JOIN
                %sfaqdata_user fdu
            ON
                fd.id = fdu.record_id
            WHERE
                fd.solution_id = %d
                %s',
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            $solutionId,
            $queryHelper->queryPermission($groupSupport) . $queryHelper->queryReadScope(),
        );

        $result = $this->configuration->getDb()->query($query);

        $row = $this->configuration->getDb()->fetchObject($result);

        if (false === $row || null === $row) {
            $restrictionQuery = sprintf('SELECT 1
                FROM %1$sfaqdata fd
                LEFT JOIN %1$sfaqdata_user fdu ON fd.id = fdu.record_id
                LEFT JOIN %1$sfaqdata_group fdg ON fd.id = fdg.record_id
                WHERE fd.solution_id = %2$d
                AND (fdu.user_id IS NOT NULL OR fdg.group_id IS NOT NULL)
                ORDER BY fd.id', Database::getTablePrefix(), $solutionId);
            // The driver renders the row limit in its own dialect; SQL Server knows no LIMIT.
            $restrictionResult = $this->configuration->getDb()->query($restrictionQuery, offset: 0, rowcount: 1);
            $hasRestriction =
                $restrictionResult !== false
                && $restrictionResult !== null
                && $this->configuration->getDb()->fetchObject($restrictionResult) instanceof \stdClass;

            if (!$hasRestriction) {
                // The fallback deliberately ignores the record ACL for FAQs that carry none, but
                // it must still honour the read scope and the permissions of its categories, or it
                // would become a way around them.
                $fallbackQuery = sprintf(
                    'SELECT * FROM %sfaqdata fd WHERE fd.solution_id = %d %s ORDER BY fd.id',
                    Database::getTablePrefix(),
                    $solutionId,
                    $queryHelper->queryReadScope() . ' ' . $queryHelper->queryAnyCategoryPermission($groupSupport),
                );
                $fallbackResult = $this->configuration->getDb()->query($fallbackQuery, offset: 0, rowcount: 1);
                $row = $this->configuration->getDb()->fetchObject($fallbackResult);
            }
        }

        return $row instanceof \stdClass ? $row : null;
    }

    /**
     * @return list<\stdClass>
     */
    public function fetchAvailableFaqsByCategoryId(
        int $categoryId,
        string $orderTable,
        string $orderColumn,
        string $sortDirection,
        int $userId,
        array $groups,
        bool $groupSupport,
    ): array {
        [$orderTable, $orderColumn] = $this->normalizeOrderColumn($orderTable, $orderColumn);
        $sortDirection = $this->normalizeSortDirection($sortDirection);
        $now = date(format: 'YmdHis');
        $queryHelper = new QueryHelper($userId, $groups, $this->readScope);
        $query = sprintf(
            "
            SELECT
                fd.id AS id,
                fd.lang AS lang,
                fd.thema AS thema,
                fd.content AS record_content,
                fd.updated AS updated,
                fcr.category_id AS category_id,
                fv.visits AS visits,
                fd.created AS created
            FROM
                %sfaqdata AS fd
            LEFT JOIN
                %sfaqcategoryrelations AS fcr
            ON
                fd.id = fcr.record_id
            AND
                fd.lang = fcr.record_lang
            LEFT JOIN
                %sfaqvisits AS fv
            ON
                fd.id = fv.id
            AND
                fv.lang = fd.lang
            WHERE
                fd.date_start <= '%s'
            AND
                fd.date_end   >= '%s'
            AND
                fd.status = '%s'
            AND
                fcr.category_id = %d
            AND
                fd.lang = '%s'
                %s
            ORDER BY
                %s.%s %s",
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            $now,
            $now,
            FaqStatus::Published->value,
            $categoryId,
            $this->configuration->getDb()->escape($this->configuration->getLanguage()->getLanguage()),
            $queryHelper->queryPermissionExistsAll($groupSupport) . $queryHelper->queryReadScope('fd', 'fcr') . ' '
                . $queryHelper->queryCategoryPermission($groupSupport),
            $orderTable,
            $orderColumn,
            $sortDirection,
        );

        return $this->fetchAllRows($this->configuration->getDb()->query($query));
    }

    /**
     * @return list<\stdClass>
     */
    public function fetchFaqsByIds(
        string $records,
        bool $onlyActive,
        int $userId,
        array $groups,
        bool $groupSupport,
    ): array {
        $records = $this->normalizeIdList($records);
        $now = date(format: 'YmdHis');
        $queryHelper = new QueryHelper($userId, $groups, $this->readScope);
        $query = sprintf(
            "SELECT
                 fd.id AS id,
                 fd.lang AS lang,
                 fd.thema AS question,
                 fd.content AS answer,
                 fd.updated AS updated,
                 fd.created AS created,
                 fcr.category_id AS category_id,
                 fv.visits AS visits
            FROM
                %sfaqdata fd
            LEFT JOIN
                %sfaqcategoryrelations fcr
            ON
                fd.id = fcr.record_id
            AND
                fd.lang = fcr.record_lang
            LEFT JOIN
                %sfaqdata_group fdg
            ON
                fd.id = fdg.record_id
            LEFT JOIN
                %sfaqvisits AS fv
            ON
                fd.id = fv.id
            AND
                fv.lang = fd.lang
            LEFT JOIN
                %sfaqdata_user fdu
            ON
                fd.id = fdu.record_id
            WHERE
                fd.id IN (%s)
            AND
                fd.lang = '%s'
                %s
                %s",
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            $records,
            $this->configuration->getDb()->escape($this->configuration->getLanguage()->getLanguage()),
            $onlyActive
                ? sprintf(
                    "AND fd.status = '%s' AND fd.date_start <= '%s' AND fd.date_end >= '%s'",
                    FaqStatus::Published->value,
                    $now,
                    $now,
                )
                : '',
            $queryHelper->queryPermission($groupSupport) . $queryHelper->queryReadScope('fd', 'fcr') . ' '
                . $queryHelper->queryCategoryPermission($groupSupport),
        );

        return $this->fetchAllRows($this->configuration->getDb()->query($query));
    }

    /**
     * @return list<\stdClass>
     */
    public function fetchStickyFaqs(int $userId, array $groups, bool $groupSupport): array
    {
        $now = date(format: 'YmdHis');
        $queryHelper = new QueryHelper($userId, $groups, $this->readScope);
        $query = sprintf(
            "
            SELECT
                fd.id AS id,
                fd.lang AS lang,
                fd.thema AS thema,
                fd.sticky_order AS sticky_order,
                fcr.category_id AS category_id,
                fv.visits AS visits
            FROM
                %sfaqdata fd
            LEFT JOIN
                %sfaqvisits fv
            ON
                fd.id = fv.id
            AND
                fd.lang = fv.lang
            LEFT JOIN
                %sfaqcategoryrelations fcr
            ON
                fd.id = fcr.record_id
            AND
                fd.lang = fcr.record_lang
            LEFT JOIN
                %sfaqdata_group AS fdg
            ON
                fd.id = fdg.record_id
            LEFT JOIN
                %sfaqdata_user AS fdu
            ON
                fd.id = fdu.record_id
            WHERE
                fd.lang = '%s'
            AND
                fd.status = '%s'
            AND
                fd.date_start <= '%s'
            AND
                fd.date_end >= '%s'
            AND
                fd.sticky = 1
            %s
            GROUP BY
                fd.id, fd.lang, fd.thema, fd.sticky_order, fcr.category_id, fv.visits
            ORDER BY
                fv.visits DESC",
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            $this->configuration->getDb()->escape($this->configuration->getLanguage()->getLanguage()),
            FaqStatus::Published->value,
            $now,
            $now,
            $queryHelper->queryPermission($groupSupport) . $queryHelper->queryReadScope('fd', 'fcr') . ' '
                . $queryHelper->queryCategoryPermission($groupSupport),
        );

        return $this->fetchAllRows($this->configuration->getDb()->query($query));
    }

    /**
     * @return list<\stdClass>
     */
    public function fetchAllFaqs(
        ?array $condition,
        string $orderBy,
        int $userId,
        array $groups,
        bool $groupSupport,
        int $limit = 0,
        int $offset = 0,
    ): array {
        $orderBy = $this->normalizeOrderByClause($orderBy);
        // prevents multiple display of FAQ in case it is tagged under multiple groups.
        $groupBy =
            ' group by fd.id, fcr.category_id,fd.solution_id,fd.revision_id,fd.status,fd.sticky,fd.keywords,'
            . 'fd.thema,fd.content,fd.author,fd.email,fd.comment,fd.updated,'
            . 'fd.date_start,fd.date_end,fd.sticky,fd.created,fd.notes,fd.lang ';
        $query = sprintf(
            '
            SELECT
                fd.id AS id,
                fd.lang AS lang,
                fcr.category_id AS category_id,
                fd.solution_id AS solution_id,
                fd.revision_id AS revision_id,
                fd.status AS status,
                fd.sticky AS sticky,
                fd.keywords AS keywords,
                fd.thema AS thema,
                fd.content AS content,
                fd.author AS author,
                fd.email AS email,
                fd.comment AS comment,
                fd.updated AS updated,
                fd.date_start AS date_start,
                fd.date_end AS date_end,
                fd.sticky AS sticky,
                fd.created AS created,
                fd.notes AS notes
            %s
            %s
            %s',
            $this->buildAllFaqsFromClause($condition, $userId, $groups, $groupSupport),
            $groupBy,
            $orderBy,
        );

        // The limit and offset are rendered by the database driver in its own dialect.
        return $this->fetchAllRows($this->configuration->getDb()->query($query, $offset, $limit));
    }

    public function countAllFaqs(?array $condition, int $userId, array $groups, bool $groupSupport): int
    {
        // Counts the same rows fetchAllFaqs() returns: one per FAQ translation and category,
        // whatever the number of matching user or group permission rows.
        $query = sprintf('SELECT COUNT(*) AS total FROM (SELECT fd.id %s GROUP BY fd.id, fd.lang, fcr.category_id) AS faq_rows', $this->buildAllFaqsFromClause(
            $condition,
            $userId,
            $groups,
            $groupSupport,
        ));

        $row = $this->configuration->getDb()->fetchObject($this->configuration->getDb()->query($query));

        return is_object($row) ? (int) $row->total : 0;
    }

    /**
     * Builds the FROM, JOIN, WHERE and permission part shared by fetchAllFaqs() and countAllFaqs().
     *
     * @param array<string, mixed>|null $condition
     * @param int[]                     $groups
     */
    private function buildAllFaqsFromClause(?array $condition, int $userId, array $groups, bool $groupSupport): string
    {
        $queryHelper = new QueryHelper($userId, $groups, $this->readScope);

        return sprintf(
            '
            FROM
                %sfaqdata fd
            LEFT JOIN
                %sfaqcategoryrelations fcr
            ON
                fd.id = fcr.record_id
            AND
                fd.lang = fcr.record_lang
            LEFT JOIN
                %sfaqdata_group AS fdg
            ON
                fd.id = fdg.record_id
            LEFT JOIN
                %sfaqdata_user AS fdu
            ON
                fd.id = fdu.record_id
            %s
            %s
            %s',
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            $this->buildConditionWhereClause($condition),
            $this->buildPublicationWindowClause($condition),
            $queryHelper->queryPermission($groupSupport) . $queryHelper->queryReadScope('fd', 'fcr') . ' '
                . $queryHelper->queryCategoryPermission($groupSupport),
        );
    }

    public function insert(FaqEntity $faqEntity): bool
    {
        $publicationWindow = $faqEntity->getPublicationWindow() ?? PublicationWindow::unlimited();

        $query = sprintf(
            "INSERT INTO %sfaqdata
            (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content, author, email,
            comment, updated, date_start, date_end, created, notes)
            VALUES
            (%d, '%s', %d, %d, '%s', %d, '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s')",
            Database::getTablePrefix(),
            $faqEntity->getId(),
            $this->configuration->getDb()->escape($faqEntity->getLanguage()),
            $faqEntity->getSolutionId(),
            $faqEntity->getRevisionId(),
            $faqEntity->getStatus()->value,
            $faqEntity->isSticky() ? 1 : 0,
            $this->configuration->getDb()->escape($faqEntity->getKeywords()),
            $this->configuration->getDb()->escape($faqEntity->getQuestion()),
            $this->configuration->getDb()->escape($faqEntity->getAnswer()),
            $this->configuration->getDb()->escape($faqEntity->getAuthor()),
            $this->configuration->getDb()->escape($faqEntity->getEmail()),
            $faqEntity->isComment() ? 'y' : 'n',
            date(format: 'YmdHis'),
            $publicationWindow->storedStart(),
            $publicationWindow->storedEnd(),
            date(format: 'Y-m-d H:i:s'),
            $this->configuration->getDb()->escape($faqEntity->getNotes()),
        );

        return $this->configuration->getDb()->query($query) !== false;
    }

    public function update(FaqEntity $faqEntity): bool
    {
        $query = sprintf(
            "UPDATE %sfaqdata SET
            revision_id = %d,
            status = '%s',
            sticky = %d,
            keywords = '%s',
            thema = '%s',
            content = '%s',
            author = '%s',
            email = '%s',
            comment = '%s',
            notes = '%s'",
            Database::getTablePrefix(),
            $faqEntity->getRevisionId(),
            $faqEntity->getStatus()->value,
            $faqEntity->isSticky() ? 1 : 0,
            $this->configuration->getDb()->escape($faqEntity->getKeywords()),
            $this->configuration->getDb()->escape($faqEntity->getQuestion()),
            $this->configuration->getDb()->escape($faqEntity->getAnswer()),
            $this->configuration->getDb()->escape($faqEntity->getAuthor()),
            $this->configuration->getDb()->escape($faqEntity->getEmail()),
            $faqEntity->isComment() ? 'y' : 'n',
            $this->configuration->getDb()->escape($faqEntity->getNotes()),
        );

        // The publication window is written only when the caller decided about it. A writer
        // that does not know the window must never reset it: that would put a scheduled or
        // an expired FAQ back online.
        $publicationWindow = $faqEntity->getPublicationWindow();
        if ($publicationWindow instanceof PublicationWindow) {
            $query .= sprintf(
                ", date_start = '%s', date_end = '%s'",
                $publicationWindow->storedStart(),
                $publicationWindow->storedEnd(),
            );
        }

        // Conditionally add the updated field
        $updatedDate = $faqEntity->getUpdatedDate();
        if ($updatedDate instanceof DateTime) {
            $query .= sprintf(", updated = '%s'", $updatedDate->format('YmdHis'));
        }

        $query .= sprintf(
            " WHERE id = %d AND lang = '%s'",
            $faqEntity->getId(),
            $this->configuration->getDb()->escape($faqEntity->getLanguage()),
        );

        return $this->configuration->getDb()->query($query) !== false;
    }

    /**
     * Deletes one translation of a record.
     *
     * Only the rows that carry a language are removed. faqbookmarks, faqdata_user,
     * faqdata_group, faqdata_tags, faqcomments and faqvoting are keyed by the record
     * id alone, so a single row there serves every translation: deleting them while
     * another translation still exists would strip that translation's ACL, which hides
     * it from every non-admin reader, and would destroy its tags, votes, bookmarks and
     * comments. They are therefore only removed once the last translation is gone.
     */
    public function deleteByIdAndLanguage(int $faqId, string $faqLang): bool
    {
        $queries = [
            sprintf(
                "DELETE FROM %sfaqchanges WHERE beitrag = %d AND lang = '%s'",
                Database::getTablePrefix(),
                $faqId,
                $this->configuration->getDb()->escape($faqLang),
            ),
            sprintf(
                "DELETE FROM %sfaqcategoryrelations WHERE record_id = %d AND record_lang = '%s'",
                Database::getTablePrefix(),
                $faqId,
                $this->configuration->getDb()->escape($faqLang),
            ),
            sprintf(
                "DELETE FROM %sfaqdata WHERE id = %d AND lang = '%s'",
                Database::getTablePrefix(),
                $faqId,
                $this->configuration->getDb()->escape($faqLang),
            ),
            sprintf(
                "DELETE FROM %sfaqdata_revisions WHERE id = %d AND lang = '%s'",
                Database::getTablePrefix(),
                $faqId,
                $this->configuration->getDb()->escape($faqLang),
            ),
            sprintf(
                "DELETE FROM %sfaqvisits WHERE id = %d AND lang = '%s'",
                Database::getTablePrefix(),
                $faqId,
                $this->configuration->getDb()->escape($faqLang),
            ),
        ];

        $succeeded = true;
        foreach ($queries as $query) {
            $succeeded = $this->configuration->getDb()->query($query) !== false && $succeeded;
        }

        if ($this->exists($faqId)) {
            return $succeeded;
        }

        $sharedQueries = [
            sprintf('DELETE FROM %sfaqbookmarks WHERE faqid = %d', Database::getTablePrefix(), $faqId),
            sprintf('DELETE FROM %sfaqdata_user WHERE record_id = %d', Database::getTablePrefix(), $faqId),
            sprintf('DELETE FROM %sfaqdata_group WHERE record_id = %d', Database::getTablePrefix(), $faqId),
            sprintf('DELETE FROM %sfaqdata_tags WHERE record_id = %d', Database::getTablePrefix(), $faqId),
            sprintf(
                'DELETE FROM %sfaqdata_tags WHERE %sfaqdata_tags.record_id NOT IN (SELECT %sfaqdata.id FROM %sfaqdata)',
                Database::getTablePrefix(),
                Database::getTablePrefix(),
                Database::getTablePrefix(),
                Database::getTablePrefix(),
            ),
            // faqcomments.id is the record id of a FAQ or of a news entry, told apart by type.
            sprintf(
                "DELETE FROM %sfaqcomments WHERE id = %d AND type = '%s'",
                Database::getTablePrefix(),
                $faqId,
                CommentType::FAQ,
            ),
            sprintf('DELETE FROM %sfaqvoting WHERE artikel = %d', Database::getTablePrefix(), $faqId),
        ];

        foreach ($sharedQueries as $query) {
            $succeeded = $this->configuration->getDb()->query($query) !== false && $succeeded;
        }

        return $succeeded;
    }

    public function queryRenderableFaqsByCategoryId(
        int $categoryId,
        string $order,
        int $userId,
        array $groups,
        bool $groupSupport,
        int $offset = 0,
        int $rowcount = 0,
    ): mixed {
        $order = $this->normalizeOrderByClause($order);
        $now = date(format: 'YmdHis');
        $queryHelper = new QueryHelper($userId, $groups, $this->readScope);
        $query = sprintf(
            "
            SELECT
                fd.id AS id,
                fd.lang AS lang,
                fd.sticky AS sticky,
                fd.thema AS question,
                fd.content as answer,
                fcr.category_id AS category_id,
                fv.visits AS visits
            FROM
                %sfaqdata AS fd
            LEFT JOIN
                %sfaqcategoryrelations AS fcr
            ON
                fd.id = fcr.record_id
            AND
                fd.lang = fcr.record_lang
            LEFT JOIN
                %sfaqvisits AS fv
            ON
                fd.id = fv.id
            AND
                fv.lang = fd.lang
            WHERE
                fd.date_start <= '%s'
            AND
                fd.date_end   >= '%s'
            AND
                fd.status = '%s'
            AND
                fcr.category_id = %d
            AND
                fd.lang = '%s'
            %s
            %s",
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            $now,
            $now,
            FaqStatus::Published->value,
            $categoryId,
            $this->configuration->getDb()->escape($this->configuration->getLanguage()->getLanguage()),
            $queryHelper->queryPermissionExistsAll($groupSupport) . $queryHelper->queryReadScope('fd', 'fcr') . ' '
                . $queryHelper->queryCategoryPermission($groupSupport),
            $order,
        );

        return $this->configuration->getDb()->query($query, $offset, $rowcount);
    }

    /**
     * Counts the renderable FAQs of one category for the given permission context,
     * matching the filters of queryRenderableFaqsByCategoryId().
     */
    public function countRenderableFaqsByCategoryId(
        int $categoryId,
        int $userId,
        array $groups,
        bool $groupSupport,
    ): int {
        $now = date(format: 'YmdHis');
        $queryHelper = new QueryHelper($userId, $groups, $this->readScope);
        $query = sprintf(
            'SELECT COUNT(*) AS total FROM %sfaqdata fd '
            . "WHERE fd.date_start <= '%s' AND fd.date_end >= '%s' AND fd.status = '%s' AND fd.lang = '%s' "
            // The scope constraint lives inside the EXISTS so the count matches
            // queryRenderableFaqsByCategoryId(), which constrains its fcr join the same way.
            . 'AND EXISTS (SELECT 1 FROM %sfaqcategoryrelations fcr '
            . 'WHERE fcr.record_id = fd.id AND fcr.record_lang = fd.lang AND fcr.category_id = %d%s) %s',
            Database::getTablePrefix(),
            $now,
            $now,
            FaqStatus::Published->value,
            $this->configuration->getDb()->escape($this->configuration->getLanguage()->getLanguage()),
            Database::getTablePrefix(),
            $categoryId,
            $queryHelper->queryReadScopeCategoryRelation('fcr') . ' '
                . $queryHelper->queryCategoryPermission($groupSupport),
            $queryHelper->queryPermissionExistsAll($groupSupport) . $queryHelper->queryReadScope(),
        );

        $result = $this->configuration->getDb()->query($query);
        $row = $result !== false ? $this->configuration->getDb()->fetchObject($result) : null;

        return is_object($row) ? (int) $row->total : 0;
    }

    public function queryRenderableFaqsByIds(
        string $records,
        string $orderExpression,
        string $sortDirection,
        int $userId,
        array $groups,
        bool $groupSupport,
    ): mixed {
        $records = $this->normalizeIdList($records);
        $orderExpression = $this->normalizeOrderExpression($orderExpression);
        $sortDirection = $this->normalizeSortDirection($sortDirection);
        $now = date(format: 'YmdHis');
        $queryHelper = new QueryHelper($userId, $groups, $this->readScope);
        $query = sprintf(
            "
            SELECT
                fd.id AS id,
                fd.lang AS lang,
                fd.thema AS question,
                fd.content AS answer,
                fcr.category_id AS category_id,
                fv.visits AS visits
            FROM
                %sfaqdata AS fd
            LEFT JOIN
                %sfaqcategoryrelations AS fcr
            ON
                fd.id = fcr.record_id
            AND
                fd.lang = fcr.record_lang
            LEFT JOIN
                %sfaqvisits AS fv
            ON
                fd.id = fv.id
            AND
                fv.lang = fd.lang
            WHERE
                fd.date_start <= '%s'
            AND
                fd.date_end   >= '%s'
            AND
                fd.status = '%s'
            AND
                fd.id IN (%s)
            AND
                fd.lang = '%s'
                %s
            ORDER BY
                %s %s",
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            $now,
            $now,
            FaqStatus::Published->value,
            $records,
            $this->configuration->getDb()->escape($this->configuration->getLanguage()->getLanguage()),
            $queryHelper->queryPermissionExistsAll($groupSupport) . $queryHelper->queryReadScope() . ' '
                . $queryHelper->queryCategoryPermission($groupSupport),
            $orderExpression,
            $sortDirection,
        );

        return $this->configuration->getDb()->query($query);
    }

    /**
     * Builds the WHERE clause for getAllFaqs() from a field => condition map, escaping values.
     *
     * @param array<string, mixed>|null $condition
     */
    private function buildConditionWhereClause(?array $condition): string
    {
        if ($condition === null) {
            return '';
        }

        $condition = array_filter($condition, static fn($value): bool => $value !== null);

        $num = count($condition);
        $where = 'WHERE ';
        foreach ($condition as $field => $data) {
            --$num;
            $this->assertColumnIdentifier($field);
            $where .= $field;
            if (is_array($data)) {
                $where .= ' IN (';
                $separator = '';
                foreach ($data as $value) {
                    $where .= $separator . "'" . $this->configuration->getDb()->escape((string) $value) . "'";
                    $separator = ', ';
                }

                $where .= ')';
            }

            if (!is_array($data) && $data === 'IS NOT NULL') {
                $where .= ' IS NOT NULL';
            }

            if (!is_array($data) && $data === 'IS NULL') {
                $where .= ' IS NULL';
            }

            if (!is_array($data) && $data !== 'IS NOT NULL' && $data !== 'IS NULL') {
                $where .= " = '" . $this->configuration->getDb()->escape((string) $data) . "'";
            }

            if ($num > 0) {
                $where .= ' AND ';
            }
        }

        return $where;
    }

    /**
     * A caller that asks getAllFaqs() for published FAQs only wants what a reader can see, and a
     * published FAQ is only visible inside its publication window. Callers that list every
     * status (administration, search index import) pass no status condition and keep seeing
     * scheduled and expired FAQs.
     *
     * @param array<string, mixed>|null $condition
     */
    private function buildPublicationWindowClause(?array $condition): string
    {
        if (($condition['fd.status'] ?? $condition['status'] ?? null) !== FaqStatus::Published->value) {
            return '';
        }

        $now = date(format: 'YmdHis');

        return sprintf("AND fd.date_start <= '%s' AND fd.date_end >= '%s'", $now, $now);
    }

    /**
     * Collects every row of a database result into an array of objects.
     *
     * @return list<\stdClass>
     */
    private function fetchAllRows(mixed $result): array
    {
        $rows = [];
        while (true) {
            $row = $this->configuration->getDb()->fetchObject($result);
            if (!$row instanceof \stdClass) {
                break;
            }

            $rows[] = $row;
        }

        return $rows;
    }
}
