<?php

/**
 * A user holding one right, with the scope the right reaches them in, and the placement rules.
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
 * @since     2026-12-12
 */

declare(strict_types=1);

namespace phpMyFAQ\Security\ObjectAccess;

use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\RightScope;
use phpMyFAQ\Security\AccessVerdict;

/**
 * A user holding one right, with the scope the right reaches them in. Answers whether the right
 * covers a placement; this is the only place those rules are written down.
 */
final readonly class RightHolder
{
    public function __construct(
        public PermissionType $right,
        public RightScope $scope,
        public bool $isSuperAdmin,
    ) {
    }

    public function mayActIn(Placement $placement): AccessVerdict
    {
        $language = $placement->language;
        $categoryIds = $placement->categoryIds;

        // The language on its own first: it also rejects language codes that are not supported.
        if ($language !== null && !$this->holdsRightInLanguage($language)) {
            return $this->forbidden(sprintf('for language "%s"', $language));
        }

        if ($categoryIds === null) {
            return AccessVerdict::granted();
        }

        if ($language === null) {
            return $this->mayActInCategories($categoryIds);
        }

        // Content without a category is covered only by a grant that is not category-restricted.
        if ($categoryIds === [] && !$this->scope->allowsUncategorized($language)) {
            return $this->forbidden(sprintf('for uncategorized content in language "%s"', $language));
        }

        // A single grant has to cover the category and the language.
        $uncovered = array_find(
            $categoryIds,
            fn(int $categoryId): bool => !$this->scope->allowsCategory($categoryId, $language),
        );

        return $uncovered === null
            ? AccessVerdict::granted()
            : $this->forbidden(sprintf('for category %d in language "%s"', $uncovered, $language));
    }

    /**
     * The whole category tree is covered only when one grant is restricted neither by category nor
     * by language. The order of the tree applies to every language, so a restriction to languages
     * alone does not cover it either. A superadmin holds every right unrestricted.
     */
    public function mayActInWholeCategoryTree(): AccessVerdict
    {
        return $this->scope->isUnrestricted()
            ? AccessVerdict::granted()
            : $this->forbidden('to reorder the category tree');
    }

    /**
     * @param list<int> $categoryIds
     */
    private function mayActInCategories(array $categoryIds): AccessVerdict
    {
        if ($categoryIds === [] && $this->scope->categoryIdsInAnyLanguage() !== null) {
            return $this->forbidden('for uncategorized content');
        }

        $uncovered = array_find(
            $categoryIds,
            fn(int $categoryId): bool => !$this->scope->allowsCategoryInAnyLanguage($categoryId),
        );

        return $uncovered === null
            ? AccessVerdict::granted()
            : $this->forbidden(sprintf('for category %d', $uncovered));
    }

    /**
     * A language code that is not supported is covered for nobody but superadmins, so a made-up
     * code cannot pass as "unrestricted".
     */
    private function holdsRightInLanguage(string $language): bool
    {
        if (!$this->isSuperAdmin && !Language::isASupportedLanguage($language)) {
            return false;
        }

        return $this->scope->allowsLanguageInAnyCategory($language);
    }

    private function forbidden(string $where): AccessVerdict
    {
        return AccessVerdict::forbidden(sprintf('User has no "%s" permission %s.', $this->right->name, $where));
    }
}
