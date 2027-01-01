<?php

/**
 * Cache for category data.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2025-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2025-10-20
 */

declare(strict_types=1);

namespace phpMyFAQ\Category;

/**
 * Manages cached category data structures.
 * Consolidates all internal cache arrays from the legacy Category class.
 */
final class CategoryCache
{
    /**
     * The categories as an array.
     * @var array<int, array<string, mixed>>
     */
    private array $categories = [];

    /**
     * The category names as an array indexed by category ID.
     * @var array<int, array<string, mixed>>
     */
    private array $categoryNames = [];

    /**
     * The tree with the tabs.
     * @var array<int, array<string, mixed>>
     */
    private array $treeTab = [];

    /**
     * The category tree.
     * @var array<int, array<string, mixed>>
     */
    private array $catTree = [];

    /**
     * The children nodes: parentId => [childId => &categoryRow]
     * @var array<int, array<int, array<string, mixed>>>
     */
    private array $children = [];

    /** @return array<int, array<string, mixed>> */
    public function getCategories(): array
    {
        return $this->categories;
    }

    /** @param array<int, array<string, mixed>> $categories */
    public function setCategories(array $categories): void
    {
        $this->categories = $categories;
    }

    /** @param array<string, mixed> $category */
    public function addCategory(int $id, array $category): void
    {
        $this->categories[$id] = $category;
    }

    /** @return array<int, array<string, mixed>> */
    public function getCategoryNames(): array
    {
        return $this->categoryNames;
    }

    /** @param array<int, array<string, mixed>> $categoryNames */
    public function setCategoryNames(array $categoryNames): void
    {
        $this->categoryNames = $categoryNames;
    }

    /** @param array<string, mixed> $categoryName */
    public function addCategoryName(int $id, array $categoryName): void
    {
        $this->categoryNames[$id] = $categoryName;
    }

    /** @return array<string, mixed> */
    public function getCategoryName(int $id): array
    {
        return $this->categoryNames[$id] ?? [];
    }

    /** @return array<int, array<string, mixed>> */
    public function getTreeTab(): array
    {
        return $this->treeTab;
    }

    /** @param array<int, array<string, mixed>> $treeTab */
    public function setTreeTab(array $treeTab): void
    {
        $this->treeTab = $treeTab;
    }

    /** @param array<string, mixed> $entry */
    public function addTreeTabEntry(array $entry): void
    {
        $this->treeTab[] = $entry;
    }

    /** @param array<string, mixed> $entry */
    public function updateTreeTabEntry(int $index, array $entry): void
    {
        if (array_key_exists($index, $this->treeTab)) {
            $this->treeTab[$index] = array_merge($this->treeTab[$index], $entry);
        }
    }

    /** @return array<string, mixed>|null */
    public function getTreeTabEntry(int $index): ?array
    {
        return $this->treeTab[$index] ?? null;
    }

    public function countTreeTab(): int
    {
        return count($this->treeTab);
    }

    /** @return array<int, array<string, mixed>> */
    public function getCatTree(): array
    {
        return $this->catTree;
    }

    /** @param array<int, array<string, mixed>> $catTree */
    public function setCatTree(array $catTree): void
    {
        $this->catTree = $catTree;
    }

    /** @return array<int, array<int, array<string, mixed>>> */
    public function getChildren(): array
    {
        return $this->children;
    }

    /** @param array<int, array<int, array<string, mixed>>> $children */
    public function setChildren(array $children): void
    {
        $this->children = $children;
    }

    /** @param array<string, mixed> $categoryRef */
    public function addChild(int $parentId, int $childId, array &$categoryRef): void
    {
        $this->children[$parentId][$childId] = &$categoryRef;
    }

    /** @return array<int, array<string, mixed>> */
    public function getChildrenOfParent(int $parentId): array
    {
        return $this->children[$parentId] ?? [];
    }

    /**
     * Clears all cached data.
     */
    public function clear(): void
    {
        $this->categories = [];
        $this->categoryNames = [];
        $this->treeTab = [];
        $this->catTree = [];
        $this->children = [];
    }
}
