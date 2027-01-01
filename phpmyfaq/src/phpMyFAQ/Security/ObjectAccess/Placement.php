<?php

/**
 * Value object naming the categories and the language a right has to cover.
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

/**
 * Where content lives or is about to live: the categories and the language a right has to
 * cover. The three constructors are the three questions a route can ask.
 */
final readonly class Placement
{
    /**
     * @param list<int>|null $categoryIds null: the question is about the language only
     * @param string|null    $language    null: the question is about the categories only
     */
    private function __construct(
        public ?array $categoryIds,
        public ?string $language,
    ) {
    }

    /**
     * Content in all of these categories in this language. One grant has to cover both. No
     * category means uncategorized content.
     *
     * @param array<int> $categoryIds
     */
    public static function in(array $categoryIds, string $language): self
    {
        return new self(self::distinctIds($categoryIds), $language);
    }

    /**
     * These categories, where no language is involved.
     *
     * @param array<int> $categoryIds
     */
    public static function inAnyLanguage(array $categoryIds): self
    {
        return new self(self::distinctIds($categoryIds), null);
    }

    /**
     * This language, where no category is known yet. Never enough to authorize an action in a
     * category.
     */
    public static function inLanguage(string $language): self
    {
        return new self(null, $language);
    }

    /**
     * @param array<int> $categoryIds
     * @return list<int>
     */
    private static function distinctIds(array $categoryIds): array
    {
        return array_values(array_unique(array_filter($categoryIds, static fn(int $id): bool => $id > 0)));
    }
}
