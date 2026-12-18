<?php

/**
 * Startpage category class.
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
 * @since     2024-04-01
 */

declare(strict_types=1);

namespace phpMyFAQ\Category;

use phpMyFAQ\Category\Permission\CategoryPermissionService;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Instance\ImageDirectory;
use phpMyFAQ\Link;
use phpMyFAQ\Link\Util\TitleSlugifier;

class Startpage
{
    private int $user = -1;

    /** @var int[] */
    private array $groups = [-1];

    private string $language = '';

    public function __construct(
        private readonly Configuration $configuration,
    ) {
    }

    public function setUser(int $user): Startpage
    {
        $this->user = $user;
        return $this;
    }

    /**
     * @param int[] $groups
     */
    public function setGroups(array $groups): Startpage
    {
        $this->groups = $groups;
        return $this;
    }

    public function setLanguage(string $language): Startpage
    {
        $this->language = $language;
        return $this;
    }

    /**
     * Gets all categories and write them in an array.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getCategories(): array
    {
        $categories = [];
        $where = '';

        if (preg_match("/^[a-z\-]{2,}$/", $this->language)) {
            $where = "AND fc.lang = '" . $this->configuration->getDb()->escape($this->language) . "'";
        }

        $query = sprintf(
            '
            SELECT
                fc.id AS id,
                fc.lang AS lang,
                fc.parent_id AS parent_id,
                fc.name AS name,
                fc.description AS description,
                fc.user_id AS user_id,
                fc.group_id AS group_id,
                fc.active AS active,
                fc.image AS image,
                fc.show_home AS show_home,
                fco.position AS position
            FROM
                %sfaqcategories fc
            LEFT JOIN
                %sfaqcategory_group fg
            ON
                fc.id = fg.category_id
            LEFT JOIN
                %sfaqcategory_order fco
            ON
                fc.id = fco.category_id
            LEFT JOIN
                %sfaqcategory_user fu
            ON
                fc.id = fu.category_id
            %s
            AND
                fc.show_home = 1
                %s
            GROUP BY
                fc.id, fc.lang, fc.parent_id, fc.name, fc.description, fc.user_id, fc.group_id, fc.active, fc.image, 
                fc.show_home, fco.position
            ORDER BY
                fco.position, fc.id ASC

                ',
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            new CategoryPermissionService()->buildWhereClause($this->groups, $this->user),
            $where,
        );

        $result = $this->configuration->getDb()->query($query);

        $imageDirectory = ImageDirectory::ofCurrentInstance();

        while (true) {
            $row = $this->configuration->getDb()->fetchArray($result);
            if ($row === false || $row === null || $row === []) {
                break;
            }

            // Names and descriptions are stored entity-encoded, the Twig template escapes them on output
            $name = html_entity_decode((string) $row['name'], ENT_QUOTES | ENT_HTML5, encoding: 'UTF-8');
            $description = html_entity_decode((string) $row['description'], ENT_QUOTES | ENT_HTML5, encoding: 'UTF-8');
            $link = sprintf('./category/%d/%s.html', (int) $row['id'], TitleSlugifier::slug($name));
            $image = '' === $row['image'] ? '' : $imageDirectory->urlPathOf((string) $row['image']);

            $category = [
                'id' => (int) $row['id'],
                'url' => $link,
                'name' => $name,
                'description' => $description,
                'image' => $image,
            ];

            $categories[] = $category;
        }

        return $categories;
    }
}
