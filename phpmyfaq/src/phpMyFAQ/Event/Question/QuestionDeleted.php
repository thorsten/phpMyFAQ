<?php

/**
 * An open question was deleted.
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

namespace phpMyFAQ\Event\Question;

use DateTimeImmutable;
use phpMyFAQ\Event\DomainEvent;
use phpMyFAQ\Event\RecordsOccurrence;

final readonly class QuestionDeleted implements DomainEvent
{
    use RecordsOccurrence;

    public const string NAME = 'question.deleted';

    public function __construct(
        public int $questionId,
        public string $language,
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
            'questionId' => $this->questionId,
            'language' => $this->language,
            'occurredAt' => $this->occurredAt->format(DATE_ATOM),
        ];
    }

    public static function fromArray(array $payload): static
    {
        return new self(
            questionId: self::intFrom($payload, 'questionId'),
            language: self::stringFrom($payload, 'language'),
            occurredAt: self::occurredAtFrom($payload),
        );
    }
}
