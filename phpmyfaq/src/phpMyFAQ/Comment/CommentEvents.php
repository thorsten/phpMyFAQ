<?php

/**
 * Announces comment writes that succeeded as domain events.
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

namespace phpMyFAQ\Comment;

use phpMyFAQ\Configuration;
use phpMyFAQ\Entity\Comment;
use phpMyFAQ\Event\Comment\CommentCreated;
use phpMyFAQ\Event\Comment\CommentDeleted;

/**
 * Pass whether the write succeeded: nothing is announced for a failed write.
 */
final readonly class CommentEvents
{
    public function __construct(
        private Configuration $configuration,
    ) {
    }

    public function created(bool $written, Comment $comment): void
    {
        if (!$written) {
            return;
        }

        $this->configuration
            ->getDomainEventDispatcher()
            ->dispatch(new CommentCreated($comment->getId(), $comment->getRecordId(), $comment->getType()));
    }

    public function deleted(bool $written, string $type, int $commentId): void
    {
        if (!$written) {
            return;
        }

        $this->configuration->getDomainEventDispatcher()->dispatch(new CommentDeleted($commentId, $type));
    }
}
