<?php

/**
 * A category translation was updated.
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

namespace phpMyFAQ\Event\Category;

use DateTimeImmutable;
use phpMyFAQ\Event\DomainEvent;
use phpMyFAQ\Event\RecordsOccurrence;

final readonly class CategoryUpdated implements DomainEvent
{
    use RecordsOccurrence;

    public const string NAME = 'category.updated';

    public function __construct(
        public int $categoryId,
        public string $language,
        public string $name,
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
            'categoryId' => $this->categoryId,
            'language' => $this->language,
            'name' => $this->name,
            'occurredAt' => $this->occurredAt->format(DATE_ATOM),
        ];
    }

    public static function fromArray(array $payload): static
    {
        return new self(
            categoryId: self::intFrom($payload, 'categoryId'),
            language: self::stringFrom($payload, 'language'),
            name: self::stringFrom($payload, 'name'),
            occurredAt: self::occurredAtFrom($payload),
        );
    }
}
