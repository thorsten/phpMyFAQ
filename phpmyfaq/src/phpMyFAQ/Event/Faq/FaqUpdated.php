<?php

/**
 * A FAQ translation was updated.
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

namespace phpMyFAQ\Event\Faq;

use DateTimeImmutable;
use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Event\DomainEvent;
use phpMyFAQ\Event\RecordsOccurrence;

final readonly class FaqUpdated implements DomainEvent
{
    use RecordsOccurrence;

    public const string NAME = 'faq.updated';

    public function __construct(
        public int $faqId,
        public string $language,
        public int $revisionId,
        public FaqStatus $status,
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
            'faqId' => $this->faqId,
            'language' => $this->language,
            'revisionId' => $this->revisionId,
            'status' => $this->status->value,
            'occurredAt' => $this->occurredAt->format(DATE_ATOM),
        ];
    }

    public static function fromArray(array $payload): static
    {
        return new self(
            faqId: self::intFrom($payload, 'faqId'),
            language: self::stringFrom($payload, 'language'),
            revisionId: self::intFrom($payload, 'revisionId'),
            status: self::enumFrom($payload, 'status', FaqStatus::cases()),
            occurredAt: self::occurredAtFrom($payload),
        );
    }
}
