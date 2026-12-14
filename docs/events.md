# 19. Domain events

phpMyFAQ reports what happens to its content as domain events. A plugin, or code of your own
installation, subscribes to an event by its name and receives a small, typed object that says what
happened. The event names and payload fields on this page are a public contract.

## 19.1 Delivery

- An event is dispatched **after the last successful write** of the operation it reports: after the
  last statement of the service's write returned success. A write that failed dispatches nothing.
  phpMyFAQ has no database transactions before version 5.0, so an event tells you that the write
  happened, never that it is about to happen. A listener cannot veto the write, cannot change it and
  cannot roll it back.
- Dispatching is done by the service that owns the data, never by a controller. A controller can
  still write more data after the service returned, and the event was dispatched before that. The
  notes of the single events below name the writes that follow.
- A listener that throws, also an `Error` such as a `TypeError`, does not break the request and does
  not stop the other listeners. The failure is written to the phpMyFAQ log at error level with the
  event name and the origin of the listener (`core` or the plugin that registered it).
- Listeners for the same event run in the order of their priority, highest first.
- The payload contains identifiers, not content. Load the FAQ, category or user with the id when you
  need more, and expect that it may have been changed or deleted in the meantime.
- An event reports that a write statement ran. For events whose write is a single `UPDATE` or
  `DELETE`, the event is dispatched when the statement succeeded, also when it matched no row. The
  notes of the single events say which ones this concerns.

## 19.2 Synchronous and asynchronous subscribers

A subscriber is a class that implements Symfony's `EventSubscriberInterface`. Use the `NAME`
constant of the event class as the key. A plugin declares the capability `subscribers` in its
`plugin.json` and registers each subscriber with `$registrar->addSubscriber()` inside
`Plugin::register()`; see chapter 14 for the plugin basics.

```php
use phpMyFAQ\Event\Faq\FaqPublished;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class AnnouncePublishedFaq implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [FaqPublished::NAME => 'announce'];
    }

    public function announce(FaqPublished $event): void
    {
        // $event->faqId, $event->language, $event->occurredAt()
    }
}
```

A subscriber like this one is **synchronous**: it runs inside the request that caused the event,
before the response is sent. Keep it fast.

A plugin's subscribers are added to the dispatcher once per request and only while the plugin is
active and verified; the origin of their listeners in the log is the slug of the plugin. A
subscriber that cannot be added (an unknown method, a priority that is not an integer, a declaration
that throws) is logged with the name of the plugin and the class and skipped as a whole, and neither
the other subscribers nor the other plugins are affected. A plugin subscriber listens to the event
names it declares, and to nothing at a template extension point: subscribers of those implement
`phpMyFAQ\Plugin\TemplateExtensionSubscriber` instead and are not domain event subscribers. Such a
subscriber listens to a core point (`template.*`) or to a point of its own, whose name must not start
with `template.`; a site owner places that point with `{{ phpMyFAQPlugin('name', data) | raw }}`.

What a plugin listener can rely on:

- It receives domain events only. Other code dispatches other kinds of events under names a plugin
  can declare too (for example the template extension point of another plugin); a plugin listener
  is never called for those. An event class of your own that implements `DomainEvent` and is dispatched with
  `DispatchesDomainEvents` reaches it.
- Whatever it prints is discarded, in a request and in a queue job alike. An exception of an
  asynchronous listener still reaches the queue, so the retry policy applies.
- Events dispatched while the plugins are being loaded, for example from a plugin's `register()`,
  reach the core subscribers only: the subscribers of plugins are added after all plugins are loaded.
- Every dispatch loads the active plugins first, also in the console, in the cron endpoint and
  during an update.
- A long-running queue worker keeps the set of plugins it started with. Restart it after you
  activate, deactivate, update or uninstall a plugin.

A subscriber that also implements the marker interface `phpMyFAQ\Event\AsynchronousSubscriber` is
**asynchronous**: the request only puts one job per listener method on the phpMyFAQ queue, and the
background job runner calls the method later. Use it for anything slow or anything that talks to
another system.

Which runner that is depends on the setting `queue.runner` (see 8.5.8): `in-request` (the default)
works the queue off after the response of a later request was sent, `web-cron` on every call of
`api/cron/run`, and `worker` in the command line process `bin/worker.php`. No additional setup is
needed for events.

| | Synchronous | Asynchronous (`AsynchronousSubscriber`) |
|---|---|---|
| Runs | in the request, after the write | in the background job runner (`queue.runner`) |
| Receives | the event object that was dispatched | an event rebuilt from its payload by `fromArray()` |
| When it throws | logged, the other listeners still run | the job fails and the queue retries it |
| Needs | nothing | the job runner the installation already uses |

An asynchronous listener receives a rebuilt event, not the original object: only the fields of the
payload tables below exist on it, and `fromArray()` is strict. It throws
`phpMyFAQ\Event\InvalidEventPayload` for a missing key, a value of the wrong type, an unknown status
or a missing or malformed `occurredAt`. It never fills in a default. A queued job that cannot be
delivered, for example because the plugin that queued it is inactive now, fails with an
`UndeliverableEvent` and the message names the subscriber class and method. The queue retries such a
job as it retries any failed job: three attempts in total (`RetryPolicy::default()`, 60 seconds
apart). After the last one the job stays in the list of failed jobs until the setting
`queue.failedRetentionDays` (30 days by default) has passed and is then deleted.

An asynchronous listener must be safe to run more than once, because a retried job calls it again.

## 19.3 Naming and versioning

- A name is `<domain>.<what happened>`, lower case, in the past tense, with an underscore between
  the words of the second part: `faq.created`, `user.logged_in`. It equals the constant `NAME` of
  the event class.
- Within a major version of phpMyFAQ a name keeps its meaning, a payload field keeps its name, type
  and meaning, and no field is removed. New fields and new events may be added in a minor version,
  so a listener must ignore fields it does not know.
- A change that would break listeners is released as a new event with a version suffix
  (`faq.created.v2`). The old event keeps being dispatched until the next major version.
- Every payload has the field `occurredAt`, the time of the dispatch as an ISO 8601 string
  (`2026-12-13T10:00:00+00:00`). On the event object it is `occurredAt(): DateTimeImmutable`.
- A status is `draft`, `review` or `published`. A language is a phpMyFAQ language code such as `en`
  or `pt_br`.

## 19.4 Catalogue

The fields are the keys of `toArray()`, which is also what the queue stores for an asynchronous
listener. The event object has a public read-only property of the same name for each of them,
except `occurredAt`, which is the method `occurredAt()`. A status is a `phpMyFAQ\Enums\FaqStatus` on
the object and its string value in the payload.

### 19.4.1 FAQs

Classes in `phpMyFAQ\Event\Faq`.

### `faq.created`

`FaqCreated`. A FAQ, or a new translation of a FAQ, was stored for the first time. A FAQ that is created in the status `published` also dispatches `faq.published`, directly after this event.

| Field | Type | Meaning |
|---|---|---|
| `faqId` | int | id of the FAQ |
| `language` | string | language of the stored translation |
| `solutionId` | int | solution id of the FAQ |
| `status` | string | workflow status it was created with |
| `occurredAt` | string | time of the dispatch, ISO 8601 |

The event is dispatched after the `INSERT` into the FAQ table. The category relations, tags and permissions of the new FAQ are written by the controller afterwards, so a listener that loads the FAQ right away can find them missing.

### `faq.updated`

`FaqUpdated`. The content or the metadata of a FAQ translation was saved. If the status changed, `workflow.transitioned` follows, and `faq.published` after it when the new status is `published`.

| Field | Type | Meaning |
|---|---|---|
| `faqId` | int | id of the FAQ |
| `language` | string | language of the saved translation |
| `revisionId` | int | revision the translation has now |
| `status` | string | workflow status after the save |
| `occurredAt` | string | time of the dispatch, ISO 8601 |

The event is dispatched inside the service's update, when the `UPDATE` statement succeeded, also when it matched no row. It comes before the later writes of the controller (category relations, tags, permissions). Saving a FAQ without changing its status dispatches only this event.

### `faq.deleted`

`FaqDeleted`. A FAQ translation was deleted. Deleting a FAQ with three translations dispatches the event three times.

| Field | Type | Meaning |
|---|---|---|
| `faqId` | int | id of the FAQ |
| `language` | string | language of the deleted translation |
| `solutionId` | int | solution id the FAQ had, read before the delete |
| `occurredAt` | string | time of the dispatch, ISO 8601 |

The comments of a deleted FAQ are removed without `comment.deleted` events.

### `faq.published`

`FaqPublished`. A FAQ translation became visible: it was created in the status `published`, or its status changed to `published`. When the status changed, `workflow.transitioned` is dispatched first.

| Field | Type | Meaning |
|---|---|---|
| `faqId` | int | id of the FAQ |
| `language` | string | language of the published translation |
| `occurredAt` | string | time of the dispatch, ISO 8601 |

### 19.4.2 Workflow

Classes in `phpMyFAQ\Event\Workflow`.

### `workflow.transitioned`

`WorkflowTransitioned`. The workflow status of a FAQ translation changed. Saving a FAQ without changing its status, or setting the status it already has, dispatches nothing of this kind.

| Field | Type | Meaning |
|---|---|---|
| `faqId` | int | id of the FAQ |
| `language` | string | language of the translation |
| `from` | string | status before the change |
| `to` | string | status after the change |
| `actorUserId` | int | id of the user who changed the status |
| `occurredAt` | string | time of the dispatch, ISO 8601 |

### 19.4.3 Categories

Classes in `phpMyFAQ\Event\Category`.

### `category.created`

`CategoryCreated`. A category, or a translation of a category, was created.

| Field | Type | Meaning |
|---|---|---|
| `categoryId` | int | id of the category |
| `language` | string | language of the stored translation |
| `parentId` | int | id of the parent category, 0 for a main category |
| `name` | string | name of the category in that language |
| `occurredAt` | string | time of the dispatch, ISO 8601 |

### `category.updated`

`CategoryUpdated`. A category translation was saved.

| Field | Type | Meaning |
|---|---|---|
| `categoryId` | int | id of the category |
| `language` | string | language of the saved translation |
| `name` | string | name of the category after the save |
| `occurredAt` | string | time of the dispatch, ISO 8601 |

### `category.deleted`

`CategoryDeleted`. A category translation was deleted.

| Field | Type | Meaning |
|---|---|---|
| `categoryId` | int | id of the category |
| `language` | string | language of the deleted translation |
| `occurredAt` | string | time of the dispatch, ISO 8601 |

The admin API controller removes the category relations after the event was dispatched, so they still exist when a listener runs.

### 19.4.4 Open questions

Classes in `phpMyFAQ\Event\Question`.

### `question.submitted`

`QuestionSubmitted`. A visitor asked a question that no FAQ answers yet.

| Field | Type | Meaning |
|---|---|---|
| `questionId` | int | id of the question |
| `language` | string | language the question was asked in |
| `categoryId` | int | category the visitor chose |
| `visible` | bool | whether the question is shown in the list of open questions |
| `occurredAt` | string | time of the dispatch, ISO 8601 |

### `question.answered`

`QuestionAnswered`. An open question was linked to the FAQ that answers it. The event is dispatched when the statement succeeded, also when it matched no question.

| Field | Type | Meaning |
|---|---|---|
| `questionId` | int | id of the question |
| `language` | string | language of the question |
| `faqId` | int | id of the answering FAQ |
| `categoryId` | int | category of the answering FAQ |
| `occurredAt` | string | time of the dispatch, ISO 8601 |

### `question.deleted`

`QuestionDeleted`. An open question was deleted. The event is dispatched when the statement succeeded, also when it matched no question.

| Field | Type | Meaning |
|---|---|---|
| `questionId` | int | id of the question |
| `language` | string | language of the question |
| `occurredAt` | string | time of the dispatch, ISO 8601 |

Changing the visibility of a question (`Question::setVisibility()`) dispatches nothing.

### 19.4.5 Comments

Classes in `phpMyFAQ\Event\Comment`.

### `comment.created`

`CommentCreated`. A comment on a FAQ or on a news entry was stored.

| Field | Type | Meaning |
|---|---|---|
| `commentId` | int | id of the comment |
| `recordId` | int | id of the FAQ or the news entry the comment belongs to |
| `type` | string | `faq` or `news` |
| `occurredAt` | string | time of the dispatch, ISO 8601 |

### `comment.deleted`

`CommentDeleted`. A comment was deleted by itself.

| Field | Type | Meaning |
|---|---|---|
| `commentId` | int | id of the comment |
| `type` | string | `faq` or `news` |
| `occurredAt` | string | time of the dispatch, ISO 8601 |

Deleting a FAQ removes its comments without this event, and deleting a news entry neither removes nor announces its comments.

### 19.4.6 News

Classes in `phpMyFAQ\Event\News`.

### `news.created`

`NewsCreated`. A news entry was created.

| Field | Type | Meaning |
|---|---|---|
| `newsId` | int | id of the news entry |
| `language` | string | language of the news entry |
| `occurredAt` | string | time of the dispatch, ISO 8601 |

### `news.updated`

`NewsUpdated`. A news entry was saved. The event is dispatched when the statement succeeded, also when it matched no row.

| Field | Type | Meaning |
|---|---|---|
| `newsId` | int | id of the news entry |
| `language` | string | language of the news entry |
| `occurredAt` | string | time of the dispatch, ISO 8601 |

### `news.deleted`

`NewsDeleted`. A news entry was deleted. The event is dispatched when the statement succeeded, also when it matched no row.

| Field | Type | Meaning |
|---|---|---|
| `newsId` | int | id of the news entry |
| `language` | string | language the entry was deleted in |
| `occurredAt` | string | time of the dispatch, ISO 8601 |

The comments of the news entry are not deleted and no `comment.deleted` is dispatched for them. The development command `phpmyfaq:seed-testdata --clean` deletes news by SQL and dispatches no events.

### 19.4.7 Custom pages

Classes in `phpMyFAQ\Event\Page`.

### `page.created`

`PageCreated`. A custom page was created. A new translation of an existing page dispatches the event too.

| Field | Type | Meaning |
|---|---|---|
| `pageId` | int | id of the page |
| `language` | string | language of the stored translation |
| `slug` | string | URL slug of the translation |
| `pageType` | string | `page` or `news`; `page` in an event queued before the type existed |
| `occurredAt` | string | time of the dispatch, ISO 8601 |

### `page.updated`

`PageUpdated`. A custom page translation was saved. The event is dispatched when the statement succeeded, also when it matched no row.

| Field | Type | Meaning |
|---|---|---|
| `pageId` | int | id of the page |
| `language` | string | language of the saved translation |
| `slug` | string | URL slug after the save |
| `pageType` | string | `page` or `news`; `page` in an event queued before the type existed |
| `occurredAt` | string | time of the dispatch, ISO 8601 |

### `page.deleted`

`PageDeleted`. A custom page translation was deleted. The event is dispatched when the statement succeeded, also when it matched no row.

| Field | Type | Meaning |
|---|---|---|
| `pageId` | int | id of the page |
| `language` | string | language of the deleted translation |
| `pageType` | string | `page` or `news`; `page` in an event queued before the type existed |
| `occurredAt` | string | time of the dispatch, ISO 8601 |

### 19.4.8 Users

Classes in `phpMyFAQ\Event\User`. No user event carries a password, a token or an e-mail address.

### `user.registered`

`UserRegistered`. A user account was created. That is every call of `createUser()`: self-registration, an account added by an administrator, the first login of a user of LDAP, single sign-on, Microsoft Entra ID, OpenID Connect, Keycloak, HTTP authentication or a passkey, the installer and the migration operation of the setup.

| Field | Type | Meaning |
|---|---|---|
| `userId` | int | id of the new account |
| `login` | string | login name of the new account |
| `occurredAt` | string | time of the dispatch, ISO 8601 |

### `user.updated`

`UserUpdated`. The profile data of an account was saved: display name, e-mail address, visibility, two-factor settings or the link to an identity provider. The event is dispatched when the statement succeeded, also when it matched no row.

| Field | Type | Meaning |
|---|---|---|
| `userId` | int | id of the account |
| `occurredAt` | string | time of the dispatch, ISO 8601 |

The event covers profile data only. It is not dispatched when the status, the super-admin flag, the authentication source or the password of an account changes, when a passkey is added or removed, or when rights or group memberships change. One operation of the administration can save the profile more than once and then dispatches the event more than once.

### `user.deleted`

`UserDeleted`. A user account was deleted.

| Field | Type | Meaning |
|---|---|---|
| `userId` | int | id the account had |
| `login` | string | login name the account had |
| `occurredAt` | string | time of the dispatch, ISO 8601 |

When every authentication driver reported that it could not delete the account, the rows are still there and the event is not dispatched.

### `user.logged_in`

`UserLoggedIn`. A login was completed, with every factor the account requires, and recorded. That covers the password login through any authentication driver, the step of the two-factor token, and the logins by Microsoft Entra ID, Keycloak, OpenID Connect and passkey.

| Field | Type | Meaning |
|---|---|---|
| `userId` | int | id of the account |
| `login` | string | login name of the account |
| `occurredAt` | string | time of the dispatch, ISO 8601 |

Not dispatched: the verification of the password before a sensitive change (step-up), a login of a blocked account, a re-login with the remember-me cookie, and requests authenticated by an API token or an API key. For a passkey the event is dispatched just before the session is saved.

### `user.logged_out`

`UserLoggedOut`. The session of an account was ended, by an explicit logout or because the session timed out. A guest never dispatches it.

| Field | Type | Meaning |
|---|---|---|
| `userId` | int | id of the account |
| `login` | string | login name of the account |
| `occurredAt` | string | time of the dispatch, ISO 8601 |

On the error path of the OpenID Connect and Keycloak logout the event can be dispatched twice for one logout.

### `user.login_failed`

`UserLoginFailed`. A failed login attempt for an existing account was counted against that account: a wrong password or a wrong second factor.

| Field | Type | Meaning |
|---|---|---|
| `userId` | int | id of the account |
| `login` | string | login name of the account |
| `secondFactor` | bool | `true` when the two-factor token was wrong, `false` when the password was wrong |
| `occurredAt` | string | time of the dispatch, ISO 8601 |

Not dispatched: an attempt with a login name that does not exist, an attempt on an account that is locked out or blocked already, and a failed single sign-on or passkey assertion.

### 19.4.9 Search

Classes in `phpMyFAQ\Event\Search`.

### `search.performed`

`SearchPerformed`. A visitor searched the FAQs on the public search page and the search was logged. The search term is user input: escape it before you output it.

| Field | Type | Meaning |
|---|---|---|
| `searchTerm` | string | the term after the search service stripped its HTML tags; it is not HTML-encoded |
| `language` | string | language the visitor searched in |
| `resultCount` | int or null | number of results, `null` when the search failed |
| `categoryId` | int or null | category the search was restricted to, `null` for all categories |
| `occurredAt` | string | time of the dispatch, ISO 8601 |

The event is dispatched every time the search is written to the search log, so once for every result page a visitor opens, not once per search. Not dispatched: searches for tags only, searches in the administration, searches through the API, the autocomplete, an empty term, and a search whose log entry could not be written.

## 19.5 Write paths without an event

These operations dispatch nothing in phpMyFAQ 4.3, because they do not know the language of the row
they change, which every event of their domain carries:

- moving a category to another parent (`Category::updateParentCategory()`)
- handing the categories of one user to another (`Category::moveOwnership()`)
- activating and deactivating a news entry (`News::activate()`, `News::deactivate()`)
- activating and deactivating a custom page (`CustomPage::activate()`)
- reopening an answered question (`Question::reopen()`)

## 19.6 Known limitations

- Changes made by the installer, the updater, a backup restore or an import into the database do not
  dispatch events, apart from the `user.registered` of the accounts the installer and the setup
  create.
- Deleting a FAQ removes its comments, and deleting a category its relations, without separate
  events. Deleting news does not touch its comments.
- Writes that change a row of a domain without a listed event do not dispatch anything: the
  visibility of a question, the status, the super-admin flag, the password and the passkeys of a
  user, and the rights and group memberships of a user.
- Events whose write is one `UPDATE` or `DELETE` (`faq.updated`, `question.answered`,
  `question.deleted`, `news.updated`, `news.deleted`, `page.updated`, `page.deleted`, `user.updated`)
  are dispatched when the statement ran, also when it matched no row.
- Because phpMyFAQ has no transactions before version 5.0, a write of several statements can stop
  halfway. The event is then not dispatched, and the data that was written stays.
