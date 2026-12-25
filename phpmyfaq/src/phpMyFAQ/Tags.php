<?php

/**
 * The main Tags class.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @author    Matteo Scaramuccia <matteo@scaramuccia.com>
 * @author    Georgi Korchev <korchev@yahoo.com>
 * @copyright 2006-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2006-08-10
 */

declare(strict_types=1);

namespace phpMyFAQ;

use phpMyFAQ\Entity\Tag;
use phpMyFAQ\Faq\QueryHelper;

/**
 * Class Tags
 *
 * Manages FAQ tags with support for permission-based filtering.
 * Tags are filtered based on user and group permissions to ensure
 * that only tags from FAQs the current user can access are displayed.
 *
 * @package phpMyFAQ
 */
class Tags
{
    private int $user = -1;

    /** @var array<int> */
    private array $groups = [-1];

    private bool $bypassPermissionCheck = false;

    /**
     * Constructor.
     */
    public function __construct(
        private readonly Configuration $configuration,
    ) {
    }

    /**
     * Sets the user.
     */
    public function setUser(int $userId = -1): Tags
    {
        $this->user = $userId;
        return $this;
    }

    /**
     * Sets the groups.
     *
     * @param array<int> $groups Array of group IDs
     */
    public function setGroups(array $groups): Tags
    {
        // Ensure all values are integers for security
        $this->groups = array_map('intval', $groups);
        return $this;
    }

    /**
     * Disables permission filtering. Use in admin contexts where the
     * caller has already enforced authorization and must see all tags.
     */
    public function setBypassPermissionCheck(bool $bypass = true): Tags
    {
        $this->bypassPermissionCheck = $bypass;
        return $this;
    }

    /**
     * Returns all tags for a FAQ record.
     *
     * @param int $recordId Record ID
     */
    public function getAllLinkTagsById(int $recordId): string
    {
        $tagListing = '';

        foreach ($this->getAllTagsById($recordId) as $taggingId => $taggingName) {
            $title = Strings::htmlentities($taggingName);
            $url = sprintf(
                '%sindex.php?action=search&tagging_id=%d',
                $this->configuration->getDefaultUrl(),
                $taggingId,
            );
            $oLink = new Link($url, $this->configuration);
            $oLink->setTitle($title);
            $oLink->text = $title;
            $oLink->tooltip = $title;
            $oLink->class = 'btn btn-outline-primary';
            $tagListing .= $oLink->toHtmlAnchor() . ' ';
        }

        return '' === $tagListing ? '-' : Strings::substr($tagListing, 0, -1);
    }

    /**
     * Returns all tags for a FAQ record.
     *
     * @param int $recordId Record ID
     * @return array<int, string>
     */
    public function getAllTagsById(int $recordId): array
    {
        $tags = [];

        $query = sprintf(
            '
            SELECT
                dt.tagging_id AS tagging_id, 
                t.tagging_name AS tagging_name
            FROM
                %sfaqdata_tags dt, %sfaqtags t
            WHERE
                dt.record_id = %d
            AND
                dt.tagging_id = t.tagging_id
            ORDER BY
                t.tagging_name',
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            $recordId,
        );

        $result = $this->configuration->getDb()->query($query);
        if ($result) {
            while ($row = $this->configuration->getDb()->fetchObject($result)) {
                $tags[$row->tagging_id] = $row->tagging_name;
            }
        }

        return $tags;
    }

    /**
     * Saves all tags from a FAQ record.
     *
     * @param int $recordId Record ID
     * @param array<int, string> $tags Array of tags
     */
    public function create(int $recordId, array $tags): bool
    {
        $currentTags = $this->getAllTags();
        $registeredTags = [];

        // Delete all tag references for the faq record
        if ($tags !== []) {
            $this->deleteByRecordId($recordId);
        }

        // Store tags and references for the faq record
        foreach ($tags as $tag) {
            $tag = trim($tag);
            if (Strings::strlen($tag) > 0 && !in_array($tag, $registeredTags, true)) {
                if (!in_array(Strings::strtolower($tag), array_map(['phpMyFAQ\Strings', 'strtolower'], $currentTags))) {
                    // Create the new tag
                    $newTagId = $this->configuration->getDb()->nextId(
                        Database::getTablePrefix() . 'faqtags',
                        'tagging_id',
                    );
                    $query = sprintf(
                        "INSERT INTO %sfaqtags (tagging_id, tagging_name) VALUES (%d, '%s')",
                        Database::getTablePrefix(),
                        $newTagId,
                        $this->configuration->getDb()->escape($tag),
                    );
                    $this->configuration->getDb()->query($query);

                    // Add the tag reference for the faq record
                    $query = sprintf(
                        'INSERT INTO %sfaqdata_tags (record_id, tagging_id) VALUES (%d, %d)',
                        Database::getTablePrefix(),
                        $recordId,
                        $newTagId,
                    );
                } else {
                    // Add the tag reference for the faq record
                    $query = sprintf(
                        'INSERT INTO %sfaqdata_tags (record_id, tagging_id) VALUES (%d, %d)',
                        Database::getTablePrefix(),
                        $recordId,
                        array_search(
                            Strings::strtolower($tag),
                            array_map(['phpMyFAQ\Strings', 'strtolower'], $currentTags),
                            true,
                        ),
                    );
                }

                $this->configuration->getDb()->query($query);
                $registeredTags[] = $tag;
            }
        }

        return true;
    }

    /**
     * Returns all tags.
     *
     * @param string|null $search Move the returned result set to be the result of a start-with search
     * @param int $limit Limit the returned result set
     * @param bool $showInactive Show inactive tags
     * @return array<int, string>
     */
    public function getAllTags(
        ?string $search = null,
        int $limit = PMF_TAGS_CLOUD_RESULT_SET_SIZE,
        bool $showInactive = false,
    ): array {
        $allTags = [];

        $like = match (Database::getType()) {
            'pgsql' => 'ILIKE',
            default => 'LIKE',
        };

        // Build permission check for user and groups
        $permissionCheck = $this->buildPermissionCheck();

        $query = sprintf(
            '
            SELECT
                MIN(t.tagging_id) AS tagging_id, t.tagging_name AS tagging_name
            FROM
                %sfaqtags t
            LEFT JOIN
                %sfaqdata_tags dt
            ON
                dt.tagging_id = t.tagging_id
            LEFT JOIN
                %sfaqdata d
            ON
                d.id = dt.record_id
            LEFT JOIN
                %sfaqdata_user fdu
            ON
                d.id = fdu.record_id
            LEFT JOIN
                %sfaqdata_group fdg
            ON
                d.id = fdg.record_id
            WHERE
                1=1
                %s
                %s
                %s
            GROUP BY
                tagging_name
            ORDER BY
                tagging_name ASC',
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            $showInactive ? '' : 'AND ' . QueryHelper::queryPublished(alias: 'd'),
            isset($search) && $search !== ''
                ? 'AND tagging_name ' . $like . " '" . $this->configuration->getDb()->escape($search) . "%'"
                : '',
            $permissionCheck,
        );

        $result = $this->configuration->getDb()->query($query);

        if ($result) {
            $i = 0;
            while ($row = $this->configuration->getDb()->fetchObject($result)) {
                if ($i < $limit) {
                    $allTags[$row->tagging_id] = $row->tagging_name;
                } else {
                    break;
                }

                ++$i;
            }
        }

        return array_unique($allTags);
    }

    /**
     * Deletes all tags from a given record id.
     *
     * @param int $recordId Record ID
     */
    public function deleteByRecordId(int $recordId): bool
    {
        $query = sprintf('DELETE FROM %sfaqdata_tags WHERE record_id = %d', Database::getTablePrefix(), $recordId);

        return (bool) $this->configuration->getDb()->query($query);
    }

    /**
     * Updates a tag.
     */
    public function update(Tag $tag): bool
    {
        $query = sprintf(
            "UPDATE %sfaqtags SET tagging_name = '%s' WHERE tagging_id = %d",
            Database::getTablePrefix(),
            $this->configuration->getDb()->escape($tag->getName()),
            $tag->getId(),
        );

        return (bool) $this->configuration->getDb()->query($query);
    }

    /**
     * Deletes a given tag.
     */
    public function delete(int $tagId): bool
    {
        $query = sprintf('DELETE FROM %sfaqtags WHERE tagging_id = %d', Database::getTablePrefix(), $tagId);

        $this->configuration->getDb()->query($query);

        $query = sprintf('DELETE FROM %sfaqdata_tags WHERE tagging_id = %d', Database::getTablePrefix(), $tagId);

        return (bool) $this->configuration->getDb()->query($query);
    }

    /**
     * Returns the FAQ record IDs where all tags are included. Only published FAQs the current user
     * may read are returned, see setUser() and setGroups().
     *
     * @param array<int, int> $arrayOfTags Array of Tags
     * @return array<int, int>
     */
    public function getFaqsByIntersectionTags(array $arrayOfTags): array
    {
        $db = $this->configuration->getDb();
        $escapedTags = array_map(static fn($tag): string => $db->escape((string) $tag), $arrayOfTags);

        // DISTINCT, because the joined permission tables can return more than one row per tag
        $query = sprintf(
            "
            SELECT
                td.record_id AS record_id
            FROM
                %sfaqdata_tags td
            JOIN
                %sfaqtags t ON (td.tagging_id = t.tagging_id)
            JOIN
                %sfaqdata d ON (td.record_id = d.id)
            LEFT JOIN
                %sfaqdata_user fdu ON d.id = fdu.record_id
            LEFT JOIN
                %sfaqdata_group fdg ON d.id = fdg.record_id
            WHERE
                (t.tagging_name IN ('%s'))
            AND
                (d.lang = '%s')
            AND
                %s
                %s
            GROUP BY
                td.record_id
            HAVING
                COUNT(DISTINCT td.tagging_id) = %d
            ORDER BY
                td.record_id",
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            implode("', '", $escapedTags),
            $db->escape($this->configuration->getLanguage()->getLanguage()),
            QueryHelper::queryPublished(alias: 'd'),
            $this->buildPermissionCheck(),
            count($arrayOfTags),
        );

        $records = [];
        $result = $this->configuration->getDb()->query($query);
        while ($row = $this->configuration->getDb()->fetchObject($result)) {
            $records[] = $row->record_id;
        }

        return $records;
    }

    /**
     * Returns all FAQ record IDs for the given tag. Only published FAQs the current user may read
     * are returned, see setUser() and setGroups().
     *
     * @param int $tagId Tagging ID
     * @return array<int>
     */
    public function getFaqsByTagId(int $tagId): array
    {
        $query = sprintf(
            '
            SELECT
                dt.record_id AS record_id
            FROM
                %sfaqdata_tags dt
            JOIN
                %sfaqdata d ON d.id = dt.record_id
            LEFT JOIN
                %sfaqdata_user fdu ON d.id = fdu.record_id
            LEFT JOIN
                %sfaqdata_group fdg ON d.id = fdg.record_id
            WHERE
                dt.tagging_id = %d
            AND
                %s
                %s
            GROUP BY
                dt.record_id
            ORDER BY
                dt.record_id',
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            $tagId,
            QueryHelper::queryPublished(alias: 'd'),
            $this->buildPermissionCheck(),
        );

        $records = [];
        $result = $this->configuration->getDb()->query($query);
        while ($row = $this->configuration->getDb()->fetchObject($result)) {
            $records[] = $row->record_id;
        }

        return $records;
    }

    /**
     * @param int $limit Specify the maximum number of records to return
     * @return array<int, int>
     */
    public function getPopularTags(int $limit = 0): array
    {
        $tags = [];

        // Build permission check for user and groups
        $permissionCheck = $this->buildPermissionCheck();

        $query = sprintf(
            "
            SELECT
                COUNT(dt.record_id) as freq, dt.tagging_id
            FROM
                %sfaqdata_tags dt
            JOIN
                %sfaqdata d ON d.id = dt.record_id
            LEFT JOIN
                %sfaqdata_user fdu ON d.id = fdu.record_id
            LEFT JOIN
                %sfaqdata_group fdg ON d.id = fdg.record_id
            WHERE
                d.lang = '%s'
                AND %s
                %s
            GROUP BY dt.tagging_id
            ORDER BY freq DESC",
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            $this->configuration->getLanguage()->getLanguage(),
            QueryHelper::queryPublished(alias: 'd'),
            $permissionCheck,
        );

        $result = $this->configuration->getDb()->query($query);

        if ($result) {
            while ($row = $this->configuration->getDb()->fetchObject($result)) {
                $tags[$row->tagging_id] = $row->freq;
                if (--$limit === 0) {
                    break;
                }
            }
        }

        return $tags;
    }

    /**
     * Returns the tagged item.
     *
     * @param int $tagId Tagging ID
     */
    public function getTagNameById(int $tagId): string
    {
        $query = sprintf(
            'SELECT tagging_name FROM %sfaqtags WHERE tagging_id = %d',
            Database::getTablePrefix(),
            $tagId,
        );

        $result = $this->configuration->getDb()->query($query);
        if ($row = $this->configuration->getDb()->fetchObject($result)) {
            return $row->tagging_name;
        }

        return '';
    }

    /**
     * Returns the popular Tags as an array
     *
     * @return array<int, array<string, int|string>>
     */
    public function getPopularTagsAsArray(int $limit = 0): array
    {
        $data = [];
        foreach ($this->getPopularTags($limit) as $tagId => $tagFreq) {
            $tagName = $this->getTagNameById($tagId);
            $data[] = [
                'tagId' => $tagId,
                'tagName' => $tagName,
                'tagFrequency' => $tagFreq,
            ];
        }

        return $data;
    }

    /**
     * Builds the permission check SQL clause based on user and groups.
     * This ensures that only tags from FAQs that the current user has permission to view are included.
     *
     * @return string SQL WHERE clause for permission filtering
     */
    private function buildPermissionCheck(): string
    {
        if ($this->bypassPermissionCheck) {
            return '';
        }

        $groupSupport = $this->configuration->get(item: 'security.permLevel') !== 'basic';

        // The permissions of the category override the permissions of the FAQ itself
        $queryHelper = new QueryHelper($this->user, $this->groups);
        $categoryCheck = $queryHelper->queryCategoryPermission($groupSupport, relationAlias: null, faqAlias: 'd');

        return $this->buildRecordPermissionCheck($groupSupport) . ' ' . $categoryCheck;
    }

    private function buildRecordPermissionCheck(bool $groupSupport): string
    {
        $groupList = $this->normalizePermissionGroups();

        if ($groupSupport) {
            if (-1 === $this->user) {
                // Anonymous user: the group has to match and the FAQ must be open to all users
                return sprintf('AND fdg.group_id IN (%s) AND fdu.user_id = -1', $groupList);
            }

            // Both dimensions have to match, same semantics as Faq\QueryHelper::queryPermission()
            return sprintf(
                'AND fdg.group_id IN (%s) AND ( fdu.user_id = -1 OR fdu.user_id = %d )',
                $groupList,
                (int) $this->user,
            );
        }

        // Basic permission level - only user permissions
        if (-1 !== $this->user) {
            return sprintf('AND ( fdu.user_id = %d OR fdu.user_id = -1 )', (int) $this->user);
        }

        // Anonymous user with basic permission level
        return 'AND fdu.user_id = -1';
    }

    private function normalizePermissionGroups(): string
    {
        $normalizedGroups = array_map(static fn($group): int => (int) $group, $this->groups);

        return $normalizedGroups === [] ? '-1' : implode(', ', $normalizedGroups);
    }
}
