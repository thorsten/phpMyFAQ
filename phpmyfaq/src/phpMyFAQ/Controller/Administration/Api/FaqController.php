<?php

/**
 * The Admin FAQ Controller
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2023-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2023-10-28
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use DateTime;
use Exception;
use InvalidArgumentException;
use phpMyFAQ\Administration\AdminLog;
use phpMyFAQ\Administration\Changelog;
use phpMyFAQ\Administration\Faq as FaqAdministration;
use phpMyFAQ\Administration\Revision;
use phpMyFAQ\Attachment\AttachmentException;
use phpMyFAQ\Attachment\Filesystem\File\FileException;
use phpMyFAQ\Category;
use phpMyFAQ\Category\Permission as CategoryPermission;
use phpMyFAQ\Category\Relation;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Entity\FaqEntity;
use phpMyFAQ\Entity\QuestionHistoryEntity;
use phpMyFAQ\Entity\SeoEntity;
use phpMyFAQ\Enums\AdminLogType;
use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Enums\QuestionHistoryEventType;
use phpMyFAQ\Enums\SeoType;
use phpMyFAQ\Faq;
use phpMyFAQ\Faq\EditScope;
use phpMyFAQ\Faq\Import;
use phpMyFAQ\Faq\InvalidPublicationWindowException;
use phpMyFAQ\Faq\Permission as FaqPermission;
use phpMyFAQ\Faq\PublicationWindow;
use phpMyFAQ\Filter;
use phpMyFAQ\Helper\CategoryHelper;
use phpMyFAQ\Helper\SearchHelper;
use phpMyFAQ\Instance\Search\Elasticsearch;
use phpMyFAQ\Instance\Search\OpenSearch;
use phpMyFAQ\Language;
use phpMyFAQ\Link;
use phpMyFAQ\Link\Util\TitleSlugifier;
use phpMyFAQ\Notification;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\Push\WebPushService;
use phpMyFAQ\Question;
use phpMyFAQ\Question\QuestionHistoryRepository;
use phpMyFAQ\Search;
use phpMyFAQ\Search\SearchResultSet;
use phpMyFAQ\Seo;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Tags;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use phpMyFAQ\Visits;
use stdClass;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;

/* @mago-expect lint:cyclomatic-complexity - the create/update endpoints validate every field inline; split planned with the admin API rework */
/* @mago-expect lint:kan-defect - permission-level guards on every endpoint raise the score; split planned with the admin API rework */
final class FaqController extends AbstractAdministrationApiController
{
    /* @mago-expect lint:excessive-parameter-list - the endpoint dependencies are injected explicitly; a service split is planned with the admin API rework */
    public function __construct(
        private readonly Faq $faq,
        private readonly FaqAdministration $adminFaq,
        private readonly Tags $tags,
        private readonly Notification $notification,
        private readonly Changelog $changelog,
        private readonly Visits $visits,
        private readonly Seo $seo,
        private readonly Question $question,
        private readonly AdminLog $logging,
        private readonly WebPushService $webPushService,
        private readonly QuestionHistoryRepository $questionHistory,
    ) {
        parent::__construct();
    }

    /**
     * Checks whether the current user may modify all given FAQs. Super admins may modify every FAQ.
     * The global FAQ rights alone are not sufficient: the user must also have access to the FAQ
     * and to every category it is listed in.
     *
     * @param array<int|string> $faqIds
     */
    private function canManageFaqs(array $faqIds, string $faqLanguage): bool
    {
        if ($this->currentUser->isSuperAdmin()) {
            return true;
        }

        [$currentUser, $currentGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);
        $faq = new Faq($this->configuration)
            ->setUser($currentUser)
            ->setGroups($currentGroups);

        foreach ($faqIds as $faqId) {
            if (!$faq->isFaqEditableForUser((int) $faqId, $faqLanguage)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Checks whether the current user may assign FAQs to all given categories. Super admins may use every category.
     *
     * @param array<int|string|false|null> $categoryIds
     */
    private function canManageCategories(array $categoryIds): bool
    {
        if ($this->currentUser->isSuperAdmin()) {
            return true;
        }

        $categoryIds = array_filter(
            array_map(static fn(mixed $categoryId): int => (int) $categoryId, $categoryIds),
            static fn(int $categoryId): bool => $categoryId > 0,
        );

        [$currentUser, $currentGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

        return new Faq($this->configuration)
            ->setUser($currentUser)
            ->setGroups($currentGroups)
            ->areCategoriesWritableForUser($categoryIds);
    }

    /**
     * @throws \phpMyFAQ\Core\Exception
     * @throws Exception
     */
    /* @mago-expect lint:halstead - validates and persists the full FAQ payload in one endpoint */
    #[Route(path: 'faq/create', name: 'admin.api.faq.create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::FAQ_ADD);

        [$currentUser, $currentGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

        $this->tags->setBypassPermissionCheck();
        $categoryPermission = new CategoryPermission($this->configuration);
        $faqPermission = new FaqPermission($this->configuration);

        $category = new Category($this->configuration, [], withPermission: false);
        $category->setUser($currentUser);
        $category->setGroups($currentGroups);

        $data = $this->getJsonObject($request)->data ?? null;
        if (!$data instanceof stdClass) {
            return $this->json(['error' => 'The request body must contain a data object.'], Response::HTTP_BAD_REQUEST);
        }

        if (!Token::getInstance($this->session)->verifyToken(
            page: 'pmf-csrf-token',
            requestToken: (string) ($data->{'pmf-csrf-token'} ?? ''),
        )) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        // Collect FAQ data
        $question = Filter::filterVar($data->question ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');

        $rawCategories = $data->{'categories[]'} ?? null;
        $categories = is_array($rawCategories)
            ? array_map(static fn(mixed $categoryId): int => (int) $categoryId, $rawCategories)
            : [(int) Filter::filterVar($rawCategories, FILTER_VALIDATE_INT)];

        $language = Filter::filterVar($data->lang ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');

        $this->userHasPermissionForCategoriesInLanguage(PermissionType::FAQ_ADD, $categories, $language);

        if (!$this->categoriesExist($categories)) {
            return $this->json(['error' => Translation::get(key: 'msgInvalidFaqCategory')], Response::HTTP_BAD_REQUEST);
        }

        if (!$this->canManageCategories($categories)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        $tags = Filter::filterVar($data->tags ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');

        // An absent status field means a new draft; a present but unsupported value is a
        // malformed request and must fail loudly instead of silently creating a draft.
        $status = FaqStatus::Draft;
        if (property_exists($data, 'status')) {
            $status = FaqStatus::tryFrom(Filter::filterVar($data->status, FILTER_SANITIZE_SPECIAL_CHARS, ''));
            if (!$status instanceof FaqStatus) {
                return $this->json([
                    'error' => Translation::get(key: 'msgInvalidFaqStatus'),
                ], Response::HTTP_BAD_REQUEST);
            }
        }

        // Creating an FAQ and making it public are separate rights.
        if ($status === FaqStatus::Published) {
            $this->userMayPublish($categories, $language);
        }

        $sticky = Filter::filterVar($data->sticky ?? 'no', FILTER_SANITIZE_SPECIAL_CHARS, 'no');
        // The answer is HTML from the editor: only the HtmlSanitizer may filter it, since
        // FILTER_SANITIZE_SPECIAL_CHARS strips every tag
        $content = Filter::removeAttributes(
            is_string($data->answer ?? null) ? $data->answer : '',
            $this->configuration->getAllowedMediaHosts(),
        );
        $keywords = Filter::filterVar($data->keywords ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $author = Filter::filterVar($data->author ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $email = Filter::filterEmail($data->email ?? '', default: '');
        $comment = Filter::filterVar($data->comment ?? 'n', FILTER_SANITIZE_SPECIAL_CHARS, 'n');
        $changed = Filter::filterVar($data->changed ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $notes = Filter::filterVar($data->notes ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');

        $serpTitle = Filter::filterVar($data->serpTitle ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $serpDescription = Filter::filterVar($data->serpDescription ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');

        // The publication window is parsed before anything is written or logged.
        try {
            $publicationWindow = $this->resolvePublicationWindow($data, $categories, $language);
        } catch (InvalidPublicationWindowException $exception) {
            return $this->json([
                'error' => Translation::get(key: $exception->translationKey),
            ], Response::HTTP_BAD_REQUEST);
        }

        // Permissions
        $permissions = $faqPermission->createPermissionArray($request);

        $this->adminLog->log($this->currentUser, AdminLogType::FAQ_ADD->value);

        if ($question === '' && $content === '') {
            return $this->json(['error' => Translation::get(key: 'msgNoQuestionAndAnswer')], Response::HTTP_CONFLICT);
        }

        $faqData = new FaqEntity();
        $faqData
            ->setLanguage($language)
            ->setStatus($status)
            ->setSticky($sticky !== 'no')
            ->setQuestion(Filter::removeAttributes(html_entity_decode(
                $question,
                ENT_QUOTES | ENT_HTML5,
                encoding: 'UTF-8',
            )))
            ->setAnswer($content)
            ->setKeywords($keywords)
            ->setAuthor($author)
            ->setEmail($email)
            ->setComment($comment === 'y')
            ->setCreatedDate(new DateTime())
            ->setNotes(Filter::removeAttributes($notes));

        if ($publicationWindow instanceof PublicationWindow) {
            $faqData->setPublicationWindow($publicationWindow);
        }

        // Add a new record and get that ID
        $faqData = $this->faq->create($faqData);

        $faqId = $faqData->getId();
        if ($faqId) {
            // Create ChangeLog entry
            $this->changelog->add($faqId, $this->currentUser->getUserId(), nl2br($changed), $faqData->getLanguage());

            // Create the visit entry
            $this->visits->logViews($faqId);

            $categoryRelation = new Relation($this->configuration, $category);
            $categoryRelation->add($categories, $faqId, $faqData->getLanguage());

            // Insert the tags
            if ($tags !== '') {
                $this->tags->create($faqId, explode(separator: ',', string: trim($tags)));
            }

            // Add user permissions
            $faqPermission->add(FaqPermission::USER, $faqId, $permissions['restricted_user']);
            $categoryPermission->add(CategoryPermission::USER, $categories, $permissions['restricted_user']);
            // Add group permission
            if ($this->configuration->get(item: 'security.permLevel') !== 'basic') {
                $faqPermission->add(FaqPermission::GROUP, $faqId, $permissions['restricted_groups']);
                $categoryPermission->add(CategoryPermission::GROUP, $categories, $permissions['restricted_groups']);
            }

            // Add the SEO data
            $seoEntity = new SeoEntity();
            $seoEntity
                ->setSeoType(SeoType::FAQ)
                ->setReferenceId($faqId)
                ->setReferenceLanguage($faqData->getLanguage())
                ->setTitle($serpTitle)
                ->setDescription($serpDescription);
            $this->seo->create($seoEntity);

            // Open question answered. The question is loaded by its id: closing it and notifying
            // its author must never rely on the request, which could name any question, any
            // recipient and any address.
            $openQuestionId = (int) Filter::filterVar($data->openQuestionId ?? null, FILTER_VALIDATE_INT);
            $openQuestion = $openQuestionId > 0 ? $this->question->get($openQuestionId) : [];
            if ($this->userMayAnswerOpenQuestion($openQuestion)) {
                try {
                    $this->questionHistory->add(new QuestionHistoryEntity(
                        questionId: $openQuestionId,
                        // The history belongs to the question, which keeps its own language
                        // when it is answered by an FAQ written in another one.
                        questionLanguage: (string) ($openQuestion['lang'] ?? $faqData->getLanguage()),
                        eventType: QuestionHistoryEventType::Answered,
                        userId: $this->currentUser->getUserId(),
                        username: $this->currentUser->getLogin(),
                        faqId: $faqId,
                    ));
                } catch (InvalidArgumentException $exception) {
                    $this->configuration
                        ->getLogger()
                        ->error('Recording question history failed: ' . $exception->getMessage());
                }

                if ($this->configuration->get(item: 'records.enableDeleteQuestion')) {
                    // deletes question
                    $this->question->delete($openQuestionId);
                }

                if (!$this->configuration->get(item: 'records.enableDeleteQuestion')) {
                    // adds this faq record id to the related open question
                    $this->question->updateQuestionAnswer($openQuestionId, $faqId, $categories[0] ?? 0);
                }

                $url = sprintf(
                    '%scontent/%d/%d/%s/%s.html',
                    $this->configuration->getDefaultUrl(),
                    $categories[0] ?? 0,
                    $faqId,
                    $faqData->getLanguage(),
                    TitleSlugifier::slug($faqData->getQuestion()),
                );
                $oLink = new Link($url, $this->configuration);

                // notify the user who added the question
                try {
                    $this->notification->sendOpenQuestionAnswered(
                        (string) ($openQuestion['email'] ?? ''),
                        (string) ($openQuestion['username'] ?? ''),
                        $oLink->toString(),
                    );
                } catch (Exception|TransportExceptionInterface $e) {
                    $this->configuration
                        ->getLogger()
                        ->error('Send open question answered notification failed: ' . $e->getMessage());
                }
            }

            // Let the admin and the category owners be informed by email of this new entry
            try {
                $categoryHelper = new CategoryHelper();
                $categoryHelper->setCategory($category)->setConfiguration($this->configuration);
                $moderators = $categoryHelper->getModerators($categories);
                $this->notification->sendNewFaqAdded($moderators, $faqData);
            } catch (Exception|TransportExceptionInterface $e) {
                $this->configuration->getLogger()->error('Send moderator notification failed: ' . $e->getMessage());
            }

            // Only a Published FAQ is public content: index it in Elasticsearch, if enabled,
            // so a freshly created draft/review FAQ is never findable via search before its
            // first publish.
            if (
                FaqStatus::Published === $faqData->getStatus()
                && filter_var($this->configuration->get(item: 'search.enableElasticsearch'), FILTER_VALIDATE_BOOLEAN)
            ) {
                $elasticsearch = new Elasticsearch($this->configuration);
                $elasticsearch->index([
                    'id' => $faqId,
                    'lang' => $faqData->getLanguage(),
                    'solution_id' => $faqData->getSolutionId(),
                    'question' => $faqData->getQuestion(),
                    'answer' => $faqData->getAnswer(),
                    'keywords' => $faqData->getKeywords(),
                    'category_id' => $categories[0] ?? 0,
                ]);
            }

            // Only a Published FAQ is public content: index it in OpenSearch, if enabled, so a
            // freshly created draft/review FAQ is never findable via search before its first
            // publish.
            if (
                FaqStatus::Published === $faqData->getStatus()
                && filter_var($this->configuration->get(item: 'search.enableOpenSearch'), FILTER_VALIDATE_BOOLEAN)
            ) {
                $openSearch = new OpenSearch($this->configuration);
                $openSearch->index([
                    'id' => $faqId,
                    'lang' => $faqData->getLanguage(),
                    'solution_id' => $faqData->getSolutionId(),
                    'question' => $faqData->getQuestion(),
                    'answer' => $faqData->getAnswer(),
                    'keywords' => $faqData->getKeywords(),
                    'category_id' => $categories[0] ?? 0,
                ]);
            }

            // Send Web Push notification for newly published FAQs.
            // This is done here (not in Notification::sendNewFaqAdded) to provide
            // the public FAQ URL, which is more useful for end-users.
            // The payload carries the question and the slug, so it must honour the
            // user/group restrictions stored above: a restricted FAQ is pushed only to
            // the permitted users, never broadcast to every subscriber. An FAQ that is scheduled
            // for later or already expired is not public yet, so nothing is pushed for it.
            if (
                $faqData->getStatus() === FaqStatus::Published
                && ($publicationWindow ?? PublicationWindow::unlimited())->isOpenAt(new DateTime())
            ) {
                try {
                    $faqUrl = sprintf(
                        '%scontent/%d/%d/%s/%s.html',
                        $this->configuration->getDefaultUrl(),
                        $categories[0] ?? 0,
                        $faqId,
                        $faqData->getLanguage(),
                        TitleSlugifier::slug($faqData->getQuestion()),
                    );
                    $recipients = $this->resolvePushRecipients(
                        $permissions['restricted_user'],
                        $permissions['restricted_groups'],
                    );
                    if ($recipients === null) {
                        $this->webPushService->sendToAll(
                            Translation::getString('msgPushNewFaq'),
                            $faqData->getQuestion(),
                            $faqUrl,
                            'new-faq-' . $faqId,
                        );
                    }

                    if ($recipients !== null && $recipients !== []) {
                        $this->webPushService->sendToUsers(
                            $recipients,
                            Translation::getString('msgPushNewFaq'),
                            $faqData->getQuestion(),
                            $faqUrl,
                            'new-faq-' . $faqId,
                        );
                    }
                } catch (\Throwable $e) {
                    $this->configuration->getLogger()->error('Send web push notification failed: ' . $e->getMessage());
                }
            }

            return $this->json([
                'success' => Translation::get(key: 'ad_entry_savedsuc'),
                'data' => $faqData->getJson(),
            ], Response::HTTP_OK);
        }

        return $this->json(['error' => Translation::get(key: 'ad_entry_savedfail')], Response::HTTP_BAD_REQUEST);
    }

    /**
     * @throws \phpMyFAQ\Core\Exception
     * @throws Exception
     */
    /* @mago-expect lint:halstead - validates and persists the full FAQ payload in one endpoint */
    #[Route(path: 'faq/update', name: 'admin.api.faq.update', methods: ['POST', 'PUT'])]
    public function update(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::FAQ_EDIT);

        [$currentUser, $currentGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

        $this->tags->setBypassPermissionCheck();
        $faqPermission = new FaqPermission($this->configuration);

        $category = new Category($this->configuration, [], withPermission: false);
        $category->setUser($currentUser);
        $category->setGroups($currentGroups);

        $data = $this->getJsonObject($request)->data ?? null;
        if (!$data instanceof stdClass) {
            return $this->json(['error' => 'The request body must contain a data object.'], Response::HTTP_BAD_REQUEST);
        }

        if (!Token::getInstance($this->session)->verifyToken(
            page: 'pmf-csrf-token',
            requestToken: (string) ($data->{'pmf-csrf-token'} ?? ''),
        )) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        // Collect FAQ data
        $faqId = (int) Filter::filterVar($data->faqId ?? null, FILTER_VALIDATE_INT);
        $revisionId = (int) Filter::filterVar($data->revisionId ?? null, FILTER_VALIDATE_INT);
        $question = Filter::filterVar($data->question ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $rawCategories = $data->{'categories[]'} ?? null;
        $categories = is_array($rawCategories)
            ? array_map(static fn(mixed $categoryId): int => (int) $categoryId, $rawCategories)
            : [(int) Filter::filterVar($rawCategories, FILTER_VALIDATE_INT)];

        $faqLang = Filter::filterVar($data->lang ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');

        $categoryRelation = new Relation($this->configuration, $category);

        // User and group permissions as well as tags are keyed by the record id and shared by
        // every translation of the FAQ. The caller therefore has to be allowed to edit the FAQ
        // as it is stored, in all of its categories and languages, before the requested
        // categories and language are checked. Doing so from the request alone would let a
        // caller pick a language the FAQ has no translation in and bypass the scope check.
        $existingLanguages = $faqId > 0 ? $this->configuration->getLanguage()->isLanguageAvailable($faqId) : [];
        $currentCategoryIds = $existingLanguages === [] ? [] : $categoryRelation->getCategoryIdsForAllLanguages($faqId);
        if ($existingLanguages !== []) {
            foreach (array_unique($existingLanguages) as $existingLanguage) {
                $this->userHasPermissionForCategoriesInLanguage(
                    PermissionType::FAQ_EDIT,
                    $currentCategoryIds,
                    $existingLanguage,
                );
            }
        }

        $this->userHasPermissionForCategoriesInLanguage(PermissionType::FAQ_EDIT, $categories, $faqLang);

        if (!$this->categoriesExist($categories)) {
            return $this->json(['error' => Translation::get(key: 'msgInvalidFaqCategory')], Response::HTTP_BAD_REQUEST);
        }

        // Object-level authorization: the scoped right alone does not open a FAQ whose record ACL
        // or categories the user has no access to, in any of its stored languages, nor does it
        // allow filing the FAQ in a category the user has no access to.
        foreach (array_unique($existingLanguages) as $existingLanguage) {
            if (!$this->canManageFaqs([$faqId], $existingLanguage)) {
                return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
            }
        }

        if (!$this->canManageCategories($categories)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        // The solution id is the document id in Elasticsearch/OpenSearch. It is resolved from
        // the stored row, never taken from the request: a client-supplied value would let an
        // editor overwrite or delete the search document of any FAQ, including FAQs outside the
        // editor's category and language scope. A translation without a row gets the next id.
        $solutionId = $this->faq->getSolutionIdFromId($faqId, $faqLang);

        $tags = Filter::filterVar($data->tags ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');

        // An absent status field keeps the stored state; a present but unsupported value
        // is a malformed request and must fail loudly instead of being silently ignored.
        $requestedStatus = null;
        if (property_exists($data, 'status')) {
            $requestedStatus = FaqStatus::tryFrom(Filter::filterVar($data->status, FILTER_SANITIZE_SPECIAL_CHARS, ''));
            if (!$requestedStatus instanceof FaqStatus) {
                return $this->json([
                    'error' => Translation::get(key: 'msgInvalidFaqStatus'),
                ], Response::HTTP_BAD_REQUEST);
            }
        }

        $previousStatus = $this->faq->getStatus($faqId, $faqLang);
        $status = $this->resolveStatusChange(
            $requestedStatus,
            $previousStatus,
            $faqLang,
            [...$categories, ...$currentCategoryIds],
        );
        $sticky = Filter::filterVar($data->sticky ?? 'no', FILTER_SANITIZE_SPECIAL_CHARS, 'no');
        // The answer is HTML from the editor: only the HtmlSanitizer may filter it, since
        // FILTER_SANITIZE_SPECIAL_CHARS strips every tag
        $content = Filter::removeAttributes(
            is_string($data->answer ?? null) ? $data->answer : '',
            $this->configuration->getAllowedMediaHosts(),
        );
        $keywords = Filter::filterVar($data->keywords ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $author = Filter::filterVar($data->author ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $email = Filter::filterEmail($data->email ?? '', default: '');
        $comment = Filter::filterVar($data->comment ?? 'n', FILTER_SANITIZE_SPECIAL_CHARS, 'n');
        $changed = Filter::filterVar($data->changed ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $date = Filter::filterVar($data->date ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $notes = Filter::filterVar($data->notes ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $revision = Filter::filterVar($data->revision ?? 'no', FILTER_SANITIZE_SPECIAL_CHARS, 'no');
        $recordDateHandling = Filter::filterVar($data->recordDateHandling ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');

        $serpTitle = Filter::filterVar($data->serpTitle ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $serpDescription = Filter::filterVar($data->serpDescription ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');

        if ($question === '' && $content === '') {
            return $this->json(['error' => Translation::get(key: 'msgNoQuestionAndAnswer')], Response::HTTP_CONFLICT);
        }

        // A manual date is parsed before anything is written: a malformed value must not leave
        // a revision and an admin log entry behind.
        $manualDate = null;
        if ($recordDateHandling === 'manualDate') {
            try {
                $manualDate = new DateTime($date);
            } catch (Exception) {
                return $this->json(['error' => Translation::get(key: 'msgInvalidFaqDate')], Response::HTTP_BAD_REQUEST);
            }
        }

        // The same holds for the publication window. A request without the two window fields
        // keeps the stored window, see resolvePublicationWindow().
        try {
            $publicationWindow = $this->resolvePublicationWindow(
                $data,
                [...$categories, ...$currentCategoryIds],
                $faqLang,
            );
        } catch (InvalidPublicationWindowException $exception) {
            return $this->json([
                'error' => Translation::get(key: $exception->translationKey),
            ], Response::HTTP_BAD_REQUEST);
        }

        // Permissions
        $permissions = $faqPermission->createPermissionArray($request);

        $this->logging->log($this->currentUser, AdminLogType::FAQ_EDIT->value . ':' . $faqId);
        if ($status !== $previousStatus) {
            $this->logging->log(
                $this->currentUser,
                AdminLogType::FAQ_STATUS_CHANGE->value . ':' . $faqId . ':' . $status->value,
            );

            // An ordinary save of an already-published FAQ is an edit, not a publication.
            if ($status === FaqStatus::Published) {
                $this->logging->log($this->currentUser, AdminLogType::FAQ_PUBLISH->value . ':' . $faqId);
            }
        }

        if ('yes' === $revision && true === $this->configuration->get(item: 'records.enableAutoRevisions')) {
            $faqRevision = new Revision($this->configuration);
            $faqRevision->create($faqId, $faqLang);
            ++$revisionId;
        }

        $faqData = new FaqEntity();
        $faqData
            ->setId($faqId)
            ->setLanguage($faqLang)
            ->setRevisionId($revisionId)
            ->setSolutionId($solutionId)
            ->setStatus($status)
            ->setSticky($sticky !== 'no')
            ->setQuestion(Filter::removeAttributes(html_entity_decode(
                $question,
                ENT_QUOTES | ENT_HTML5,
                encoding: 'UTF-8',
            )))
            ->setAnswer($content)
            ->setKeywords($keywords)
            ->setAuthor($author)
            ->setEmail($email)
            ->setComment($comment === 'y')
            ->setNotes(Filter::removeAttributes($notes));

        if ($publicationWindow instanceof PublicationWindow) {
            $faqData->setPublicationWindow($publicationWindow);
        }

        switch ($recordDateHandling) {
            case 'updateDate':
                $faqData->setUpdatedDate(new DateTime());
                break;
            case 'manualDate':
                if ($manualDate instanceof DateTime) {
                    $faqData->setUpdatedDate($manualDate);
                }

                break;
            case 'keepDate':
                break;
        }

        // Create ChangeLog entry
        $this->changelog->add($faqId, $this->currentUser->getUserId(), $changed, $faqLang, $revisionId);

        // Create the visit entry
        $this->visits->logViews($faqId);

        // save or update the FAQ record
        if ($this->faq->hasTranslation($faqId, $faqLang)) {
            $faqData = $this->faq->update($faqData);
        }

        if (!$this->faq->hasTranslation($faqId, $faqLang)) {
            $faqData = $this->faq->create($faqData);
        }

        $faqId = $faqData->getId() ?? $faqId;

        $categoryRelation->deleteByFaq($faqId, $faqLang);
        $categoryRelation->add($categories, $faqId, $faqLang);

        // Insert the tags
        if ($tags !== '') {
            $this->tags->create($faqId, explode(separator: ',', string: trim($tags)));
        }

        if ($tags === '') {
            $this->tags->deleteByRecordId($faqId);
        }

        // Update the SEO data
        $seoEntity = new SeoEntity();
        $seoEntity
            ->setSeoType(SeoType::FAQ)
            ->setReferenceId($faqId)
            ->setReferenceLanguage($faqLang)
            ->setTitle($serpTitle)
            ->setDescription($serpDescription);

        if ($this->seo->get($seoEntity)->getId() === null) {
            $seoEntity->setTitle($serpTitle)->setDescription($serpDescription);
            $this->seo->create($seoEntity);
        }

        if ($this->seo->get($seoEntity)->getId() !== null) {
            $seoEntity->setTitle($serpTitle)->setDescription($serpDescription);
            $this->seo->update($seoEntity);
        }

        // Add user permissions
        $faqPermission->delete(FaqPermission::USER, $faqId);
        $faqPermission->add(FaqPermission::USER, $faqId, $permissions['restricted_user']);
        // Add group permission
        if ($this->configuration->get(item: 'security.permLevel') !== 'basic') {
            $faqPermission->delete(FaqPermission::GROUP, $faqId);
            $faqPermission->add(FaqPermission::GROUP, $faqId, $permissions['restricted_groups']);
        }

        // Let the admin and the category owners be informed by email of this updated entry
        try {
            $categoryHelper = new CategoryHelper();
            $categoryHelper->setCategory($category)->setConfiguration($this->configuration);
            $moderators = $categoryHelper->getModerators($categories);
            $this->notification->sendFaqUpdated($moderators, $faqData);
        } catch (Exception|TransportExceptionInterface $e) {
            $this->configuration->getLogger()->error('Send moderator notification failed: ' . $e->getMessage());
        }

        // Only a published FAQ is public content: upsert its search document, otherwise
        // remove whatever an earlier publish left in the enabled search engines.
        $document = FaqStatus::Published === $status
            ? [
                'id' => $faqId,
                'lang' => $faqLang,
                'solution_id' => $faqData->getSolutionId(),
                'question' => $faqData->getQuestion(),
                'answer' => $faqData->getAnswer(),
                'keywords' => $faqData->getKeywords(),
                'category_id' => $categories[0] ?? 0,
            ]
            : null;

        if (filter_var($this->configuration->get(item: 'search.enableElasticsearch'), FILTER_VALIDATE_BOOLEAN)) {
            $this->syncSearchDocument(
                new Elasticsearch($this->configuration),
                $document,
                (int) $faqData->getSolutionId(),
            );
        }

        if (filter_var($this->configuration->get(item: 'search.enableOpenSearch'), FILTER_VALIDATE_BOOLEAN)) {
            $this->syncSearchDocument(new OpenSearch($this->configuration), $document, (int) $faqData->getSolutionId());
        }

        return $this->json([
            'success' => Translation::get(key: 'ad_entry_savedsuc'),
            'data' => $faqData->getJson(),
        ], Response::HTTP_OK);
    }

    /**
     * Reads the publication window the editor submitted in "dateStart" and "dateEnd".
     *
     * The two fields are a pair: an empty or missing one leaves that side of the window open.
     * A request that carries neither does not decide about the window at all, so null is
     * returned and an update keeps the window that is stored.
     *
     * The window decides when a published FAQ is public, so setting it is part of the publish
     * right, exactly like the status: the editor omits both fields for users without that
     * right, and a request that sends them anyway is rejected rather than silently ignored.
     *
     * @param int[] $categoryIds the FAQ's current and submitted categories
     * @throws InvalidPublicationWindowException|ForbiddenException|Exception
     */
    private function resolvePublicationWindow(
        stdClass $data,
        array $categoryIds,
        string $faqLanguage,
    ): ?PublicationWindow {
        if (!property_exists($data, 'dateStart') && !property_exists($data, 'dateEnd')) {
            return null;
        }

        if (!$this->userMayPublishIn($categoryIds, $faqLanguage)) {
            throw new ForbiddenException(message: sprintf(
                'User has no "%s" permission.',
                PermissionType::FAQ_PUBLISH->name,
            ));
        }

        return PublicationWindow::fromInput(
            $this->toPublicationDateInput($data->dateStart ?? ''),
            $this->toPublicationDateInput($data->dateEnd ?? ''),
        );
    }

    /**
     * @throws InvalidPublicationWindowException
     */
    private function toPublicationDateInput(mixed $value): string
    {
        if (!is_string($value)) {
            throw InvalidPublicationWindowException::invalidDate(get_debug_type($value));
        }

        return $value;
    }

    /**
     * Whether every submitted category exists in at least one language. Ids below 1 stand for
     * "no category" and are left to the scope check, which decides about uncategorized FAQs.
     *
     * @param int[] $categoryIds
     */
    private function categoriesExist(array $categoryIds): bool
    {
        $language = $this->configuration->getLanguage();

        foreach (array_unique($categoryIds) as $categoryId) {
            if ($categoryId > 0 && $language->isLanguageAvailable($categoryId, table: 'faqcategories') === []) {
                return false;
            }
        }

        return true;
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'faq/permissions/{faqId}', name: 'admin.api.faq.permissions', methods: ['GET'])]
    public function listPermissions(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::FAQ_EDIT);

        $faqId = (int) Filter::filterVar($request->attributes->get(key: 'faqId'), FILTER_VALIDATE_INT);

        $this->userMayEditFaqInAnyLanguage($faqId);

        $faqPermission = new FaqPermission($this->configuration);

        return $this->json([
            'user' => $faqPermission->get(FaqPermission::USER, $faqId),
            'group' => $faqPermission->get(FaqPermission::GROUP, $faqId),
        ], Response::HTTP_OK);
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'faqs/{categoryId}/{language}', name: 'admin.api.faqs', methods: ['GET'])]
    public function listByCategory(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::FAQ_EDIT);

        $categoryId = (int) Filter::filterVar($request->attributes->get(key: 'categoryId'), FILTER_VALIDATE_INT);
        $language = Filter::filterVar($request->attributes->get(key: 'language'), FILTER_SANITIZE_SPECIAL_CHARS, '');

        $this->userHasPermissionForCategoriesInLanguage(PermissionType::FAQ_EDIT, [$categoryId], $language);

        $statusFilter = FaqStatus::tryFrom((string) $request->query->get(key: 'status'));
        $onlyNew = Filter::filterVar($request->query->get(key: 'only-new'), FILTER_VALIDATE_BOOLEAN, default: false);

        $faq = new FaqAdministration($this->configuration);
        $faq->setLanguage($language);

        $faqs = $faq->getAllFaqsByCategory($categoryId, $statusFilter, $onlyNew);

        return $this->json([
            'faqs' => $this->withPublishCapability($faqs, $language),
            'isAllowedToTranslate' => $this->currentUser
                ->perm
                ->getScopeForRight($this->currentUser->getUserId(), PermissionType::FAQ_TRANSLATE->value)
                ->allowsCategory($categoryId, $language),
        ], Response::HTTP_OK);
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'faq/status', name: 'admin.api.faq.status', methods: ['POST'])]
    public function status(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::FAQ_EDIT);

        $data = $this->getJsonObject($request);

        $rawFaqIds = $data->faqIds ?? null;
        $faqIds = is_array($rawFaqIds) ? array_map(static fn(mixed $faqId): int => (int) $faqId, $rawFaqIds) : [];
        $faqLanguage = Filter::filterVar($data->faqLanguage ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $targetStatus = FaqStatus::tryFrom(Filter::filterVar($data->status ?? '', FILTER_SANITIZE_SPECIAL_CHARS, ''));

        if (!Token::getInstance($this->session)->verifyToken(
            page: 'pmf-csrf-token',
            requestToken: (string) ($data->csrf ?? ''),
        )) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        if ($targetStatus === null) {
            return $this->json(['error' => Translation::get(key: 'msgInvalidFaqStatus')], Response::HTTP_BAD_REQUEST);
        }

        if ($faqIds !== []) {
            if (!Language::isASupportedLanguage($faqLanguage)) {
                return $this->json([
                    'error' => Translation::get(key: 'ad_entry_savedfail'),
                ], Response::HTTP_BAD_REQUEST);
            }

            $statusCategory = new Category($this->configuration, [], withPermission: false);
            $categoryRelation = new Relation($this->configuration, $statusCategory);

            // First pass: validate every FAQ in the batch — permission checks throw on
            // denial — before mutating any of them. Without this, a multi-ID request that
            // 403s partway through would leave the earlier FAQs already updated and
            // index-synced, with no way for the caller to tell which ones went through.
            $categoryIdsByFaq = [];
            foreach ($faqIds as $faqId) {
                $currentStatus = $this->faq->getStatus($faqId, $faqLanguage);
                $permission = $currentStatus->transitionRequiresPublishRight($targetStatus)
                    ? PermissionType::FAQ_PUBLISH
                    : PermissionType::FAQ_EDIT;

                $faqCategoryIds = array_keys($categoryRelation->getCategories($faqId, $faqLanguage));
                $this->userHasPermissionForCategoriesInLanguage($permission, $faqCategoryIds, $faqLanguage);

                $categoryIdsByFaq[$faqId] = $faqCategoryIds;
            }

            // Object-level authorization: refuse the whole request if a single FAQ is not manageable.
            if (!$this->canManageFaqs($faqIds, $faqLanguage)) {
                return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
            }

            // Second pass: every FAQ in the batch passed validation, now apply the change.
            $faq = new FaqAdministration($this->configuration);
            $allSucceeded = true;

            foreach ($faqIds as $faqId) {
                $succeeded = $faq->updateRecordStatus($faqId, $faqLanguage, $targetStatus);
                $allSucceeded = $allSucceeded && $succeeded;

                if ($succeeded) {
                    $this->adminLog->log(
                        $this->currentUser,
                        AdminLogType::FAQ_STATUS_CHANGE->value . ':' . $faqId . ':' . $targetStatus->value,
                    );

                    if ($targetStatus === FaqStatus::Published) {
                        $this->adminLog->log($this->currentUser, AdminLogType::FAQ_PUBLISH->value . ':' . $faqId);
                    }

                    $this->syncSearchIndexForStatus($faqId, $faqLanguage, $targetStatus, $categoryIdsByFaq[$faqId]);
                }
            }

            if ($allSucceeded) {
                return $this->json(['success' => Translation::get(key: 'ad_entry_savedsuc')], Response::HTTP_OK);
            }

            return $this->json(['error' => Translation::get(key: 'ad_entry_savedfail')], Response::HTTP_BAD_REQUEST);
        }

        return $this->json(['error' => 'No FAQ IDs provided.'], Response::HTTP_BAD_REQUEST);
    }

    /**
     * Mirrors the search-index sync in update(): entering Published upserts the document,
     * any other status removes it, since only published FAQs are searchable content.
     *
     * @param int[] $categoryIds the FAQ's current categories
     * @throws Exception
     */
    private function syncSearchIndexForStatus(
        int $faqId,
        string $faqLanguage,
        FaqStatus $status,
        array $categoryIds,
    ): void {
        $elasticsearchEnabled = filter_var(
            $this->configuration->get(item: 'search.enableElasticsearch'),
            FILTER_VALIDATE_BOOLEAN,
        );
        $openSearchEnabled = filter_var(
            $this->configuration->get(item: 'search.enableOpenSearch'),
            FILTER_VALIDATE_BOOLEAN,
        );

        if (!$elasticsearchEnabled && !$openSearchEnabled) {
            return;
        }

        $solutionId = $this->faq->getSolutionIdFromId($faqId, $faqLanguage);
        $document = null;

        // getFaq() resolves against the admin's own UI language (with a default-language
        // fallback), not the $faqLanguage being published — an admin browsing in German who
        // publishes the French row would otherwise index English content under 'lang' => 'fr',
        // or the placeholder record when neither language exists. getFaqResult() is the
        // language-explicit query getFaq() itself calls internally, so fetch that row directly
        // instead and skip the upsert (falling through to the delete branch) when it's missing.
        if (FaqStatus::Published === $status) {
            $result = $this->faq->getFaqResult($faqId, $faqLanguage, null, true);
            $row = $this->configuration->getDb()->fetchObject($result);

            if ($row instanceof stdClass) {
                $document = [
                    'id' => $faqId,
                    'lang' => $faqLanguage,
                    'solution_id' => $solutionId,
                    'question' => (string) $row->thema,
                    'answer' => (string) $row->content,
                    'keywords' => (string) $row->keywords,
                    'category_id' => $categoryIds[0] ?? 0,
                ];
            }
        }

        if ($elasticsearchEnabled) {
            $this->syncSearchDocument(new Elasticsearch($this->configuration), $document, $solutionId);
        }

        if ($openSearchEnabled) {
            $this->syncSearchDocument(new OpenSearch($this->configuration), $document, $solutionId);
        }
    }

    /**
     * Upserts the FAQ document in one search engine, or removes the FAQ from it when there is
     * no public document (unpublished FAQ).
     *
     * Indexing replaces the whole document, so a FAQ that was never indexed (created as a
     * draft, or removed from the index on an earlier unpublish) gets indexed on publish; a
     * partial update would fail with "document missing" for exactly those FAQs. The search
     * document is derived data: the engines report failures instead of throwing, so an
     * unreachable engine never turns a saved FAQ into an error response.
     *
     * @param array<string, int|string|null>|null $document
     */
    private function syncSearchDocument(Elasticsearch|OpenSearch $searchEngine, ?array $document, int $solutionId): void
    {
        if ($document === null) {
            $searchEngine->delete($solutionId);
            return;
        }

        $searchEngine->index($document);
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'faq/sticky', name: 'admin.api.faq.sticky', methods: ['POST'])]
    public function sticky(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::FAQ_EDIT);

        $data = $this->getJsonObject($request);

        $rawFaqIds = $data->faqIds ?? null;
        $faqIds = is_array($rawFaqIds) ? array_map(static fn(mixed $faqId): int => (int) $faqId, $rawFaqIds) : [];
        $faqLanguage = Filter::filterVar($data->faqLanguage ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $checked = Filter::filterVar($data->checked ?? false, FILTER_VALIDATE_BOOLEAN, false);

        if (!Token::getInstance($this->session)->verifyToken(
            page: 'pmf-csrf-token',
            requestToken: (string) ($data->csrf ?? ''),
        )) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        if ($faqIds !== []) {
            $this->userHasPermissionForLanguage(PermissionType::FAQ_EDIT, $faqLanguage);

            $stickyCategory = new Category($this->configuration, [], withPermission: false);
            $stickyCategoryRelation = new Relation($this->configuration, $stickyCategory);
            foreach ($faqIds as $faqId) {
                $this->userHasPermissionForCategoriesInLanguage(
                    PermissionType::FAQ_EDIT,
                    array_keys($stickyCategoryRelation->getCategories($faqId, $faqLanguage)),
                    $faqLanguage,
                );
            }

            // Object-level authorization: refuse the whole request if a single FAQ is not manageable.
            if (!$this->canManageFaqs($faqIds, $faqLanguage)) {
                return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
            }

            $faq = new FaqAdministration($this->configuration);
            $success = false;

            foreach ($faqIds as $faqId) {
                if (!Language::isASupportedLanguage($faqLanguage)) {
                    continue;
                }

                $success = $faq->updateRecordFlag($faqId, $faqLanguage, $checked, type: 'sticky');
            }

            if ($success) {
                return $this->json(['success' => Translation::get(key: 'ad_entry_savedsuc')], Response::HTTP_OK);
            }

            return $this->json(['error' => Translation::get(key: 'ad_entry_savedfail')], Response::HTTP_BAD_REQUEST);
        }

        return $this->json(['error' => 'No FAQ IDs provided.'], Response::HTTP_BAD_REQUEST);
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'faq/delete', name: 'admin.api.faq.delete', methods: ['DELETE'])]
    public function delete(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::FAQ_DELETE);

        $faq = new Faq($this->configuration);

        $data = $this->getJsonObject($request);

        $faqId = (int) Filter::filterVar($data->faqId ?? null, FILTER_VALIDATE_INT);
        $faqLanguage = Filter::filterVar($data->faqLanguage ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');

        if (!Token::getInstance($this->session)->verifyToken(
            page: 'pmf-csrf-token',
            requestToken: (string) ($data->csrf ?? ''),
        )) {
            return $this->json([
                'error' => 'CSRF Token - ' . Translation::getString(key: 'msgNoPermission'),
            ], Response::HTTP_UNAUTHORIZED);
        }

        // The language right does not depend on the record, so it is checked first:
        // a caller without any right for this language must not learn whether the
        // translation exists.
        $this->userHasPermissionForLanguage(PermissionType::FAQ_DELETE, $faqLanguage);

        // Without this guard a request naming a language the record is not translated
        // into would pass the category check with an empty category list, and the
        // delete below would still remove the rows that every translation shares.
        if (!$faq->hasTranslation($faqId, $faqLanguage)) {
            return $this->json(['error' => Translation::get(key: 'ad_entry_delfail')], Response::HTTP_NOT_FOUND);
        }

        $deleteCategory = new Category($this->configuration, [], withPermission: false);
        $deleteCategoryRelation = new Relation($this->configuration, $deleteCategory);
        $this->userHasPermissionForCategoriesInLanguage(
            PermissionType::FAQ_DELETE,
            array_keys($deleteCategoryRelation->getCategories($faqId, $faqLanguage)),
            $faqLanguage,
        );

        // Object-level authorization: the FAQ_DELETE right alone does not allow deleting FAQs of other categories.
        if (!$this->canManageFaqs([$faqId], $faqLanguage)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_FORBIDDEN);
        }

        $this->adminLog->log($this->currentUser, AdminLogType::FAQ_DELETE->value . ':' . $faqId);

        try {
            $faq->delete($faqId, $faqLanguage);
        } catch (FileException|AttachmentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return $this->json(['success' => Translation::get(key: 'ad_entry_delsuc')], Response::HTTP_OK);
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'faq/search', name: 'admin.api.faq.search', methods: ['POST'])]
    public function search(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::FAQ_EDIT);

        $data = $this->getJsonObject($request);

        if (!Token::getInstance($this->session)->verifyToken(
            page: 'pmf-csrf-token',
            requestToken: (string) ($data->csrf ?? ''),
        )) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $faqPermission = new FaqPermission($this->configuration);
        $faqSearch = new Search($this->configuration);
        $faqSearch->setCategory(new Category($this->configuration));

        $searchResultSet = new SearchResultSet($this->currentUser, $faqPermission, $this->configuration);
        $searchString = Filter::filterVar($data->search ?? null, FILTER_SANITIZE_SPECIAL_CHARS);

        if (is_string($searchString) && trim($searchString) !== '') {
            $searchResult = $faqSearch->searchForAdmin(
                trim($searchString),
                EditScope::forUser($this->currentUser->perm, $this->currentUser->getUserId()),
            );

            $searchResultSet->reviewResultSet($searchResult);

            $searchHelper = new SearchHelper($this->configuration);
            $searchHelper->setSearchTerm($searchString);

            return $this->json([
                'success' => $searchHelper->renderAdminSuggestionResult($searchResultSet),
            ], Response::HTTP_OK);
        }

        return $this->json(['error' => 'No search string provided.'], Response::HTTP_BAD_REQUEST);
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'faqs/sticky/order', name: 'admin.api.faqs.sticky.order', methods: ['POST'])]
    public function saveOrderOfStickyFaqs(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::FAQ_EDIT);

        [$currentUser, $currentGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

        $data = $this->getJsonObject($request);

        if (!Token::getInstance($this->session)->verifyToken(
            page: 'order-stickyfaqs',
            requestToken: (string) ($data->csrf ?? ''),
        )) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        /** @var mixed $faqIds */
        $faqIds = $data->faqIds ?? null;
        if (!is_array($faqIds)) {
            return $this->json(['error' => 'No FAQ IDs provided.'], Response::HTTP_BAD_REQUEST);
        }

        $faqIds = array_values(array_map(intval(...), $faqIds));

        // The record ACL checked by setStickyFaqOrder() says who may read an FAQ; whether the
        // user may edit it is decided by the category and language scope of the edit right.
        foreach ($faqIds as $faqId) {
            $this->userMayEditFaqInAnyLanguage($faqId);
        }

        if (!$this->adminFaq->setStickyFaqOrder($faqIds, $currentUser, $currentGroups)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        return $this->json(['success' => Translation::get(key: 'ad_categ_save_order')], Response::HTTP_OK);
    }

    /**
     * Ensures the edit right of the user covers at least one translation of the FAQ.
     *
     * The record permissions and the sticky order belong to the FAQ, not to one translation, so
     * the endpoints handling them know no language. An editor of any translation works with them
     * on the edit page; an editor of none must not reach them through the global right alone.
     * An FAQ that does not exist has no translation to verify against, so only a user whose
     * right is unrestricted may proceed.
     *
     * @throws ForbiddenException
     */
    private function userMayEditFaqInAnyLanguage(int $faqId): void
    {
        $scope = $this->currentUser->perm->getScopeForRight(
            $this->currentUser->getUserId(),
            PermissionType::FAQ_EDIT->value,
        );

        if ($scope->isUnrestricted()) {
            return;
        }

        $categoryRelation = new Relation(
            $this->configuration,
            new Category($this->configuration, [], withPermission: false),
        );

        // Language::isLanguageAvailable() reads the id 0 as "every FAQ".
        $languages = $faqId > 0 ? $this->configuration->getLanguage()->isLanguageAvailable($faqId) : [];
        foreach ($languages as $language) {
            if ($scope->allows(array_keys($categoryRelation->getCategories($faqId, $language)), $language)) {
                return;
            }
        }

        throw new ForbiddenException(message: sprintf(
            'User has no "%s" permission for FAQ %d.',
            PermissionType::FAQ_EDIT->name,
            $faqId,
        ));
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'faq/import', name: 'admin.api.faq.import', methods: ['POST'])]
    public function import(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::FAQ_ADD);

        /** @var UploadedFile|null $file */
        $file = $request->files->get(key: 'file');
        if (!$file instanceof UploadedFile) {
            return $this->json(['error' => 'Bad request: There is no file submitted.'], Response::HTTP_BAD_REQUEST);
        }

        if (!Token::getInstance($this->session)->verifyToken(
            page: 'importfaqs',
            requestToken: (string) $request->request->get(key: 'csrf'),
        )) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $faqImport = new Import($this->configuration);

        $errors = [];

        if (0 === $file->getError() && $faqImport->isCSVFile($file)) {
            $handle = fopen(filename: (string) $file->getRealPath(), mode: 'r');
            if ($handle === false) {
                return $this->json(['error' => 'The uploaded file could not be read.'], Response::HTTP_BAD_REQUEST);
            }

            $csvData = $faqImport->parseCSV($handle);

            if (!$faqImport->validateCSV($csvData)) {
                $result = [
                    'storedAll' => false,
                    'error' => Translation::get(key: 'msgCSVFileNotValidated'),
                ];
                return $this->json($result, Response::HTTP_BAD_REQUEST);
            }

            // Import::import() takes the target category and language straight from the row,
            // so the blanket FAQ_ADD check above is not enough: a user scoped to one category
            // or language could otherwise create records outside that scope. Vet every row
            // up front so a rejected file imports nothing at all.
            $scopeErrors = $this->findImportRowsOutOfScope($csvData);
            if ($scopeErrors !== []) {
                return $this->json([
                    'storedAll' => false,
                    'messages' => $scopeErrors,
                ], Response::HTTP_FORBIDDEN);
            }

            foreach ($csvData as $index => $record) {
                try {
                    if (!$faqImport->import($record)) {
                        $errors[] = sprintf('Row %d: import failed.', $index + 1);
                    }
                } catch (\Throwable $throwable) {
                    $errors[] = sprintf('Row %d: %s', $index + 1, $throwable->getMessage());
                }
            }

            if ($errors === []) {
                $result = [
                    'storedAll' => true,
                    'success' => Translation::get(key: 'msgImportSuccessful'),
                ];
                return $this->json($result, Response::HTTP_OK);
            }

            $result = [
                'storedAll' => false,
                'messages' => $errors,
            ];

            return $this->json($result, Response::HTTP_BAD_REQUEST);
        }

        $result = [
            'storedAll' => false,
            'error' => 'Bad request: The file is not a CSV file.',
        ];

        return $this->json($result, Response::HTTP_BAD_REQUEST);
    }

    /**
     * Returns one message per CSV row whose target category or language lies outside
     * the current user's FAQ_ADD scope, or that would go live without the publish right.
     * An empty array means every row may be imported.
     *
     * Column layout matches Import::import(): 0 = category id, 4 = language code,
     * 7 = active flag. A row with the active flag set is a create with status "published",
     * so it is gated by FAQ_PUBLISH exactly like create() is.
     *
     * @param array<array-key, array<array-key, mixed>> $csvData
     * @return array<int, string>
     */
    private function findImportRowsOutOfScope(array $csvData): array
    {
        $currentUser = $this->currentUser;
        $userId = $currentUser->getUserId();
        $addScope = $currentUser->perm->getScopeForRight($userId, PermissionType::FAQ_ADD->value);
        $messages = [];
        $rowNumber = 0;

        foreach ($csvData as $record) {
            ++$rowNumber;

            $categoryId = (int) Filter::filterVar($record[0] ?? null, FILTER_VALIDATE_INT, default: 0);
            $language = Filter::filterVar($record[4] ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');

            // The language is judged first: once it is covered at all, a denial can only come
            // from the category not being covered in that language.
            if (!$this->userHoldsRightInLanguage(PermissionType::FAQ_ADD, $language)) {
                $messages[] = sprintf(
                    Translation::getString(key: 'msgImportRowNoLanguagePermission'),
                    $rowNumber,
                    PermissionType::FAQ_ADD->name,
                    $language,
                );
                continue;
            }

            if ($categoryId <= 0 || !$addScope->allowsCategory($categoryId, $language)) {
                $messages[] = sprintf(
                    Translation::getString(key: 'msgImportRowNoCategoryPermission'),
                    $rowNumber,
                    PermissionType::FAQ_ADD->name,
                    $categoryId,
                );
                continue;
            }

            $isPublished = Filter::filterVar($record[7] ?? null, FILTER_VALIDATE_BOOLEAN) === true;
            if ($isPublished && !$this->userMayPublishIn([$categoryId], $language)) {
                $messages[] = sprintf(
                    Translation::getString(key: 'msgImportRowNoPublishPermission'),
                    $rowNumber,
                    PermissionType::FAQ_PUBLISH->name,
                );
            }
        }

        return $messages;
    }

    /**
     * Adds isAllowedToPublish to every listed FAQ with a fixed number of lookups.
     *
     * activate() authorizes against every category an FAQ is attached to, so the active-state
     * checkbox has to be offered on the same basis — judging only the requested category would
     * offer an action the API then rejects with a 403 for multi-category FAQs. The publish
     * scope is resolved once and the category memberships of all listed FAQs are loaded in one
     * query, because a userMayPublishIn() call per FAQ issues several permission queries per
     * row.
     *
     * @param list<array{id: int, ...}> $faqs
     * @return list<array{id: int, ...}>
     * @throws Exception
     */
    private function withPublishCapability(array $faqs, string $language): array
    {
        $currentUser = $this->currentUser;
        $publishRight = PermissionType::FAQ_PUBLISH->value;

        // Nobody may publish until the right, the language and the scope say otherwise.
        $allowedCategoryIds = [];

        if ($currentUser->isLoggedIn()) {
            $userId = $currentUser->getUserId();

            if (
                $currentUser->perm->hasPermission($userId, $publishRight)
                && $this->userHoldsRightInLanguage(PermissionType::FAQ_PUBLISH, $language)
            ) {
                // null means unrestricted — the same contract userMayPublishIn() evaluates.
                // Only the categories covered in this language count.
                $allowedCategoryIds = $currentUser
                    ->perm
                    ->getScopeForRight($userId, $publishRight)
                    ->categoryIdsIn($language);
            }
        }

        $categoryIdsByFaq =
            $allowedCategoryIds === null || $allowedCategoryIds === []
                ? []
                : new Relation(
                    $this->configuration,
                    new Category($this->configuration, [], withPermission: false),
                )->getCategoryIdsForRecords(array_column($faqs, 'id'), $language);

        foreach ($faqs as &$faqData) {
            $faqCategoryIds = $categoryIdsByFaq[$faqData['id']] ?? [];
            $faqData['isAllowedToPublish'] =
                $allowedCategoryIds === null
                || $faqCategoryIds !== [] && array_diff($faqCategoryIds, $allowedCategoryIds) === [];
        }

        unset($faqData);

        return $faqs;
    }

    /**
     * Decides the editorial status an update should persist.
     *
     * A user without the publish right may still edit a published FAQ; their save must
     * not change whether it is live. The editor omits the field for those users, and an
     * absent field is deliberately distinct from an explicit status — treating the two
     * alike would unpublish an FAQ on every ordinary save. A request that does try a
     * gated transition without the right is rejected rather than silently downgraded.
     *
     * @param int[] $categoryIds the FAQ's current and submitted categories
     * @throws ForbiddenException|Exception
     */
    private function resolveStatusChange(
        ?FaqStatus $requestedStatus,
        FaqStatus $currentStatus,
        string $faqLanguage,
        array $categoryIds,
    ): FaqStatus {
        if ($requestedStatus === null || $requestedStatus === $currentStatus) {
            return $currentStatus;
        }

        if (
            $currentStatus->transitionRequiresPublishRight($requestedStatus)
            && !$this->userMayPublishIn($categoryIds, $faqLanguage)
        ) {
            throw new ForbiddenException(message: sprintf(
                'User has no "%s" permission.',
                PermissionType::FAQ_PUBLISH->name,
            ));
        }

        return $requestedStatus;
    }

    /**
     * Resolves who may receive the "new FAQ" Web Push for the given permissions.
     *
     * Returns null when the FAQ is unrestricted (every subscriber may be notified) and
     * otherwise the IDs of the users allowed to read the FAQ: the explicitly permitted
     * users plus the members of the permitted groups. An empty array means nobody.
     *
     * @param int[] $restrictedUsers  the permitted user IDs, [-1] meaning every user
     * @param int[] $restrictedGroups the permitted group IDs, [-1] meaning every group
     * @return int[]|null
     */
    private function resolvePushRecipients(array $restrictedUsers, array $restrictedGroups): ?array
    {
        $groupsApply = $this->configuration->get(item: 'security.permLevel') !== 'basic';
        $allUsers = $restrictedUsers === [-1];
        $allGroups = !$groupsApply || $restrictedGroups === [-1];

        if ($allUsers && $allGroups) {
            return null;
        }

        $userIds = array_filter($restrictedUsers, static fn(int $id): bool => $id > 0);

        if ($groupsApply && $this->currentUser->perm instanceof MediumPermission) {
            foreach ($restrictedGroups as $groupId) {
                if ($groupId <= 0) {
                    continue;
                }

                $userIds = [...$userIds, ...$this->currentUser->perm->getGroupMembers($groupId)];
            }
        }

        return array_values(array_unique(array_map(intval(...), $userIds)));
    }

    /**
     * Whether the current user may answer the given open question. A publicly visible question is
     * open to everyone who may add FAQs; one still waiting for moderation (is_visible = 'N') only
     * to the users of the open questions queue, which requires QUESTION_DELETE.
     *
     * @param array<string, int|string> $openQuestion the stored question, [] if there is none
     */
    private function userMayAnswerOpenQuestion(array $openQuestion): bool
    {
        if ($openQuestion === []) {
            return false;
        }

        if (($openQuestion['is_visible'] ?? 'N') === 'Y') {
            return true;
        }

        return $this->currentUser->perm->hasPermission(
            $this->currentUser->getUserId(),
            PermissionType::QUESTION_DELETE->value,
        );
    }
}
