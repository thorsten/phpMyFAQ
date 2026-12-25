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
use phpMyFAQ\Faq\ReadScope;
use phpMyFAQ\Faq\StatusScope;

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

    /** Resolved by setUser(); null leaves the read gate off, as for anonymous requesters. */
    private ?ReadScope $readScope = null;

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
        $this->readScope = ReadScope::forUserId($this->configuration, $userId);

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
        $this->groups = array_map(intval(...), $groups);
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
            $url = sprintf('%ssearch.html?tagging_id=%d', $this->configuration->getDefaultUrl(), $taggingId);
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
            while (true) {
                $row = $this->configuration->getDb()->fetchObject($result);
                if (!$row instanceof \stdClass) {
                    break;
                }

                $tags[(int) $row->tagging_id] = (string) $row->tagging_name;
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
        $existingTagIds = $this->fetchTagIdsByLowercaseName();
        $registeredTags = [];

        // Delete all tag references for the faq record
        if ($tags !== []) {
            $this->deleteByRecordId($recordId);
        }

        // Store tags and references for the faq record
        foreach ($tags as $tag) {
            $tag = trim($tag);
            $tagKey = Strings::strtolower($tag);
            if (Strings::strlen($tag) > 0 && !in_array($tagKey, $registeredTags, strict: true)) {
                $query = '';
                $existingTagId = $existingTagIds[$tagKey] ?? false;

                if ($existingTagId === false) {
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
                    $existingTagIds[$tagKey] = $newTagId;

                    // Add the tag reference for the faq record
                    $query = sprintf(
                        'INSERT INTO %sfaqdata_tags (record_id, tagging_id) VALUES (%d, %d)',
                        Database::getTablePrefix(),
                        $recordId,
                        $newTagId,
                    );
                }

                if ($existingTagId !== false) {
                    // Add the tag reference for the faq record
                    $query = sprintf(
                        'INSERT INTO %sfaqdata_tags (record_id, tagging_id) VALUES (%d, %d)',
                        Database::getTablePrefix(),
                        $recordId,
                        $existingTagId,
                    );
                }

                if ($query !== '') {
                    $this->configuration->getDb()->query($query);
                }

                $registeredTags[] = $tagKey;
            }
        }

        return true;
    }

    /**
     * Maps the lower-cased name of every stored tag to its ID, straight from the tag table.
     *
     * Saving tags must find a tag whatever FAQs use it: getAllTags() only lists the tags of
     * published FAQs the current user may read and stops after the tag cloud size, so tags of
     * drafts or tags beyond that size would be created a second time.
     *
     * @return array<string, int>
     */
    private function fetchTagIdsByLowercaseName(): array
    {
        $tagIds = [];

        $query = sprintf(
            'SELECT tagging_id, tagging_name FROM %sfaqtags ORDER BY tagging_id DESC',
            Database::getTablePrefix(),
        );

        $result = $this->configuration->getDb()->query($query);
        if (!$result) {
            return $tagIds;
        }

        while (true) {
            $row = $this->configuration->getDb()->fetchObject($result);
            if (!$row instanceof \stdClass) {
                break;
            }

            // Descending order: of already duplicated names the lowest ID wins.
            $tagIds[Strings::strtolower((string) $row->tagging_name)] = (int) $row->tagging_id;
        }

        return $tagIds;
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
            'pgsql', 'pdo_pgsql' => 'ILIKE',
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
            $showInactive ? '' : $this->statusScope()->toSqlFragment('d'),
            $search !== null && $search !== ''
                ? 'AND tagging_name '
                . $like
                . " '"
                . $this->configuration->getDb()->escape($this->escapeLikeWildcards($search))
                . "%' ESCAPE '|'"
                : '',
            $permissionCheck,
        );

        $result = $this->configuration->getDb()->query($query);

        if ($result) {
            $i = 0;
            while (true) {
                $row = $this->configuration->getDb()->fetchObject($result);
                if (!$row instanceof \stdClass) {
                    break;
                }

                if ($i >= $limit) {
                    break;
                }

                $allTags[(int) $row->tagging_id] = (string) $row->tagging_name;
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
     * Returns the FAQ record IDs where all tags are included.
     *
     * @param array<int, string> $arrayOfTags Array of tag names
     * @return array<int, int>
     */
    public function getFaqsByIntersectionTags(array $arrayOfTags): array
    {
        $db = $this->configuration->getDb();
        $escapedTags = array_map($db->escape(...), $arrayOfTags);

        // The IDs, their number and their other tags are shown to readers, so only FAQs the
        // current user may read count. Several access rows of one FAQ multiply its joined rows:
        // count the distinct tags, not the rows.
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
                %sfaqdata_user fdu ON (d.id = fdu.record_id)
            LEFT JOIN
                %sfaqdata_group fdg ON (d.id = fdg.record_id)
            WHERE
                (t.tagging_name IN ('%s'))
            AND
                (d.lang = '%s')
                %s
                %s
            GROUP BY
                td.record_id
            HAVING
                COUNT(DISTINCT td.tagging_id) = %d",
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            implode("', '", $escapedTags),
            $db->escape($this->configuration->getLanguage()->getLanguage()),
            StatusScope::visibleToReaders()->toSqlFragment('d'),
            $this->buildPermissionCheck(),
            count($arrayOfTags),
        );

        $records = [];
        $result = $this->configuration->getDb()->query($query);
        if ($result) {
            while (true) {
                $row = $this->configuration->getDb()->fetchObject($result);
                if (!$row instanceof \stdClass) {
                    break;
                }

                $records[] = (int) $row->record_id;
            }
        }

        return $records;
    }

    /**
     * Returns all FAQ record IDs where all tags are included.
     *
     * @param int $tagId Tagging ID
     * @return array<int>
     */
    public function getFaqsByTagId(int $tagId): array
    {
        // The IDs are handed to readers (public API), so a tag must not reveal that a draft,
        // scheduled, expired or access-restricted FAQ carries it.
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
                %s
                %s
            GROUP BY
                dt.record_id',
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            $tagId,
            StatusScope::visibleToReaders()->toSqlFragment('d'),
            $this->buildPermissionCheck(),
        );

        $records = [];
        $result = $this->configuration->getDb()->query($query);
        if ($result) {
            while (true) {
                $row = $this->configuration->getDb()->fetchObject($result);
                if (!$row instanceof \stdClass) {
                    break;
                }

                $records[] = (int) $row->record_id;
            }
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
                %s
                %s
            GROUP BY dt.tagging_id
            ORDER BY freq DESC",
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            $this->configuration->getDb()->escape($this->configuration->getLanguage()->getLanguage()),
            StatusScope::visibleToReaders()->toSqlFragment('d'),
            $permissionCheck,
        );

        $result = $this->configuration->getDb()->query($query);

        if ($result) {
            while (true) {
                $row = $this->configuration->getDb()->fetchObject($result);
                if (!$row instanceof \stdClass) {
                    break;
                }

                $tags[(int) $row->tagging_id] = (int) $row->freq;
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
        $row = $result ? $this->configuration->getDb()->fetchObject($result) : false;
        if ($row instanceof \stdClass) {
            return (string) $row->tagging_name;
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
     * Readers only get the tags of FAQs they can open: published and inside the publication
     * window. The administration (permission check bypassed) keeps listing the tags of every
     * published FAQ, so the tag of a scheduled or expired FAQ stays manageable.
     */
    private function statusScope(): StatusScope
    {
        return $this->bypassPermissionCheck ? StatusScope::publishedOnly() : StatusScope::visibleToReaders();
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
        $groupList = $this->normalizePermissionGroups();

        // Tags alias faqdata as "d", so the read scope has to be rendered for that alias.
        $readScope = ($this->readScope ?? ReadScope::unrestricted())->toSqlFragment('d');

        $recordAccess = match (true) {
            // Anonymous user: the group has to match and the FAQ must be open to all users
            $groupSupport && -1 === $this->user => sprintf('AND fdg.group_id IN (%s) AND fdu.user_id = -1', $groupList),
            // Both dimensions have to match, same semantics as Faq\QueryHelper::queryPermission()
            $groupSupport => sprintf(
                'AND fdg.group_id IN (%s) AND ( fdu.user_id = -1 OR fdu.user_id = %d )',
                $groupList,
                (int) $this->user,
            ),
            // Basic permission level - only user permissions
            -1 !== $this->user => sprintf('AND ( fdu.user_id = %d OR fdu.user_id = -1 )', (int) $this->user),
            // Anonymous user with basic permission level
            default => 'AND fdu.user_id = -1',
        };

        // The permissions of the categories override those of their FAQs.
        $categoryAccess = new QueryHelper(
            (int) $this->user,
            $this->groups,
            $this->readScope ?? ReadScope::unrestricted(),
        )->queryAnyCategoryPermission($groupSupport, 'd');

        return $recordAccess . ' ' . $categoryAccess . $readScope;
    }

    private function normalizePermissionGroups(): string
    {
        $normalizedGroups = array_map(static fn($group): int => (int) $group, $this->groups);

        return $normalizedGroups === [] ? '-1' : implode(', ', $normalizedGroups);
    }

    /**
     * Escapes LIKE metacharacters so a search term cannot widen into a wildcard match.
     */
    private function escapeLikeWildcards(string $term): string
    {
        return str_replace(['|', '%', '_'], ['||', '|%', '|_'], $term);
    }
}
