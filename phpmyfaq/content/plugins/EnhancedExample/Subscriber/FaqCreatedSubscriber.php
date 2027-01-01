<?php

/**
 * Writes a note whenever an FAQ was created: the example of a domain event subscriber.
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

namespace phpMyFAQ\Plugin\EnhancedExample\Subscriber;

use phpMyFAQ\Event\DomainEvent;
use phpMyFAQ\Event\Faq\FaqCreated;
use phpMyFAQ\Plugin\EnhancedExample\NoteRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Throwable;

/**
 * It does not implement TemplateExtensionSubscriber, so phpMyFAQ hands it domain events. The
 * event arrives after the FAQ was stored: a failure here is logged and never reaches the editor
 * who saved the FAQ. Only the name of the event and its time are stored, nothing of the FAQ.
 */
final readonly class FaqCreatedSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private NoteRepository $noteRepository,
        private LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [FaqCreated::NAME => 'onFaqCreated'];
    }

    public function onFaqCreated(DomainEvent $event): void
    {
        $context = [];

        try {
            $stored = $this->noteRepository->add($event->name(), $event->occurredAt()->getTimestamp());
            $problem = $stored ? null : 'the database refused the statement';
        } catch (Throwable $throwable) {
            $problem = $throwable->getMessage();
            $context = ['exception' => $throwable];
        }

        if ($problem === null) {
            return;
        }

        $this->logger->warning(sprintf(
            'Enhanced Example could not store a note for "%s": %s',
            $event->name(),
            $problem,
        ), $context);
    }
}
