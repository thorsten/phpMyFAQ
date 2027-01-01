<?php

/**
 * A comment on a FAQ or a news entry was created.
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

namespace phpMyFAQ\Event\Comment;

use DateTimeImmutable;
use phpMyFAQ\Event\DomainEvent;
use phpMyFAQ\Event\RecordsOccurrence;

final readonly class CommentCreated implements DomainEvent
{
    use RecordsOccurrence;

    public const string NAME = 'comment.created';

    /**
     * @param int    $recordId the id of the FAQ or the news entry the comment belongs to
     * @param string $type     "faq" or "page"
     */
    public function __construct(
        public int $commentId,
        public int $recordId,
        public string $type,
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
            'commentId' => $this->commentId,
            'recordId' => $this->recordId,
            'type' => $this->type,
            'occurredAt' => $this->occurredAt->format(DATE_ATOM),
        ];
    }

    public static function fromArray(array $payload): static
    {
        return new self(
            commentId: self::intFrom($payload, 'commentId'),
            recordId: self::intFrom($payload, 'recordId'),
            type: self::stringFrom($payload, 'type'),
            occurredAt: self::occurredAtFrom($payload),
        );
    }
}
