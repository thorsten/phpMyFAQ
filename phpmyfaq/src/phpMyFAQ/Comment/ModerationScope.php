<?php

/**
 * The comment moderation scope of the requesting user.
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
 * @since     2026-12-29
 */

declare(strict_types=1);

namespace phpMyFAQ\Comment;

use Closure;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Permission\RightScope;

/**
 * Answers which comments a requester may moderate.
 *
 * PermissionType::COMMENT_DELETE can be limited to categories and languages. A comment inherits
 * the scope of the FAQ or page it was written on, so a moderator restricted to one
 * category must neither see nor delete the comments of another.
 *
 * A comment is stored for a record ID, not for one translation of it. The decision therefore
 * looks at every translation: the right has to cover each of them, following the rule of
 * phpMyFAQ\Faq\EditScope that every category of an FAQ must be permitted.
 *
 * The comment of an FAQ also inherits its record ACL (faqdata_user, faqdata_group): the list of
 * comments shows the title of the FAQ, so an FAQ hidden from the moderator stays hidden here,
 * unless the moderator may edit that FAQ - the same rule attachments follow.
 */
final readonly class ModerationScope
{
    /**
     * @param list<int> $groupIds
     */
    private function __construct(
        private RightScope $scope,
        private RightScope $editScope,
        public int $userId,
        public array $groupIds,
    ) {
    }

    public static function forUser(PermissionInterface $permission, int $userId): self
    {
        return new self(
            self::scopeOf($permission, $userId, PermissionType::COMMENT_DELETE),
            self::scopeOf($permission, $userId, PermissionType::FAQ_EDIT),
            $userId,
            array_values(array_map(intval(...), $permission->getUserGroups($userId))),
        );
    }

    /**
     * Whether every comment may be moderated, so that no record has to be looked up.
     */
    public function isUnrestricted(): bool
    {
        return $this->scope->isUnrestricted() && $this->editScope->isUnrestricted();
    }

    /**
     * Decides for a comment on an FAQ. An FAQ that no longer exists has no category, language or
     * record ACL to verify, so its comments are left to moderators whose right is unrestricted.
     *
     * @param array<string, list<int>> $categoryIdsByLanguage the categories of every translation
     *                                                        of the FAQ, keyed by its language
     * @param Closure(): bool          $recordAclAdmitsUser   asked only if the answer depends on it
     */
    public function allowsFaqComment(array $categoryIdsByLanguage, Closure $recordAclAdmitsUser): bool
    {
        if ($categoryIdsByLanguage === []) {
            return $this->scope->isUnrestricted();
        }

        if (!self::coversEveryTranslation($this->scope, $categoryIdsByLanguage)) {
            return false;
        }

        // The record ACL says who may read an FAQ; a user who may edit it sees it regardless.
        return self::coversEveryTranslation($this->editScope, $categoryIdsByLanguage) || $recordAclAdmitsUser();
    }

    /**
     * Decides for a comment on a page. Pages have no category, so only a grant without
     * category restriction covers them, and it has to cover every translation of the page.
     *
     * @param list<string> $languages the languages of the page, empty if it no longer exists
     */
    public function allowsPageComment(array $languages): bool
    {
        if ($this->scope->isUnrestricted()) {
            return true;
        }

        if ($languages === []) {
            return false;
        }

        return array_all($languages, fn(string $language): bool => $this->scope->allowsUncategorized($language));
    }

    private static function scopeOf(PermissionInterface $permission, int $userId, PermissionType $right): RightScope
    {
        if (!$permission->hasPermission($userId, $right->value)) {
            return RightScope::none();
        }

        return $permission->getScopeForRight($userId, $right->value);
    }

    /**
     * @param array<string, list<int>> $categoryIdsByLanguage
     */
    private static function coversEveryTranslation(RightScope $scope, array $categoryIdsByLanguage): bool
    {
        return array_all($categoryIdsByLanguage, static fn(
            array $categoryIds,
            int|string $language,
        ): bool => $scope->allows($categoryIds, (string) $language));
    }
}
