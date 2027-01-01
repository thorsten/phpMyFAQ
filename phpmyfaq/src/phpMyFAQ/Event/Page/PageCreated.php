<?php

/**
 * A custom page, or a translation of one, was created.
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

namespace phpMyFAQ\Event\Page;

use DateTimeImmutable;
use phpMyFAQ\Event\DomainEvent;
use phpMyFAQ\Event\RecordsOccurrence;

final readonly class PageCreated implements DomainEvent
{
    use RecordsOccurrence;

    public const string NAME = 'page.created';

    public function __construct(
        public int $pageId,
        public string $language,
        public string $slug,
        public string $pageType,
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
            'pageId' => $this->pageId,
            'language' => $this->language,
            'slug' => $this->slug,
            'pageType' => $this->pageType,
            'occurredAt' => $this->occurredAt->format(DATE_ATOM),
        ];
    }

    public static function fromArray(array $payload): static
    {
        return new self(
            pageId: self::intFrom($payload, 'pageId'),
            language: self::stringFrom($payload, 'language'),
            slug: self::stringFrom($payload, 'slug'),
            pageType: array_key_exists('pageType', $payload) ? self::stringFrom($payload, 'pageType') : 'page',
            occurredAt: self::occurredAtFrom($payload),
        );
    }
}
