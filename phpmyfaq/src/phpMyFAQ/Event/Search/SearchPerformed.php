<?php

/**
 * A visitor searched the FAQs.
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
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Event\Search;

use DateTimeImmutable;
use phpMyFAQ\Event\DomainEvent;
use phpMyFAQ\Event\RecordsOccurrence;

final readonly class SearchPerformed implements DomainEvent
{
    use RecordsOccurrence;

    public const string NAME = 'search.performed';

    /**
     * @param string   $searchTerm  the term after the search service stripped its HTML tags (not HTML-encoded)
     * @param int|null $resultCount null when the search itself failed
     * @param int|null $categoryId  null for a search in all categories
     */
    public function __construct(
        public string $searchTerm,
        public string $language,
        public ?int $resultCount,
        public ?int $categoryId,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        $this->occurredAt = $occurredAt ?? new DateTimeImmutable();
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function toArray(): array
    {
        return [
            'searchTerm' => $this->searchTerm,
            'language' => $this->language,
            'resultCount' => $this->resultCount,
            'categoryId' => $this->categoryId,
            'occurredAt' => $this->occurredAt->format(DATE_ATOM),
        ];
    }

    public static function fromArray(array $payload): static
    {
        return new self(
            searchTerm: self::stringFrom($payload, 'searchTerm'),
            language: self::stringFrom($payload, 'language'),
            resultCount: self::intOrNullFrom($payload, 'resultCount'),
            categoryId: self::intOrNullFrom($payload, 'categoryId'),
            occurredAt: self::occurredAtFrom($payload),
        );
    }
}
