<?php

/**
 * The Administration FAQs Controller
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2024-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2024-12-23
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Administration\Changelog;
use phpMyFAQ\Administration\Revision;
use phpMyFAQ\Attachment\AttachmentFactory;
use phpMyFAQ\Category;
use phpMyFAQ\Category\CategoryTreeRestrictionFilter;
use phpMyFAQ\Category\Relation;
use phpMyFAQ\Comments;
use phpMyFAQ\ContentGap\ContentGapFilter;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Entity\SeoEntity;
use phpMyFAQ\Enums\AdminLogType;
use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Enums\SeoType;
use phpMyFAQ\Faq;
use phpMyFAQ\Faq\Permission;
use phpMyFAQ\Faq\Permission as FaqPermission;
use phpMyFAQ\Faq\PublicationWindow;
use phpMyFAQ\FaqTemplate\FaqTemplateRepository;
use phpMyFAQ\Filter;
use phpMyFAQ\Helper\CategoryHelper;
use phpMyFAQ\Helper\LanguageHelper;
use phpMyFAQ\Helper\UserHelper;
use phpMyFAQ\Language\LanguageRestrictionFilter;
use phpMyFAQ\Link;
use phpMyFAQ\Link\Util\TitleSlugifier;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\Question;
use phpMyFAQ\Security\Attribute\ChecksObject;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Security\Attribute\MayCheckObject;
use phpMyFAQ\Security\ObjectAccess\FaqAction;
use phpMyFAQ\Security\ObjectAccess\Placement;
use phpMyFAQ\Security\ObjectAccess\StoredFaqInLanguage;
use phpMyFAQ\Seo;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Tags;
use phpMyFAQ\Translation;
use phpMyFAQ\Twig\Extensions\FormatBytesTwigExtension;
use phpMyFAQ\Twig\Extensions\IsoDateTwigExtension;
use phpMyFAQ\Twig\Extensions\UserNameTwigExtension;
use phpMyFAQ\User\CurrentUser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Error\LoaderError;
use Twig\Extension\AttributeExtension;

final class FaqController extends AbstractAdministrationController
{
    /* @mago-expect lint:excessive-parameter-list - the controller dependencies are injected explicitly; a service split is planned with the admin rework */
    public function __construct(
        private readonly Comments $comments,
        private readonly Faq $faq,
        private readonly Tags $tags,
        private readonly Seo $seo,
        private readonly CategoryHelper $categoryHelper,
        private readonly UserHelper $userHelper,
        private readonly FaqPermission $faqPermission,
        private readonly Changelog $changelog,
        private readonly Question $question,
        private readonly FaqTemplateRepository $faqTemplateRepository,
    ) {
        parent::__construct();
    }

    /**
     * @throws Exception
     * @throws LoaderError
     * @throws \Exception
     */
    // The overview only lists FAQs; its data endpoint (admin.api.faqs) and the menu entry are gated on
    // FAQ_EDIT, and every row action enforces its own right (approve, delete, ...) in the API.
    #[Route(path: '/faqs', name: 'admin.faqs', methods: ['GET'])]
    #[IsGranted(PermissionType::FAQ_EDIT)]
    public function index(Request $request): Response
    {
        [$currentAdminUser, $currentAdminGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

        $category = new Category($this->configuration, $currentAdminGroups, true);
        $category->setUser($currentAdminUser);
        $category->setGroups($currentAdminGroups);
        $category->buildCategoryTree();

        $categoryRelation = new Relation($this->configuration, $category);
        $categoryRelation->setGroups($currentAdminGroups);

        return $this->render('@admin/content/faq.overview.twig', [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            'csrfTokenSearch' => Token::getInstance($this->session)->getTokenInput('pmf-csrf-token'),
            'csrfTokenOverview' => Token::getInstance($this->session)->getTokenString('pmf-csrf-token'),
            'categories' => $this->getFilteredCategoryTree($category, PermissionType::FAQ_EDIT),
            'numberOfRecords' => $categoryRelation->getNumberOfFaqsPerCategory(),
            'numberOfComments' => $this->comments->getNumberOfCommentsByCategory(),
        ]);
    }

    /**
     * @throws Exception
     * @throws LoaderError
     * @throws \Exception
     * @todo refactor Twig template variables
     */
    #[Route(path: '/faq/add', name: 'admin.faq.add', methods: ['GET'])]
    #[IsGranted(PermissionType::FAQ_ADD)]
    #[MayCheckObject(FaqAction::Create)]
    public function add(Request $request): Response
    {
        [$currentAdminUser, $currentAdminGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

        $category = new Category($this->configuration, $currentAdminGroups, true);
        $category->setUser($currentAdminUser);
        $category->setGroups($currentAdminGroups);
        $category->buildCategoryTree();

        $this->categoryHelper->setCategory($category);

        $this->adminLog->log($this->currentUser, AdminLogType::FAQ_ADD->value);
        $categories = [];

        $faqData = [
            'id' => 0,
            'lang' => $this->configuration->getLanguage()->getLanguage(),
            'revision_id' => 0,
            'author' => $this->currentUser->getUserData('display_name'),
            'email' => $this->currentUser->getUserData('email'),
            'comment' => $this->configuration->get(item: 'records.defaultAllowComments') ? 'checked' : null,
        ];

        // A FAQ created from a search without results (content gaps) starts with that search term.
        $prefilledQuestion = $this->queryString($request, 'question');
        if ($prefilledQuestion !== '') {
            $faqData['title'] = mb_substr(trim(strip_tags($prefilledQuestion)), start: 0, length: 255);
        }

        // Language codes are lower case everywhere: in the permission scopes and in the language select.
        $prefilledLanguage = strtolower($this->queryString($request, 'lang'));
        if (
            preg_match(ContentGapFilter::LANGUAGE_PATTERN, $prefilledLanguage) === 1
            && $this->isGranted(FaqAction::Create, Placement::inLanguage($prefilledLanguage))
        ) {
            $faqData['lang'] = $prefilledLanguage;
        }

        $this->addExtension(new AttributeExtension(IsoDateTwigExtension::class));
        $this->addExtension(new AttributeExtension(UserNameTwigExtension::class));
        $this->addExtension(new AttributeExtension(FormatBytesTwigExtension::class));
        return $this->render('@admin/content/faq.editor.twig', [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            ...$this->getBaseTemplateVars(),
            'header' => Translation::get(key: 'msgAddFAQ'),
            'editExistingFaq' => false,
            'faqRevisionId' => 0,
            'faqData' => $faqData,
            'openQuestionId' => 0,
            'publicationStart' => '',
            'publicationEnd' => '',
            'categoryTree' => $this->getFilteredCategoryTree($category, PermissionType::FAQ_ADD),
            'selectedCategories' => $categories,
            'languageOptions' => $this->getFilteredLanguageOptions($faqData['lang'], PermissionType::FAQ_ADD),
            'attachments' => [],
            'allGroups' => true,
            'restrictedGroups' => false,
            'groupPermissionOptions' => $this->currentUser->perm instanceof MediumPermission
                ? $this->currentUser->perm->getAllGroupsOptions([-1], $this->currentUser)
                : '',
            'allUsers' => true,
            'restrictedUsers' => false,
            'userSelection' => $this->userHelper->getAllUsersForTemplate(-1, true),
            'changelogs' => [],
            'hasPermissionForPublish' => $this->currentUser->perm->hasPermission(
                $this->currentUser->getUserId(),
                PermissionType::FAQ_PUBLISH->value,
            ),
            'faqStatus' => FaqStatus::Draft->value,
            'nextSolutionId' => $this->faq->getNextSolutionId(),
            'nextFaqId' => $this->configuration->getDb()->nextId(Database::getTablePrefix() . 'faqdata', 'id'),
        ]);
    }

    /**
     * A query parameter as a string; an absent or non-string value (such as "question[]=x") counts as empty.
     */
    private function queryString(Request $request, string $name): string
    {
        return is_string($request->query->all()[$name] ?? null) ? (string) $request->query->all()[$name] : '';
    }

    #[Route(path: '/faq/add/{categoryId}/{categoryLanguage}', name: 'admin.faq.add.category', methods: ['GET'])]
    #[IsGranted(PermissionType::FAQ_ADD)]
    #[ChecksObject(FaqAction::Create)]
    public function addInCategory(Request $request): Response
    {
        [$currentAdminUser, $currentAdminGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

        $category = new Category($this->configuration, $currentAdminGroups, true);
        $category->setUser($currentAdminUser);
        $category->setGroups($currentAdminGroups);
        $category->buildCategoryTree();

        $categoryId = (int) Filter::filterVar($request->attributes->get('categoryId'), FILTER_VALIDATE_INT);
        $categoryLanguage = Filter::filterVar(
            $request->attributes->get('categoryLanguage'),
            FILTER_SANITIZE_SPECIAL_CHARS,
            '',
        );

        $this->denyUnlessGranted(FaqAction::Create, Placement::inAnyLanguage([$categoryId]));

        $this->categoryHelper->setCategory($category);

        $this->adminLog->log($this->currentUser, AdminLogType::FAQ_ADD->value);

        $faqData = [
            'id' => 0,
            'lang' => $categoryLanguage,
            'revision_id' => 0,
            'author' => $this->currentUser->getUserData('display_name'),
            'email' => $this->currentUser->getUserData('email'),
            'comment' => $this->configuration->get(item: 'records.defaultAllowComments') ? 'checked' : null,
        ];

        $this->addExtension(new AttributeExtension(IsoDateTwigExtension::class));
        $this->addExtension(new AttributeExtension(UserNameTwigExtension::class));
        $this->addExtension(new AttributeExtension(FormatBytesTwigExtension::class));
        return $this->render('@admin/content/faq.editor.twig', [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            ...$this->getBaseTemplateVars(),
            'header' => Translation::get(key: 'msgAddFAQ'),
            'editExistingFaq' => false,
            'faqRevisionId' => 0,
            'faqData' => $faqData,
            'openQuestionId' => 0,
            'publicationStart' => '',
            'publicationEnd' => '',
            'categoryTree' => $this->getFilteredCategoryTree($category, PermissionType::FAQ_ADD),
            'selectedCategories' => $categoryId,
            'languageOptions' => $this->getFilteredLanguageOptions($faqData['lang'], PermissionType::FAQ_ADD),
            'attachments' => [],
            'allGroups' => true,
            'restrictedGroups' => false,
            'groupPermissionOptions' => $this->currentUser->perm instanceof MediumPermission
                ? $this->currentUser->perm->getAllGroupsOptions([-1], $this->currentUser)
                : '',
            'allUsers' => true,
            'restrictedUsers' => false,
            'userSelection' => $this->userHelper->getAllUsersForTemplate(-1, true),
            'changelogs' => [],
            'hasPermissionForPublish' => $this->currentUser->perm->hasPermission(
                $this->currentUser->getUserId(),
                PermissionType::FAQ_PUBLISH->value,
            ),
            'faqStatus' => FaqStatus::Draft->value,
            'nextSolutionId' => $this->faq->getNextSolutionId(),
            'nextFaqId' => $this->configuration->getDb()->nextId(Database::getTablePrefix() . 'faqdata', 'id'),
        ]);
    }

    /**
     * @throws Exception
     * @throws LoaderError
     * @throws \Exception
     * @todo refactor Twig template variables
     */
    #[Route(path: '/faq/edit/{faqId}/{faqLanguage}', name: 'admin.faq.edit', methods: ['GET', 'POST'])]
    #[IsGranted(PermissionType::FAQ_EDIT)]
    #[ChecksObject(FaqAction::Edit, FaqAction::Publish)]
    public function edit(Request $request): Response
    {
        [$currentAdminUser, $currentAdminGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

        $faqId = (int) Filter::filterVar($request->attributes->get('faqId'), FILTER_VALIDATE_INT);
        $faqLanguage = Filter::filterVar($request->attributes->get('faqLanguage'), FILTER_SANITIZE_SPECIAL_CHARS, '');
        $selectedRevisionId = Filter::filterVar($request->request->get('selectedRevisionId'), FILTER_VALIDATE_INT);
        if (!$selectedRevisionId) {
            $selectedRevisionId = null;
        }

        $category = new Category($this->configuration, $currentAdminGroups, true, $faqLanguage);
        $category->setUser($currentAdminUser);
        $category->setGroups($currentAdminGroups);
        $category->buildCategoryTree();

        $this->categoryHelper->setCategory($category);

        $categoryRelation = new Relation($this->configuration, $category);

        $categories = $categoryRelation->getCategories($faqId, $faqLanguage);

        $this->denyUnlessGranted(FaqAction::Edit, new StoredFaqInLanguage($faqId, $faqLanguage));

        $this->adminLog->log($this->currentUser, AdminLogType::FAQ_EDIT->value . ':' . $faqId);

        // The scope was checked against the route language, so load that row and not the one
        // matching the admin's UI language (?lang=), which may be a translation out of scope.
        $this->faq->getFaq($faqId, null, true, $faqLanguage);
        $faqData = $this->faq->faqRecord;

        if ($selectedRevisionId !== null && $selectedRevisionId !== (int) $faqData['revision_id']) {
            $this->faq->getFaq($faqId, $selectedRevisionId, true, $faqLanguage);
            $faqData = $this->faq->faqRecord;
            $faqData['revision_id'] = $selectedRevisionId;
        }

        // No row in the authorized language: stop before tags, attachments and permissions are
        // loaded by id alone, which would disclose data of a translation outside the scope.
        if (42 === (int) ($faqData['solution_id'] ?? 0)) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        $faqData = $this->normalizeCommentFlag($faqData);

        // Tags
        $faqData['tags'] = implode(', ', $this->tags->getAllTagsById($faqId));

        // SERP
        $seoEntity = new SeoEntity();
        $seoEntity->setSeoType(SeoType::FAQ)->setReferenceId($faqId)->setReferenceLanguage($faqLanguage);
        $seoData = $this->seo->get($seoEntity);
        $faqData['serp-title'] = $seoData->getTitle();
        $faqData['serp-description'] = $seoData->getDescription();

        $attachmentList = AttachmentFactory::fetchByRecordId($this->configuration, $faqId);

        $faqRevision = new Revision($this->configuration);
        $revisions = $faqRevision->get($faqId, $faqLanguage, (string) $faqData['author']);

        $faqUrl = sprintf(
            '%scontent/%d/%d/%s/%s.html',
            $this->configuration->getDefaultUrl(),
            $category->getCategoryIdFromFaq($faqId),
            $faqId,
            $faqLanguage,
            TitleSlugifier::slug((string) $faqData['title']),
        );

        // User permissions
        $userPermission = $this->faqPermission->get(Permission::USER, $faqId);
        $allUsers = false;
        $restrictedUsers = true;
        if (count($userPermission) === 0 || $userPermission[0] === -1) {
            $allUsers = true;
            $restrictedUsers = false;
            $userPermission[0] = -1;
        }

        // Group permissions
        $groupPermission = $this->faqPermission->get(Permission::GROUP, $faqId);
        $allGroups = false;
        $restrictedGroups = true;
        if (count($groupPermission) === 0 || $groupPermission[0] === -1) {
            $allGroups = true;
            $restrictedGroups = false;
            $groupPermission[0] = -1;
        }

        $this->addExtension(new AttributeExtension(IsoDateTwigExtension::class));
        $this->addExtension(new AttributeExtension(UserNameTwigExtension::class));
        $this->addExtension(new AttributeExtension(FormatBytesTwigExtension::class));

        return $this->render('@admin/content/faq.editor.twig', [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            ...$this->getBaseTemplateVars(),
            'header' =>
                Translation::getString(key: 'ad_entry_edit_1') . ' ' . Translation::getString(key: 'ad_entry_edit_2'),
            'editExistingFaq' => true,
            'currentRevision' => sprintf(
                '%s 1.%d',
                Translation::getString(key: 'msgRevision'),
                $selectedRevisionId ?? (int) $faqData['revision_id'],
            ),
            'numberOfRevisions' => count($revisions),
            'faqId' => $faqId,
            'faqLang' => $faqLanguage,
            'revisions' => $revisions,
            'selectedRevisionId' => $selectedRevisionId ?? $faqData['revision_id'],
            'faqRevisionId' => $faqData['revision_id'],
            'faqData' => $faqData,
            'faqUrl' => $faqUrl,
            'openQuestionId' => 0,
            ...$this->getPublicationWindowInputs($faqData),
            'categoryTree' => $this->getFilteredCategoryTree($category, PermissionType::FAQ_EDIT),
            'selectedCategories' => $categories,
            'languageOptions' => $this->getFilteredLanguageOptions($faqLanguage, PermissionType::FAQ_EDIT),
            'attachments' => $attachmentList,
            'allGroups' => $allGroups,
            'restrictedGroups' => $restrictedGroups,
            'groupPermissionOptions' => $this->currentUser->perm instanceof MediumPermission
                ? $this->currentUser->perm->getAllGroupsOptions([-1], $this->currentUser)
                : '',
            'allUsers' => $allUsers,
            'restrictedUsers' => $restrictedUsers,
            'userSelection' => $this->userHelper->getAllUsersForTemplate(-1, true),
            'changelogs' => $this->changelog->getByFaqId($faqId),
            // Scoped to this FAQ, so a publisher restricted to other categories or languages is
            // not offered a control that the API would reject.
            'hasPermissionForPublish' => $this->isGranted(
                FaqAction::Publish,
                new StoredFaqInLanguage($faqId, $faqLanguage),
            ),
            'faqStatus' => $faqData['status'] ?? FaqStatus::Draft->value,
            'nextSolutionId' => $this->faq->getNextSolutionId(),
            'nextFaqId' => $this->configuration->getDb()->nextId(Database::getTablePrefix() . 'faqdata', 'id'),
        ]);
    }

    /**
     * @throws Exception
     * @throws LoaderError
     * @throws \Exception
     * @todo refactor Twig template variables
     */
    #[Route(path: '/faq/copy/{faqId}/{faqLanguage}', name: 'admin.faq.copy', methods: ['GET'])]
    #[IsGranted(PermissionType::FAQ_ADD)]
    #[ChecksObject(FaqAction::Edit)]
    public function copy(Request $request): Response
    {
        [$currentAdminUser, $currentAdminGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

        $category = new Category($this->configuration, $currentAdminGroups, true);
        $category->setUser($currentAdminUser);
        $category->setGroups($currentAdminGroups);
        $category->buildCategoryTree();

        $this->categoryHelper->setCategory($category);

        $faqId = (int) Filter::filterVar($request->attributes->get('faqId'), FILTER_VALIDATE_INT);
        $faqLanguage = Filter::filterVar($request->attributes->get('faqLanguage'), FILTER_SANITIZE_SPECIAL_CHARS, '');

        // Copying pre-fills the editor with the full source record, including drafts and the
        // private editor notes, so the caller needs the same right on the source as edit()
        // demands: FAQ_EDIT in every category of the record and in its language. FAQ_ADD alone
        // only covers the copy that will be created.
        $this->denyUnlessGranted(FaqAction::Edit, new StoredFaqInLanguage($faqId, $faqLanguage));

        $this->adminLog->log($this->currentUser, AdminLogType::FAQ_COPY->value . ':' . $faqId);

        $categories = [];

        $this->faq->getFaq($faqId, null, true, $faqLanguage);
        $faqData = $this->normalizeCommentFlag($this->faq->faqRecord);
        $faqData['title'] = 'Copy of ' . (string) $faqData['title'];

        $this->addExtension(new AttributeExtension(IsoDateTwigExtension::class));
        $this->addExtension(new AttributeExtension(UserNameTwigExtension::class));
        $this->addExtension(new AttributeExtension(FormatBytesTwigExtension::class));
        return $this->render('@admin/content/faq.editor.twig', [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            ...$this->getBaseTemplateVars(),
            'header' =>
                Translation::getString(key: 'ad_entry_edit_1') . ' ' . Translation::getString(key: 'ad_entry_edit_2'),
            'editExistingFaq' => false,
            'faqId' => 0,
            'faqLang' => $faqLanguage,
            'faqRevisionId' => 0,
            'faqData' => $faqData,
            'openQuestionId' => 0,
            ...$this->getPublicationWindowInputs($faqData),
            'categoryTree' => $this->getFilteredCategoryTree($category, PermissionType::FAQ_ADD),
            'selectedCategories' => $categories,
            'languageOptions' => $this->getFilteredLanguageOptions($faqLanguage, PermissionType::FAQ_ADD),
            'attachments' => [],
            'allGroups' => true,
            'restrictedGroups' => false,
            'groupPermissionOptions' => $this->currentUser->perm instanceof MediumPermission
                ? $this->currentUser->perm->getAllGroupsOptions([-1], $this->currentUser)
                : '',
            'allUsers' => true,
            'restrictedUsers' => false,
            'userSelection' => $this->userHelper->getAllUsersForTemplate(-1, true),
            'changelogs' => [],
            'hasPermissionForPublish' => $this->currentUser->perm->hasPermission(
                $this->currentUser->getUserId(),
                PermissionType::FAQ_PUBLISH->value,
            ),
            'faqStatus' => FaqStatus::Draft->value,
            'nextSolutionId' => $this->faq->getNextSolutionId(),
            'nextFaqId' => $this->configuration->getDb()->nextId(Database::getTablePrefix() . 'faqdata', 'id'),
        ]);
    }

    /**
     * @throws Exception
     * @throws LoaderError
     * @throws \Exception
     * @todo refactor Twig template variables
     */
    #[Route(path: '/faq/translate/{faqId}/{faqLanguage}', name: 'admin.faq.translate', methods: ['GET'])]
    #[IsGranted(PermissionType::FAQ_TRANSLATE)]
    #[ChecksObject(FaqAction::Translate)]
    public function translate(Request $request): Response
    {
        [$currentAdminUser, $currentAdminGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

        $category = new Category($this->configuration, $currentAdminGroups, true);
        $category->setUser($currentAdminUser);
        $category->setGroups($currentAdminGroups);
        $category->buildCategoryTree();

        $this->categoryHelper->setCategory($category);

        $faqId = (int) Filter::filterVar($request->attributes->get('faqId'), FILTER_VALIDATE_INT);
        $faqLanguage = Filter::filterVar($request->attributes->get('faqLanguage'), FILTER_SANITIZE_SPECIAL_CHARS, '');

        // A translator restricted to certain categories may only read source records from
        // those categories. The language is deliberately not checked here: the translate right
        // is scoped to the target language, which is chosen in the editor, not to the source.
        $this->denyUnlessGranted(FaqAction::Translate, new StoredFaqInLanguage($faqId, $faqLanguage));

        $this->adminLog->log($this->currentUser, AdminLogType::FAQ_TRANSLATE->value . ':' . $faqId);

        $categories = [];

        $this->faq->getFaq($faqId, null, true, $faqLanguage);
        $faqData = $this->normalizeCommentFlag($this->faq->faqRecord);
        $faqData['title'] = 'Translation of ' . (string) $faqData['title'];

        $this->addExtension(new AttributeExtension(IsoDateTwigExtension::class));
        $this->addExtension(new AttributeExtension(UserNameTwigExtension::class));
        $this->addExtension(new AttributeExtension(FormatBytesTwigExtension::class));
        return $this->render('@admin/content/faq.editor.twig', [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            ...$this->getBaseTemplateVars(),
            'header' =>
                Translation::getString(key: 'ad_entry_edit_1') . ' ' . Translation::getString(key: 'ad_entry_edit_2'),
            'editExistingFaq' => false,
            'faqId' => 0,
            'faqLang' => $faqLanguage,
            'faqRevisionId' => 0,
            'faqData' => $faqData,
            'openQuestionId' => 0,
            ...$this->getPublicationWindowInputs($faqData),
            'categoryTree' => $this->getFilteredCategoryTree($category, PermissionType::FAQ_ADD),
            'selectedCategories' => $categories,
            'languageOptions' => $this->getFilteredLanguageOptions($faqLanguage, PermissionType::FAQ_ADD),
            'attachments' => [],
            'allGroups' => true,
            'restrictedGroups' => false,
            'groupPermissionOptions' => $this->currentUser->perm instanceof MediumPermission
                ? $this->currentUser->perm->getAllGroupsOptions([-1], $this->currentUser)
                : '',
            'allUsers' => true,
            'restrictedUsers' => false,
            'userSelection' => $this->userHelper->getAllUsersForTemplate(-1, true),
            'changelogs' => [],
            'hasPermissionForPublish' => $this->currentUser->perm->hasPermission(
                $this->currentUser->getUserId(),
                PermissionType::FAQ_PUBLISH->value,
            ),
            'faqStatus' => FaqStatus::Draft->value,
            'nextSolutionId' => $this->faq->getNextSolutionId(),
            'nextFaqId' => $this->configuration->getDb()->nextId(Database::getTablePrefix() . 'faqdata', 'id'),
        ]);
    }

    /**
     * Whether the current user may read the given open question to answer it. A publicly visible
     * question is open to everyone who may add FAQs; one still waiting for moderation
     * (is_visible = 'N') only to the users of the open questions queue, which requires
     * QUESTION_DELETE.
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

    /**
     * @throws Exception
     * @throws LoaderError
     * @throws \Exception
     * @todo refactor Twig template variables
     */
    #[Route(path: '/faq/answer/{questionId}/{faqLanguage}', name: 'admin.faq.answer', methods: ['GET'])]
    #[IsGranted(PermissionType::FAQ_ADD)]
    public function answer(Request $request): Response
    {
        [$currentAdminUser, $currentAdminGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

        $category = new Category($this->configuration, $currentAdminGroups, true);
        $category->setUser($currentAdminUser);
        $category->setGroups($currentAdminGroups);
        $category->buildCategoryTree();

        $this->categoryHelper->setCategory($category);

        $questionId = (int) Filter::filterVar($request->attributes->get('questionId'), FILTER_VALIDATE_INT);
        $faqLanguage = Filter::filterVar($request->attributes->get('faqLanguage'), FILTER_SANITIZE_SPECIAL_CHARS, '');

        $this->adminLog->log($this->currentUser, AdminLogType::FAQ_ANSWER_ADD->value . ':' . $questionId);

        $questionData = $this->question->get($questionId);

        // A question waiting for moderation is answered the same way as one that does not
        // exist, so its id cannot be probed.
        if (!$this->userMayAnswerOpenQuestion($questionData)) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        $faqData = [
            'id' => 0,
            'lang' => $this->configuration->getLanguage()->getLanguage(),
            'title' => $questionData['question'] ?? '',
            'revision_id' => 0,
            'author' => $this->currentUser->getUserData('display_name'),
            'email' => $this->currentUser->getUserData('email'),
            'comment' => $this->configuration->get(item: 'records.defaultAllowComments') ? 'checked' : null,
        ];

        $categories = [
            'category_id' => $questionData['category_id'] ?? [],
            'category_lang' => $faqLanguage,
        ];

        $this->addExtension(new AttributeExtension(IsoDateTwigExtension::class));
        $this->addExtension(new AttributeExtension(UserNameTwigExtension::class));
        $this->addExtension(new AttributeExtension(FormatBytesTwigExtension::class));
        return $this->render('@admin/content/faq.editor.twig', [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            ...$this->getBaseTemplateVars(),
            'header' =>
                Translation::getString(key: 'ad_entry_edit_1') . ' ' . Translation::getString(key: 'ad_entry_edit_2'),
            'editExistingFaq' => false,
            'faqId' => 0,
            'faqLang' => $faqLanguage,
            'faqRevisionId' => 0,
            'faqData' => $faqData,
            'openQuestionId' => $questionId,
            'publicationStart' => '',
            'publicationEnd' => '',
            'categoryTree' => $this->getFilteredCategoryTree($category, PermissionType::FAQ_ADD),
            'selectedCategories' => $categories,
            'languageOptions' => $this->getFilteredLanguageOptions($faqLanguage, PermissionType::FAQ_ADD),
            'attachments' => [],
            'allGroups' => true,
            'restrictedGroups' => false,
            'groupPermissionOptions' => $this->currentUser->perm instanceof MediumPermission
                ? $this->currentUser->perm->getAllGroupsOptions([-1], $this->currentUser)
                : '',
            'allUsers' => true,
            'restrictedUsers' => false,
            'userSelection' => $this->userHelper->getAllUsersForTemplate(-1, true),
            'changelogs' => [],
            'hasPermissionForPublish' => $this->currentUser->perm->hasPermission(
                $this->currentUser->getUserId(),
                PermissionType::FAQ_PUBLISH->value,
            ),
            'faqStatus' => FaqStatus::Draft->value,
            'nextSolutionId' => $this->faq->getNextSolutionId(),
            'nextFaqId' => $this->configuration->getDb()->nextId(Database::getTablePrefix() . 'faqdata', 'id'),
        ]);
    }

    /**
     * @throws \Exception
     * @return array<string, mixed>
     */
    private function getBaseTemplateVars(): array
    {
        $token = Token::getInstance($this->session);

        $canAddAttachments = $this->currentUser->perm->hasPermission(
            $this->currentUser->getUserId(),
            PermissionType::ATTACHMENT_ADD->value,
        );

        $canDeleteAttachments = $this->currentUser->perm->hasPermission(
            $this->currentUser->getUserId(),
            PermissionType::ATTACHMENT_DELETE->value,
        );

        $canTranslateFaqs = $this->currentUser->perm->hasPermission(
            $this->currentUser->getUserId(),
            PermissionType::FAQ_TRANSLATE->value,
        );

        return [
            'csrfToken' => $token->getTokenString('pmf-csrf-token'),
            'csrfTokenTranslate' => $token->getTokenString('translate'),
            'csrfTokenDeleteAttachment' => $token->getTokenString('delete-attachment'),
            'csrfTokenUploadAttachment' => $token->getTokenString('upload-attachment'),
            'isEditorEnabled' => $this->configuration->get(item: 'main.enableWysiwygEditor'),
            'isMarkdownEditorEnabled' => $this->configuration->get(item: 'main.enableMarkdownEditor'),
            'faqTemplates' => $this->faqTemplateRepository->fetchAll(),
            'isBasicPermission' => $this->configuration->get(item: 'security.permLevel') === 'basic',
            'defaultUrl' => $this->configuration->getDefaultUrl(),
            'canBeNewRevision' => (bool) $this->configuration->get(item: 'records.enableAutoRevisions'),
            'maxAttachmentSize' => $this->configuration->get(item: 'records.maxAttachmentSize'),
            'hasPermissionForAddAttachments' => $canAddAttachments,
            'hasPermissionForDeleteAttachments' => $canDeleteAttachments,
            'hasPermissionForTranslateFaqs' => $canTranslateFaqs,
            'ad_entry_restricted_groups' => Translation::get(key: 'ad_entry_restricted_groups'),
            'ad_entry_userpermission' => Translation::get(key: 'ad_entry_userpermission'),
            'ad_entry_restricted_users' => Translation::get(key: 'ad_entry_restricted_users'),
            'ad_entry_changelog' => Translation::get(key: 'ad_entry_changelog'),
            'ad_entry_changed' => Translation::get(key: 'ad_entry_changed'),
            'ad_admin_notes_hint' => Translation::get(key: 'ad_admin_notes_hint'),
            'ad_admin_notes' => Translation::get(key: 'ad_admin_notes'),
            'ad_entry_changelog_history' => Translation::get(key: 'ad_entry_changelog_history'),
            'ad_gen_reset' => Translation::get(key: 'ad_gen_reset'),
            'ad_entry_save' => Translation::get(key: 'ad_entry_save'),
            'ad_entry_status' => Translation::get(key: 'ad_entry_status'),
            'ad_entry_visibility' => Translation::get(key: 'ad_entry_visibility'),
            'ad_entry_not_visibility' => Translation::get(key: 'ad_entry_not_visibility'),
            'msgNoPublishPermission' => Translation::get(key: 'msgNoPublishPermission'),
            'ad_entry_new_revision' => Translation::get(key: 'ad_entry_new_revision'),
            'ad_gen_yes' => Translation::get(key: 'ad_gen_yes'),
            'ad_gen_no' => Translation::get(key: 'ad_gen_no'),
            'ad_entry_allowComments' => Translation::get(key: 'ad_entry_allowComments'),
            'ad_entry_solution_id' => Translation::get(key: 'ad_entry_solution_id'),
            'ad_att_addto' => Translation::get(key: 'ad_att_addto'),
            'ad_att_addto_2' => Translation::get(key: 'ad_att_addto_2'),
            'ad_att_att' => Translation::get(key: 'ad_att_att'),
            'ad_att_butt' => Translation::get(key: 'ad_att_butt'),
            'ad_changerev' => Translation::get(key: 'ad_changerev'),
            'ad_view_faq' => Translation::get(key: 'ad_view_faq'),
        ];
    }

    /**
     * Returns the category tree reduced to the categories the current user
     * may exercise the given right in (null restrictions = full tree).
     *
     * @return array<int, array<string, mixed>>
     */
    private function getFilteredCategoryTree(Category $category, PermissionType $permissionType): array
    {
        return CategoryTreeRestrictionFilter::filter(
            $category->getCategoryTree(),
            $this->currentUser
                ->perm
                ->getScopeForRight($this->currentUser->getUserId(), $permissionType->value)
                ->categoryIdsInAnyLanguage(),
        );
    }

    /**
     * Renders the language <select> reduced to the languages the current
     * user may exercise the given right in (null restrictions = every
     * available language).
     */
    private function getFilteredLanguageOptions(string $selected, PermissionType $permissionType): string
    {
        $allowed = $this->currentUser
            ->perm
            ->getScopeForRight($this->currentUser->getUserId(), $permissionType->value)
            ->languagesInAnyCategory();

        $excludedLanguages = LanguageRestrictionFilter::excludedLanguages(
            LanguageHelper::getAvailableLanguages(),
            $allowed,
        );

        return LanguageHelper::renderSelectLanguage($selected, false, $excludedLanguages, 'lang');
    }

    /**
     * The stored publication window as the values of the two datetime-local inputs of the
     * editor; an open side of the window is an empty input.
     *
     * @param array<string, mixed> $faqData
     * @return array{publicationStart: string, publicationEnd: string}
     */
    private function getPublicationWindowInputs(array $faqData): array
    {
        $publicationWindow = PublicationWindow::fromStorage(
            (string) ($faqData['dateStart'] ?? ''),
            (string) ($faqData['dateEnd'] ?? ''),
        );

        return [
            'publicationStart' => $publicationWindow->start()?->format('Y-m-d\TH:i:s') ?? '',
            'publicationEnd' => $publicationWindow->end()?->format('Y-m-d\TH:i:s') ?? '',
        ];
    }

    /**
     * Maps the stored "allow comments" flag onto the contract of the FAQ editor template.
     *
     * The template renders the checkbox from the truthiness of faqData['comment'], which is
     * what add() and answer() provide ('checked' or null). The database stores the flag as
     * 'y' or 'n', and the string 'n' is truthy in Twig, so passing the raw record through
     * showed the checkbox as checked for every FAQ regardless of its stored value.
     *
     * @param array<string, mixed> $faqData
     * @return array<string, mixed>
     */
    private function normalizeCommentFlag(array $faqData): array
    {
        $faqData['comment'] = ($faqData['comment'] ?? null) === 'y' ? 'checked' : null;

        return $faqData;
    }
}
