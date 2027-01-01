<?php

/**
 * The editorial status of a FAQ translation changed.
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

namespace phpMyFAQ\Event\Workflow;

use DateTimeImmutable;
use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Event\DomainEvent;
use phpMyFAQ\Event\RecordsOccurrence;

final readonly class WorkflowTransitioned implements DomainEvent
{
    use RecordsOccurrence;

    public const string NAME = 'workflow.transitioned';

    public function __construct(
        public int $faqId,
        public string $language,
        public FaqStatus $from,
        public FaqStatus $to,
        public int $actorUserId,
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
            'from' => $this->from->value,
            'to' => $this->to->value,
            'actorUserId' => $this->actorUserId,
            'occurredAt' => $this->occurredAt->format(DATE_ATOM),
        ];
    }

    public static function fromArray(array $payload): static
    {
        return new self(
            faqId: self::intFrom($payload, 'faqId'),
            language: self::stringFrom($payload, 'language'),
            from: self::enumFrom($payload, 'from', FaqStatus::cases()),
            to: self::enumFrom($payload, 'to', FaqStatus::cases()),
            actorUserId: self::intFrom($payload, 'actorUserId'),
            occurredAt: self::occurredAtFrom($payload),
        );
    }
}
