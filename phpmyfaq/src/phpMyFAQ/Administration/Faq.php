<?php

/**
 * The Admin FAQ class
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2024-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2024-04-02
 */

declare(strict_types=1);

namespace phpMyFAQ\Administration;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Faq\EditScope;
use phpMyFAQ\Faq\FaqEvents;
use stdClass;

class Faq
{
    private ?string $language = null;

    public function __construct(
        private readonly Configuration $configuration,
    ) {
    }

    /**
     * Get all FAQs by category
     *
     * @return list<array{
     *     id: int,
     *     language: string,
     *     solution_id: int,
     *     status: string,
     *     sticky: string,
     *     category_id: int,
     *     question: string,
     *     updated: string,
     *     visits: int,
     *     created: string,
     * }>
     */
    public function getAllFaqsByCategory(int $categoryId, ?FaqStatus $statusFilter = null, bool $onlyNew = false): array
    {
        $faqData = [];

        $query = sprintf(
            "
            SELECT
                fd.id AS id,
                fd.lang AS lang,
                fd.solution_id AS solution_id,
                fd.status AS status,
                fd.sticky AS sticky,
                fd.thema AS question,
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
                fcr.category_id = %d
            AND
                fd.lang = '%s'
            %s
            %s
            ORDER BY
                fd.id ASC",
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            $categoryId,
            $this->configuration->getDb()->escape($this->getLanguage() ?? ''),
            $statusFilter !== null ? sprintf("AND fd.status = '%s'", $statusFilter->value) : '',
            $onlyNew
                ? sprintf("AND fd.created > '%s'", date(
                    format: 'Y-m-d H:i:s',
                    timestamp: (int) strtotime(datetime: '-1 month'),
                ))
                : '',
        );

        $result = $this->configuration->getDb()->query($query);
        $num = $this->configuration->getDb()->numRows($result);

        if ($num > 0) {
            while (true) {
                $row = $this->configuration->getDb()->fetchObject($result);
                if ($row === false || $row === null) {
                    break;
                }

                $visits = (int) ($row->visits ?? 0);

                $faqData[] = [
                    'id' => (int) $row->id,
                    'language' => (string) $row->lang,
                    'solution_id' => (int) $row->solution_id,
                    'status' => (string) $row->status,
                    'sticky' => $row->sticky ? 'yes' : 'no',
                    'category_id' => (int) $row->category_id,
                    'question' => (string) $row->question,
                    'updated' => (string) $row->updated,
                    'visits' => $visits,
                    'created' => (string) $row->created,
                ];
            }
        }

        return $faqData;
    }

    /**
     * Sets the editorial status of a FAQ record.
     *
     * @param FaqStatus $previousStatus the status the record has before this call
     * @param int       $actorUserId    the user who changes the status
     */
    public function updateRecordStatus(
        int $faqId,
        string $faqLanguage,
        FaqStatus $status,
        FaqStatus $previousStatus,
        int $actorUserId,
    ): bool {
        $update = sprintf(
            "UPDATE %sfaqdata SET status = '%s' WHERE id = %d AND lang = '%s'",
            Database::getTablePrefix(),
            $status->value,
            $faqId,
            $this->configuration->getDb()->escape($faqLanguage),
        );

        $written = (bool) $this->configuration->getDb()->query($update);
        new FaqEvents($this->configuration)->statusChanged(
            $written,
            $faqId,
            $faqLanguage,
            $previousStatus,
            $status,
            $actorUserId,
        );

        return $written;
    }

    /**
     * Set or unset a faq item flag.
     *
     * @param int    $faqId       FAQ id
     * @param string $faqLanguage Language code which is valid with Language::isASupportedLanguage
     * @param bool   $flag        FAQ is set to sticky or not
     * @param string $type        Type of the flag to set, use the column name
     */
    public function updateRecordFlag(int $faqId, string $faqLanguage, bool $flag, string $type): bool
    {
        $flag = match ($type) {
            'sticky' => $flag ? 1 : 0,
            default => null,
        };

        if (null !== $flag) {
            $update = sprintf(
                "
                UPDATE 
                    %sfaqdata 
                SET 
                    %s = %s 
                WHERE 
                    id = %d 
                AND 
                    lang = '%s'",
                Database::getTablePrefix(),
                $type,
                $flag,
                $faqId,
                $this->configuration->getDb()->escape($faqLanguage),
            );

            return (bool) $this->configuration->getDb()->query($update);
        }

        return false;
    }

    /**
     * Returns the inactive records the given scope may edit, with admin URL to edit the FAQ and title.
     */
    public function getInactiveFaqsData(EditScope $editScope): array
    {
        $language = $this->configuration->getDb()->escape($this->configuration->getLanguage()->getLanguage());
        $query = sprintf(
            "
            SELECT
                fd.id AS id,
                fd.lang AS lang,
                fd.thema AS thema
            FROM
                %sfaqdata fd
            WHERE
                fd.lang = '%s'
            AND
                fd.status != '%s'
                %s
            GROUP BY
                fd.id, fd.lang, fd.thema
            ORDER BY
                fd.id DESC",
            Database::getTablePrefix(),
            $language,
            FaqStatus::Published->value,
            $editScope->toSqlFragment('fd'),
        );

        $result = $this->configuration->getDb()->query($query);
        $inactive = [];
        $data = [];

        $oldId = 0;
        while (true) {
            $row = $this->configuration->getDb()->fetchObject($result);
            if ($row === false || $row === null) {
                break;
            }

            if ($oldId !== $row->id) {
                $data['question'] = $row->thema;
                $data['url'] = sprintf(
                    '%sadmin/faq/edit/%d/%s',
                    $this->configuration->getDefaultUrl(),
                    (int) $row->id,
                    (string) $row->lang,
                );
                $inactive[] = $data;
            }

            $oldId = $row->id;
        }

        return $inactive;
    }

    /**
     * Returns the orphaned records the given scope may edit, with admin URL to edit the FAQ and title.
     *
     * @return stdClass[]
     */
    public function getOrphanedFaqs(EditScope $editScope): array
    {
        $query = sprintf(
            "
                SELECT
                    fd.id AS id,
                    fd.lang AS lang,
                    fd.thema AS question
                FROM
                    %sfaqdata fd
                WHERE
                    fd.status = '%s'
                AND
                    fd.id NOT IN (
                        SELECT
                            record_id
                        FROM
                            %sfaqcategoryrelations
                        WHERE
                            record_lang = fd.lang
                    )
                    %s
                GROUP BY
                    fd.id, fd.lang, fd.thema
                ORDER BY
                    fd.id DESC",
            Database::getTablePrefix(),
            FaqStatus::Published->value,
            Database::getTablePrefix(),
            $editScope->toSqlFragment('fd'),
        );

        $result = $this->configuration->getDb()->query($query);
        $orphaned = [];
        $seen = [];
        while (true) {
            $row = $this->configuration->getDb()->fetchObject($result);
            if ($row === false || $row === null) {
                break;
            }

            $key = (int) $row->id . '-' . (string) $row->lang;

            if (($seen[$key] ?? false) === false) {
                $seen[$key] = true;
                $data = new stdClass();
                $data->faqId = $row->id;
                $data->language = $row->lang;
                $data->question = $row->question;
                $data->url = sprintf(
                    '%sadmin/faq/edit/%d/%s',
                    $this->configuration->getDefaultUrl(),
                    (int) $row->id,
                    (string) $row->lang,
                );
                $orphaned[] = $data;
            }
        }

        return $orphaned;
    }

    /**
     * Returns aggregated content health counters for the admin dashboard.
     *
     * - orphaned: active FAQs not assigned to any category
     * - stale:    active FAQs not updated within the last $staleDays days
     *
     * @return array{orphaned: int, stale: int}
     */
    public function getContentHealthStatistics(int $staleDays = 180): array
    {
        $prefix = Database::getTablePrefix();

        $orphanedQuery = sprintf(
            "SELECT COUNT(*) AS num FROM %sfaqdata fd WHERE fd.status = '%s' "
            . 'AND fd.id NOT IN ('
            . 'SELECT record_id FROM %sfaqcategoryrelations WHERE record_lang = fd.lang)',
            $prefix,
            FaqStatus::Published->value,
            $prefix,
        );

        // The "updated" column is stored as a YmdHis string, so a string comparison is valid.
        $threshold = date('YmdHis', (int) strtotime(sprintf('-%d days', $staleDays)));
        $staleQuery = sprintf(
            'SELECT COUNT(*) AS num FROM %sfaqdata fd '
            . "WHERE fd.status = '%s' AND fd.updated <> '' AND fd.updated < '%s'",
            $prefix,
            FaqStatus::Published->value,
            $threshold,
        );

        return [
            'orphaned' => $this->countQuery($orphanedQuery),
            'stale' => $this->countQuery($staleQuery),
        ];
    }

    /**
     * Runs a COUNT(*) query and returns the resulting integer.
     */
    private function countQuery(string $query): int
    {
        $database = $this->configuration->getDb();
        $result = $database->query($query);

        if ($result === false) {
            return 0;
        }

        $row = $database->fetchObject($result);

        return is_object($row) ? (int) $row->num : 0;
    }

    /**
     * Returns true if saving the order of the sticky faqs was successfully.
     *
     * @param array<int|string> $faqIds Order of record id's
     * @param int[] $currentGroups
     */
    public function setStickyFaqOrder(array $faqIds, int $currentUserId = -1, array $currentGroups = [-1]): bool
    {
        $faqIds = $this->sanitizeFaqIds($faqIds);

        foreach ($faqIds as $faqId) {
            if (!$this->isPermittedByRecordAcl($faqId, $currentUserId, $currentGroups)) {
                return false;
            }
        }

        $normalizedFaqIds = array_map(static fn($faqId): int => (int) $faqId, $faqIds);
        $count = 1;
        $counter = count($normalizedFaqIds);
        for ($i = 0; $i < $counter; ++$i) {
            $query = sprintf(
                'UPDATE %sfaqdata SET sticky_order=%d WHERE id=%d',
                Database::getTablePrefix(),
                $count,
                $normalizedFaqIds[$i],
            );
            $this->configuration->getDb()->query($query);
            ++$count;
        }

        return true;
    }

    public function setLanguage(string $language): Faq
    {
        $this->language = $language;
        return $this;
    }

    public function getLanguage(): ?string
    {
        return $this->language;
    }

    /**
     * Whether the record ACL (faqdata_user, and faqdata_group with group support) admits the
     * user to the FAQ. An FAQ that does not exist admits nobody.
     *
     * @param int[] $currentGroups
     */
    public function isPermittedByRecordAcl(int $faqId, int $currentUserId, array $currentGroups): bool
    {
        $query = $this->configuration->get(item: 'security.permLevel') !== 'basic'
            ? $this->buildGroupAwareFaqAccessQuery($faqId, $currentUserId, $currentGroups)
            : $this->buildBasicFaqAccessQuery($faqId, $currentUserId);

        $result = $this->configuration->getDb()->query($query);
        $row = $this->configuration->getDb()->fetchObject($result);

        return is_object($row);
    }

    /**
     * @param int[] $currentGroups
     */
    private function buildGroupAwareFaqAccessQuery(int $faqId, int $currentUserId, array $currentGroups): string
    {
        $groupIds = $this->sanitizePermissionIds($currentGroups);

        return sprintf('SELECT id FROM %1$sfaqdata fd WHERE fd.id = %2$d AND (
                EXISTS (
                    SELECT 1 FROM %1$sfaqdata_user fdu
                    WHERE fdu.record_id = fd.id AND fdu.user_id IN (-1, %3$d)
                )
                OR EXISTS (
                    SELECT 1 FROM %1$sfaqdata_group fdg
                    WHERE fdg.record_id = fd.id AND fdg.group_id IN (%4$s)
                )
                OR (
                    NOT EXISTS (SELECT 1 FROM %1$sfaqdata_user fdu_all WHERE fdu_all.record_id = fd.id)
                    AND NOT EXISTS (SELECT 1 FROM %1$sfaqdata_group fdg_all WHERE fdg_all.record_id = fd.id)
                )
            )', Database::getTablePrefix(), $faqId, $currentUserId, implode(', ', $groupIds));
    }

    private function buildBasicFaqAccessQuery(int $faqId, int $currentUserId): string
    {
        return sprintf('SELECT id FROM %1$sfaqdata fd WHERE fd.id = %2$d AND (
                EXISTS (
                    SELECT 1 FROM %1$sfaqdata_user fdu
                    WHERE fdu.record_id = fd.id AND fdu.user_id IN (-1, %3$d)
                )
                OR NOT EXISTS (
                    SELECT 1 FROM %1$sfaqdata_user fdu_all WHERE fdu_all.record_id = fd.id
                )
            )', Database::getTablePrefix(), $faqId, $currentUserId);
    }

    /**
     * @param array<int|string> $faqIds
     * @return int[]
     */
    private function sanitizeFaqIds(array $faqIds): array
    {
        $sanitizedFaqIds = array_map(static fn(int|string $faqId): int => (int) $faqId, $faqIds);
        $sanitizedFaqIds = array_filter($sanitizedFaqIds, static fn(int $faqId): bool => $faqId > 0);

        return array_values(array_unique($sanitizedFaqIds));
    }

    /**
     * @param array<int|string> $permissionIds
     * @return int[]
     */
    private function sanitizePermissionIds(array $permissionIds): array
    {
        $sanitizedPermissionIds = array_map(
            static fn(int|string $permissionId): int => (int) $permissionId,
            $permissionIds,
        );
        $sanitizedPermissionIds = array_values(array_unique($sanitizedPermissionIds));

        return $sanitizedPermissionIds === [] ? [-1] : $sanitizedPermissionIds;
    }
}
