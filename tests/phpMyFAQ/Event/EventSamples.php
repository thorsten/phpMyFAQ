<?php

declare(strict_types=1);

namespace phpMyFAQ\Event;

use DateTimeImmutable;
use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Event\Category\CategoryCreated;
use phpMyFAQ\Event\Category\CategoryDeleted;
use phpMyFAQ\Event\Category\CategoryUpdated;
use phpMyFAQ\Event\Faq\FaqCreated;
use phpMyFAQ\Event\Faq\FaqDeleted;
use phpMyFAQ\Event\Faq\FaqPublished;
use phpMyFAQ\Event\Faq\FaqUpdated;
use phpMyFAQ\Event\Comment\CommentCreated;
use phpMyFAQ\Event\Comment\CommentDeleted;
use phpMyFAQ\Event\News\NewsCreated;
use phpMyFAQ\Event\News\NewsDeleted;
use phpMyFAQ\Event\News\NewsUpdated;
use phpMyFAQ\Event\Page\PageCreated;
use phpMyFAQ\Event\Page\PageDeleted;
use phpMyFAQ\Event\Page\PageUpdated;
use phpMyFAQ\Event\User\UserDeleted;
use phpMyFAQ\Event\User\UserLoggedIn;
use phpMyFAQ\Event\User\UserLoggedOut;
use phpMyFAQ\Event\User\UserLoginFailed;
use phpMyFAQ\Event\User\UserRegistered;
use phpMyFAQ\Event\User\UserUpdated;
use phpMyFAQ\Event\Question\QuestionAnswered;
use phpMyFAQ\Event\Question\QuestionDeleted;
use phpMyFAQ\Event\Question\QuestionSubmitted;
use phpMyFAQ\Event\Search\SearchPerformed;
use phpMyFAQ\Event\Workflow\WorkflowTransitioned;

/**
 * One instance of every domain event, with a fixed time. Add a sample when you add an event class.
 */
final class EventSamples
{
    public static function at(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-13T10:00:00+00:00');
    }

    /**
     * @return list<DomainEvent>
     */
    public static function all(): array
    {
        $at = self::at();

        return [
            new FaqCreated(7, 'en', 1007, FaqStatus::Draft, $at),
            new FaqPublished(7, 'en', $at),
            new FaqDeleted(7, 'en', 1007, $at),
            new FaqUpdated(7, 'en', 3, FaqStatus::Review, $at),
            new CategoryCreated(3, 'en', 0, 'Billing', $at),
            new CategoryUpdated(3, 'en', 'Invoices', $at),
            new CategoryDeleted(3, 'en', $at),
            new WorkflowTransitioned(7, 'en', FaqStatus::Draft, FaqStatus::Review, 42, $at),
            new QuestionSubmitted(5, 'en', 3, true, $at),
            new QuestionAnswered(5, 'en', 7, 3, $at),
            new QuestionDeleted(5, 'en', $at),
            new CommentCreated(11, 7, 'faq', $at),
            new CommentDeleted(11, 'faq', $at),
            new NewsCreated(2, 'en', $at),
            new NewsUpdated(2, 'en', $at),
            new NewsDeleted(2, 'en', $at),
            new PageCreated(4, 'en', 'imprint', 'page', $at),
            new PageUpdated(4, 'en', 'imprint', 'page', $at),
            new PageDeleted(4, 'en', 'page', $at),
            new UserRegistered(9, 'jane', $at),
            new UserUpdated(9, $at),
            new UserDeleted(9, 'jane', $at),
            new UserLoggedIn(9, 'jane', $at),
            new UserLoggedOut(9, 'jane', $at),
            new UserLoginFailed(9, 'jane', true, $at),
            new SearchPerformed('reset password', 'en', 3, null, $at),
        ];
    }
}
