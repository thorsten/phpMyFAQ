<?php

/**
 * The Administration Category Controller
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
 * @since     2024-12-04
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Administration\Category as AdminCategory;
use phpMyFAQ\Category;
use phpMyFAQ\Category\CategoryTreeRestrictionFilter;
use phpMyFAQ\Category\Image;
use phpMyFAQ\Category\Language\CategoryLanguageService;
use phpMyFAQ\Category\Order;
use phpMyFAQ\Category\Permission as CategoryPermission;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Entity\CategoryEntity;
use phpMyFAQ\Entity\SeoEntity;
use phpMyFAQ\Enums\AdminLogType;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Enums\SeoType;
use phpMyFAQ\Filter;
use phpMyFAQ\Helper\UserHelper;
use phpMyFAQ\Language\LanguageCodes;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\Security\Attribute\ChecksObject;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Security\ObjectAccess\CategoryAction;
use phpMyFAQ\Security\ObjectAccess\Placement;
use phpMyFAQ\Seo;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;
use Twig\Error\LoaderError;

final class CategoryController extends AbstractAdministrationController
{
    public function __construct(
        private readonly AdminCategory $adminCategory,
        private readonly Order $categoryOrder,
        private readonly CategoryPermission $categoryPermission,
        private readonly Image $categoryImage,
        private readonly Seo $seo,
        private readonly UserHelper $userHelper,
    ) {
        parent::__construct();
    }

    /**
     * @throws Exception
     * @throws LoaderError
     * @throws \Exception
     */
    #[Route(path: '/category', name: 'admin.category', methods: ['GET'])]
    #[IsGranted(PermissionType::CATEGORY_EDIT)]
    public function index(Request $request): Response
    {
        $currentUserId = $this->currentUser->getUserId();

        $category = new Category($this->configuration, [], withPermission: false);
        $category->buildCategoryTree();

        $categoryInfo = $category->getAllCategories();

        $allowedCategories = $this->currentUser
            ->perm
            ->getScopeForRight($currentUserId, PermissionType::CATEGORY_EDIT->value)
            ->categoryIdsInAnyLanguage();
        if ($allowedCategories !== null) {
            $categoryInfo = array_filter(
                $categoryInfo,
                static fn(int $categoryId): bool => in_array($categoryId, $allowedCategories, strict: true),
                ARRAY_FILTER_USE_KEY,
            );
        }

        $orderedCategories = $this->categoryOrder->getAllCategories();
        $categoryTree = $this->categoryOrder->getCategoryTree($orderedCategories);

        if (in_array($categoryTree, [[], null, false], strict: true)) {
            // Fallback if no category order is available
            $categoryTree = $category->buildAdminCategoryTree($categoryInfo);
        }

        $categoryTree = CategoryTreeRestrictionFilter::filterNested($categoryTree, $allowedCategories);

        // Per-category translation state for the badge + popover (same source as hierarchy())
        $categoryLanguageService = new CategoryLanguageService();
        $allLanguages = $categoryLanguageService->getLanguagesInUse($this->configuration);
        $allTranslations = $categoryLanguageService->getAllExistingTranslations($this->configuration);
        $categoryTranslations = [];
        foreach (array_keys($categoryInfo) as $categoryId) {
            $categoryTranslations[$categoryId] = $allTranslations[(int) $categoryId] ?? [];
        }

        return $this->render(file: '@admin/content/category.overview.twig', context: [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            'csrfTokenInput' => Token::getInstance($this->session)->getTokenInput(page: 'category'),
            'categoryTree' => $categoryTree,
            'categoryInfo' => $categoryInfo,
            'categoryTranslations' => $categoryTranslations,
            'allLanguages' => $allLanguages,
            'permissionAddCategory' => $this->currentUser->perm->hasPermission(
                $currentUserId,
                PermissionType::CATEGORY_ADD->value,
            ),
            'permissionDeleteCategory' => $this->currentUser->perm->hasPermission(
                $currentUserId,
                PermissionType::CATEGORY_DELETE->value,
            ),
            'permissionAddFaq' => $this->currentUser->perm->hasPermission(
                $currentUserId,
                PermissionType::FAQ_ADD->value,
            ),
        ]);
    }

    /**
     * @throws Exception
     * @throws LoaderError
     * @throws \Exception
     */
    #[Route(path: '/category/add', name: 'admin.category.add', methods: ['GET'])]
    #[IsGranted(PermissionType::CATEGORY_ADD)]
    public function add(Request $request): Response
    {
        [$currentAdminUser, $currentAdminGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

        $this->adminCategory->setUser($currentAdminUser);
        $this->adminCategory->setGroups($currentAdminGroups);
        $this->adminCategory->setLanguage($this->configuration->getLanguage()->getLanguage());
        $this->adminCategory->loadCategories();

        return $this->render(file: '@admin/content/category.add.twig', context: [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            ...$this->getBaseTemplateVars(),
            'csrfTokenInput' => Token::getInstance($this->session)->getTokenInput(page: 'save-category'),
            'faqLangCode' => $this->configuration->getLanguage()->getLanguage(),
            'parentId' => 0,
        ]);
    }

    /**
     * @throws Exception
     * @throws LoaderError
     * @throws \Exception
     */
    #[Route(path: '/category/add/{parentId}/{language}', name: 'admin.category.add.child', methods: ['GET'])]
    #[IsGranted(PermissionType::CATEGORY_ADD)]
    #[ChecksObject(CategoryAction::Create)]
    public function addChild(Request $request): Response
    {
        [$currentAdminUser, $currentAdminGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

        $this->adminCategory->setUser($currentAdminUser);
        $this->adminCategory->setGroups($currentAdminGroups);
        $this->adminCategory->setLanguage($this->configuration->getLanguage()->getLanguage());
        $this->adminCategory->loadCategories();

        $parentId = (int) Filter::filterVar($request->attributes->get(key: 'parentId'), FILTER_VALIDATE_INT);

        $this->denyUnlessGranted(CategoryAction::Create, Placement::inAnyLanguage([$parentId]));

        $templateVars = [];
        if ($this->currentUser->perm instanceof MediumPermission) {
            $templateVars = [
                'groupsOptions' => $this->currentUser->perm->getAllGroupsOptions([], $this->currentUser),
            ];
        }

        return $this->render(file: '@admin/content/category.add.twig', context: [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            ...$this->getBaseTemplateVars(),
            'faqLangCode' => $this->configuration->getLanguage()->getLanguage(),
            'parentId' => $parentId,
            'categoryNameLangCode' => LanguageCodes::get(
                (string) ($this->adminCategory->categoryName[$parentId]['lang'] ?? 'en'),
            ),
            'userAllowed' => $this->categoryPermission->get(CategoryPermission::USER, [$parentId])[0] ?? -1,
            'groupsAllowed' => $this->categoryPermission->get(CategoryPermission::GROUP, [$parentId]),
            'categoryName' => $this->adminCategory->categoryName[$parentId]['name'],
            'msgMainCategory' => Translation::get(key: 'msgMainCategory'),
            ...$templateVars,
        ]);
    }

    /**
     * @throws Exception
     * @throws LoaderError
     * @throws \Exception
     */
    #[Route(path: '/category/create', name: 'admin.category.create', methods: ['POST'])]
    #[IsGranted(PermissionType::CATEGORY_ADD)]
    #[ChecksObject(CategoryAction::Create)]
    public function create(Request $request): Response
    {
        $csrfToken = Filter::filterVar($request->request->get(key: 'pmf-csrf-token'), FILTER_SANITIZE_SPECIAL_CHARS);
        if (!Token::getInstance($this->session)->verifyToken(page: 'save-category', requestToken: $csrfToken)) {
            throw new Exception('Invalid CSRF token');
        }

        [$currentAdminUser, $currentAdminGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

        $categoryPermission = new CategoryPermission($this->configuration);
        $seo = $this->seo;

        $category = new Category($this->configuration, [], false);
        $category->setUser($currentAdminUser);
        $category->setGroups($currentAdminGroups);

        $parentId = (int) Filter::filterVar($request->request->get(key: 'parent_id'), FILTER_VALIDATE_INT);

        $categoryLang = Filter::filterVar($request->request->get(key: 'lang'), FILTER_SANITIZE_SPECIAL_CHARS, '');

        // A language-restricted CATEGORY_ADD right must not create a category in another
        // language, and the grant covering the parent has to be the one covering the language.
        $this->denyUnlessGranted(CategoryAction::Create, Placement::in([$parentId], $categoryLang));

        $categoryId = $this->configuration->getDb()->nextId(Database::getTablePrefix() . 'faqcategories', 'id');

        $uploadedFile = $request->files->get('image') ?? [];
        if ($uploadedFile instanceof UploadedFile) {
            $this->categoryImage->setUploadedFile($uploadedFile);
        }

        $hasUploadedImage = $uploadedFile instanceof UploadedFile;

        $categoryEntity = new CategoryEntity();
        $categoryEntity
            ->setParentId($parentId)
            ->setLang($categoryLang)
            ->setName(Filter::filterVar($request->request->get(key: 'name'), FILTER_SANITIZE_SPECIAL_CHARS, ''))
            ->setDescription(Filter::filterVar(
                $request->request->get(key: 'description'),
                FILTER_SANITIZE_SPECIAL_CHARS,
            ))
            ->setUserId(Filter::filterVar($request->request->get(key: 'user_id'), FILTER_VALIDATE_INT) ?? -1)
            ->setGroupId(Filter::filterVar($request->request->get(key: 'group_id'), FILTER_VALIDATE_INT) ?? -1)
            ->setActive((bool) Filter::filterVar($request->request->get(key: 'active'), FILTER_VALIDATE_INT))
            ->setImage($hasUploadedImage ? $this->categoryImage->getFileName($categoryId, $categoryLang) : '')
            ->setParentId($parentId)
            ->setShowHome((bool) Filter::filterVar($request->request->get(key: 'show_home'), FILTER_VALIDATE_INT));

        $permissions = [
            'restricted_user' => [],
            'restricted_groups' => [],
        ];
        $userPermissionMode = Filter::filterVar(
            $request->request->get(key: 'userpermission'),
            FILTER_SANITIZE_SPECIAL_CHARS,
        );
        if ('all' === $userPermissionMode) {
            $permissions['restricted_user'] = [-1];
        }

        if ('all' !== $userPermissionMode) {
            $restrictedUser = Filter::filterVar($request->request->get(key: 'restricted_users'), FILTER_VALIDATE_INT);
            $permissions['restricted_user'] = $restrictedUser === null ? [] : [$restrictedUser];
        }

        $groupPermissionMode = Filter::filterVar(
            $request->request->get(key: 'grouppermission'),
            FILTER_SANITIZE_SPECIAL_CHARS,
        );
        if ('all' === $groupPermissionMode) {
            $permissions['restricted_groups'] = [-1];
        }

        if ('all' !== $groupPermissionMode) {
            $restrictedGroups = $request->request->all(key: 'restricted_groups');
            $permissions['restricted_groups'] = array_values(array_filter(
                array_map(static fn($value): ?int => Filter::filterVar($value, FILTER_VALIDATE_INT), $restrictedGroups),
                static fn($value): bool => $value !== null,
            ));
        }

        $templateVars = [
            'msgHeaderCategoryMain' => Translation::get(key: 'msgHeaderCategoryOverview'),
        ];

        // A category with the same name, language and parent must not be created twice.
        if ($category->checkIfCategoryExists($categoryEntity) > 0) {
            return $this->render(file: '@admin/content/category.main.twig', context: [
                ...$this->getHeader($request),
                ...$this->getFooter(),
                ...$this->getBaseTemplateVars(),
                ...$templateVars,
                'isError' => true,
                'errorMessage' => Translation::get(key: 'ad_categ_existing'),
            ]);
        }

        $categoryId = $category->create($categoryEntity);

        if ($categoryId) {
            $categoryPermission->add(CategoryPermission::USER, [$categoryId], $permissions['restricted_user']);
            $categoryPermission->add(CategoryPermission::GROUP, [$categoryId], $permissions['restricted_groups']);

            if ($hasUploadedImage) {
                try {
                    $this->categoryImage->upload();
                } catch (Throwable $exception) {
                    $templateVars = [
                        ...$templateVars,
                        'isWarning' => true,
                        'warningMessage' => $exception->getMessage(),
                    ];
                }
            }

            // Category Order entry
            $this->categoryOrder->add($categoryId, $parentId);

            // SEO data
            $seoEntity = new SeoEntity();
            $seoEntity
                ->setSeoType(SeoType::CATEGORY)
                ->setReferenceId($categoryId)
                ->setReferenceLanguage($categoryLang)
                ->setTitle(Filter::filterVar(
                    $request->request->get(key: 'serpTitle'),
                    FILTER_SANITIZE_SPECIAL_CHARS,
                    '',
                ))
                ->setDescription(Filter::filterVar(
                    $request->request->get(key: 'serpDescription'),
                    FILTER_SANITIZE_SPECIAL_CHARS,
                    '',
                ));
            $seo->create($seoEntity);

            // Admin Log
            $this->adminLog->log($this->currentUser, AdminLogType::CATEGORY_ADD->value . ':' . $categoryId);

            $templateVars = [
                ...$templateVars,
                'isSuccess' => true,
                'successMessage' => Translation::get(key: 'ad_categ_added'),
            ];
        }

        if (!$categoryId) {
            $this->configuration->getLogger()->error('Failed to add category', [
                'sqlError' => $this->configuration->getDb()->error(),
            ]);

            $templateVars = [
                ...$templateVars,
                'isError' => true,
                'errorMessage' => Translation::get(key: 'ad_msg_mysqlerr'),
            ];
        }

        return $this->render(file: '@admin/content/category.main.twig', context: [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            ...$this->getBaseTemplateVars(),
            ...$templateVars,
        ]);
    }

    /**
     * @throws Exception
     * @throws LoaderError
     * @throws \Exception
     */
    #[Route(path: '/category/edit/{categoryId}', name: 'admin.category.edit', methods: ['GET'])]
    #[IsGranted(PermissionType::CATEGORY_EDIT)]
    #[ChecksObject(CategoryAction::Edit)]
    public function edit(Request $request): Response
    {
        [$currentAdminUser, $currentAdminGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

        $categoryId = (int) Filter::filterVar(
            $request->attributes->get(key: 'categoryId'),
            FILTER_VALIDATE_INT,
            default: 0,
        );

        $this->denyUnlessGranted(CategoryAction::Edit, Placement::inAnyLanguage([$categoryId]));

        $category = new Category($this->configuration, [], withPermission: false);
        $category
            ->setUser($currentAdminUser)
            ->setGroups($currentAdminGroups)
            ->setLanguage($this->configuration->getLanguage()->getLanguage());

        $categoryEntity = $category->getCategoryData($categoryId);

        $seoEntity = new SeoEntity();
        $seoEntity->setSeoType(SeoType::CATEGORY);
        $seoEntity->setReferenceId($categoryId);
        $seoEntity->setReferenceLanguage($categoryEntity->getLang());

        $seoData = $this->seo->get($seoEntity);

        $userPermission = $this->categoryPermission->get(CategoryPermission::USER, [$categoryId]);
        $allUsers = $userPermission[0] === -1;
        $restrictedUsers = !$allUsers;

        $groupPermission = $this->categoryPermission->get(CategoryPermission::GROUP, [$categoryId]);
        $allGroups = $groupPermission[0] === -1;
        $restrictedGroups = !$allGroups;

        $header =
            Translation::getString(key: 'ad_categ_edit_1')
            . ' "'
            . $categoryEntity->getName()
            . '" '
            . Translation::getString(key: 'ad_categ_edit_2');

        $allGroupsOptions = '';
        $restrictedGroupOptions = '';
        $permission = $this->currentUser->perm;
        if ($permission instanceof MediumPermission) {
            $allGroupsOptions = $permission->getAllGroupsOptions([$categoryEntity->getGroupId()], $this->currentUser);
            $restrictedGroupOptions = $permission->getAllGroupsOptions($groupPermission, $this->currentUser);
        }

        return $this->render(file: '@admin/content/category.edit.twig', context: [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            'header' => $header,
            'categoryId' => $categoryId,
            'categoryLanguage' => $categoryEntity->getLang(),
            'parentId' => $categoryEntity->getParentId(),
            'csrfInputToken' => Token::getInstance($this->session)->getTokenInput(page: 'update-category'),
            'categoryImage' => $categoryEntity->getImage(),
            'categoryName' => $categoryEntity->getName(),
            'categoryDescription' => $categoryEntity->getDescription(),
            'categoryActive' => 1 === (int) $categoryEntity->getActive() ? 'checked' : '',
            'categoryShowHome' => 1 === (int) $categoryEntity->getShowHome() ? 'checked' : '',
            'categoryImageReset' => Translation::get(key: 'msgCategoryImageReset'),
            'userSelection' => $this->userHelper->getAllUsersForTemplate($categoryEntity->getUserId()),
            'isMediumPermission' => $this->configuration->get(item: 'security.permLevel') !== 'basic',
            'allGroupsOptions' => $allGroupsOptions,
            'allGroups' => $allGroups ? 'checked' : '',
            'restrictedGroups' => $restrictedGroups ? 'checked' : '',
            'restrictedGroupsLabel' => Translation::get(key: 'ad_entry_restricted_groups'),
            'restrictedGroupsOptions' => $restrictedGroupOptions,
            'userPermissionLabel' => Translation::get(key: 'ad_entry_userpermission'),
            'allUsers' => $allUsers ? 'checked' : '',
            'restrictedUsers' => $restrictedUsers ? 'checked' : '',
            'restrictedUsersLabel' => Translation::get(key: 'ad_entry_restricted_users'),
            'serpTitle' => $seoData->getTitle(),
            'serpDescription' => $seoData->getDescription(),
            'buttonCancel' => Translation::get(key: 'ad_gen_cancel'),
            'buttonUpdate' => Translation::get(key: 'ad_gen_save'),
        ]);
    }

    /**
     * @throws Exception
     * @throws LoaderError
     * @throws \Exception
     */
    #[Route(path: '/category/hierarchy', name: 'admin.category.hierarchy', methods: ['GET'])]
    #[IsGranted(PermissionType::CATEGORY_EDIT)]
    public function hierarchy(Request $request): Response
    {
        [$currentAdminUser, $currentAdminGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

        $category = new Category($this->configuration, [], withPermission: false);
        $category->setUser($currentAdminUser);
        $category->setGroups($currentAdminGroups);

        $category->getMissingCategories();
        $category->buildCategoryTree();

        $currentLangCode = $this->configuration->getLanguage()->getLanguage();
        $currentLanguage = LanguageCodes::get($currentLangCode);

        // get languages in use for all categories via service
        $categoryLanguageService = new CategoryLanguageService();
        $languages = $categoryLanguageService->getLanguagesInUse($this->configuration); // [code => name]

        $categoryTree = CategoryTreeRestrictionFilter::filter(
            $category->getCategoryTree(),
            $this->currentUser
                ->perm
                ->getScopeForRight($this->currentUser->getUserId(), PermissionType::CATEGORY_EDIT->value)
                ->categoryIdsInAnyLanguage(),
        );

        $translations = [];
        foreach ($categoryTree as $cat) {
            $categoryTreeId = (int) ($cat['id'] ?? 0);
            // [code => name]
            $existing = $categoryLanguageService->getExistingTranslations($this->configuration, $categoryTreeId);
            $translations[$categoryTreeId] = array_keys($existing);
        }

        // Build language codes list: current first
        $languageCodes = [$currentLangCode];
        foreach (array_keys($languages) as $code) {
            if ($code === $currentLangCode) {
                continue;
            }

            $languageCodes[] = $code;
        }

        return $this->render(file: '@admin/content/category.hierarchy.twig', context: [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            'currentLanguage' => $currentLanguage,
            'allLangs' => $languages,
            'allLangCodes' => $languageCodes,
            'categoryTree' => $categoryTree,
            'basePath' => $request->getBasePath(),
            'faqlangcode' => $currentLangCode,
            'msgCategoryRemark_overview' => Translation::get(key: 'msgCategoryRemark_overview'),
            'categoryNameLabel' => Translation::get(key: 'categoryNameLabel'),
            'ad_categ_translate' => Translation::get(key: 'ad_categ_translate'),
            'ad_menu_categ_structure' => Translation::get(key: 'ad_menu_categ_structure'),
            'msgAddCategory' => Translation::get(key: 'msgAddCategory'),
            'msgHeaderCategoryOverview' => Translation::get(key: 'msgHeaderCategoryOverview'),
            'msgCategory' => Translation::get(key: 'msgCategory'),
            'translations' => $translations,
            'ad_categ_translated' => Translation::get(key: 'ad_categ_translated'),
        ]);
    }

    /**
     * @throws Exception
     * @throws LoaderError
     * @throws \Exception
     */
    #[Route(path: '/category/translate/{categoryId}', name: 'admin.category.translate', methods: ['GET'])]
    #[IsGranted(PermissionType::CATEGORY_EDIT)]
    #[ChecksObject(CategoryAction::Edit)]
    public function translate(Request $request): Response
    {
        [$currentAdminUser, $currentAdminGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

        $categoryPermission = new CategoryPermission($this->configuration);
        $userHelper = new UserHelper($this->currentUser);

        $category = new Category($this->configuration, [], withPermission: false);
        $category->setUser($currentAdminUser);
        $category->setGroups($currentAdminGroups);

        $categoryId = (int) Filter::filterVar($request->attributes->get(key: 'categoryId'), FILTER_VALIDATE_INT);

        $this->denyUnlessGranted(CategoryAction::Edit, Placement::inAnyLanguage([$categoryId]));

        $translateTo = Filter::filterVar($request->query->get(key: 'translateTo'), FILTER_SANITIZE_SPECIAL_CHARS);

        // Re-add permission arrays used in the template
        $userPermission = $this->categoryPermission->get(CategoryPermission::USER, [$categoryId]);
        $groupPermission = $this->categoryPermission->get(CategoryPermission::GROUP, [$categoryId]);

        // Prepare language selection data via service
        $categoryLanguageService = new CategoryLanguageService();
        $toTranslate = $categoryLanguageService->getLanguagesToTranslate($this->configuration, $categoryId);

        return $this->render(file: '@admin/content/category.translate.twig', context: [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            'categoryName' => $category->getCategoryName($categoryId),
            'ad_categ_trans_1' => Translation::get(key: 'ad_categ_trans_1'),
            'ad_categ_trans_2' => Translation::get(key: 'ad_categ_trans_2'),
            'categoryId' => $categoryId,
            'category' => $category->getCategoryName($categoryId),
            'permLevel' => $this->configuration->get(item: 'security.permLevel'),
            'groupPermission' => $groupPermission[0] ?? -1,
            'userPermission' => $userPermission[0] ?? -1,
            'csrfInputToken' => Token::getInstance($this->session)->getTokenInput(page: 'update-category'),
            'csrfTokenTranslate' => Token::getInstance($this->session)->getTokenString('translate'),
            'categoryNameLabel' => Translation::get(key: 'categoryNameLabel'),
            'ad_categ_lang' => Translation::get(key: 'ad_categ_lang'),
            'languagesToTranslate' => $toTranslate,
            'selectedLanguage' => $translateTo ?? '',
            'categoryDescriptionLabel' => Translation::get(key: 'categoryDescriptionLabel'),
            'categoryOwnerLabel' => Translation::get(key: 'categoryOwnerLabel'),
            'userSelection' => $userHelper->getAllUsersForTemplate($category->getOwner($categoryId)),
            'ad_categ_transalready' => Translation::get(key: 'ad_categ_transalready'),
            'langTranslated' => $category->getCategoryLanguagesTranslated($categoryId),
            'ad_categ_translatecateg' => Translation::get(key: 'ad_categ_translatecateg'),
        ]);
    }

    /**
     * @throws Exception
     * @throws LoaderError
     * @throws \Exception
     */
    #[Route(path: '/category/update', name: 'admin.category.update', methods: ['POST'])]
    #[IsGranted(PermissionType::CATEGORY_EDIT)]
    #[ChecksObject(CategoryAction::Edit)]
    public function update(Request $request): Response
    {
        $csrfToken = Filter::filterVar($request->request->get(key: 'pmf-csrf-token'), FILTER_SANITIZE_SPECIAL_CHARS);
        if (!Token::getInstance($this->session)->verifyToken(page: 'update-category', requestToken: $csrfToken)) {
            throw new Exception(message: 'Invalid CSRF token');
        }

        [$currentAdminUser, $currentAdminGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

        $categoryPermission = new CategoryPermission($this->configuration);

        $category = new Category($this->configuration, [], withPermission: false);
        $category->setUser($currentAdminUser);
        $category->setGroups($currentAdminGroups);

        $parentId = (int) Filter::filterVar($request->request->get(key: 'parent_id'), FILTER_VALIDATE_INT);
        $categoryId = (int) Filter::filterVar($request->request->get(key: 'id'), FILTER_VALIDATE_INT);

        $categoryLang = Filter::filterVar($request->request->get(key: 'catlang'), FILTER_SANITIZE_SPECIAL_CHARS, '');

        // The update writes the faqcategories row selected by id *and* lang, so the submitted
        // language decides which translation changes. Without this check an editor whose
        // CATEGORY_EDIT right is restricted to one language could edit any other translation.
        $this->denyUnlessGranted(CategoryAction::Edit, Placement::in([$categoryId], $categoryLang));

        $uploadedFile = $request->files->get(key: 'image') ?? [];
        if ($uploadedFile instanceof UploadedFile) {
            $this->categoryImage->setUploadedFile($uploadedFile);
        }

        // The request only says whether the image is kept ("existing_image" is filled) or reset
        // (it is empty). Its value is never stored: deleting the category unlinks the stored
        // file name, so a client-supplied one would let the user delete a file they do not own.
        $keepsImage = '' !== trim((string) $request->request->get(key: 'existing_image'));
        $hasUploadedImage = $uploadedFile instanceof UploadedFile;
        $image = match (true) {
            $hasUploadedImage => $this->categoryImage->getFileName($categoryId, $categoryLang),
            $keepsImage => $this->storedImage($categoryId, $categoryLang),
            default => '',
        };

        $categoryEntity = new CategoryEntity();
        $categoryEntity
            ->setId($categoryId)
            ->setLang($categoryLang)
            ->setParentId($parentId)
            ->setName(Filter::filterVar($request->request->get(key: 'name'), FILTER_SANITIZE_SPECIAL_CHARS, ''))
            ->setDescription(Filter::filterVar(
                $request->request->get(key: 'description'),
                FILTER_SANITIZE_SPECIAL_CHARS,
            ))
            ->setUserId((int) Filter::filterVar($request->request->get(key: 'user_id'), FILTER_VALIDATE_INT))
            ->setGroupId(Filter::filterVar($request->request->get(key: 'group_id'), FILTER_VALIDATE_INT) ?? -1)
            ->setActive((bool) Filter::filterVar($request->request->get(key: 'active'), FILTER_VALIDATE_INT))
            ->setImage($image)
            ->setShowHome((bool) Filter::filterVar($request->request->get(key: 'show_home'), FILTER_VALIDATE_INT));

        $permissions = [
            'restricted_user' => [],
            'restricted_groups' => [],
        ];
        $userPermissionMode = Filter::filterVar(
            $request->request->get(key: 'userpermission'),
            FILTER_SANITIZE_SPECIAL_CHARS,
        );
        if ('all' === $userPermissionMode) {
            $permissions['restricted_user'] = [-1];
        }

        if ('all' !== $userPermissionMode) {
            $restrictedUser = Filter::filterVar($request->request->get(key: 'restricted_users'), FILTER_VALIDATE_INT);
            $permissions['restricted_user'] = $restrictedUser === null ? [] : [$restrictedUser];
        }

        $groupPermissionMode = Filter::filterVar(
            $request->request->get(key: 'grouppermission'),
            FILTER_SANITIZE_SPECIAL_CHARS,
        );
        if ('all' === $groupPermissionMode) {
            $permissions['restricted_groups'] = [-1];
        }

        if ('all' !== $groupPermissionMode) {
            $restrictedGroups = $request->request->all(key: 'restricted_groups');
            $permissions['restricted_groups'] = array_values(array_filter(
                array_map(static fn($value): ?int => Filter::filterVar($value, FILTER_VALIDATE_INT), $restrictedGroups),
                static fn($value): bool => $value !== null,
            ));
        }

        $templateVars = [
            'msgHeaderCategoryMain' => Translation::get(key: 'msgHeaderCategoryOverview'),
        ];

        $needsTranslation = !$category->hasLanguage($categoryEntity->getId(), $categoryEntity->getLang());
        if ($needsTranslation) {
            $translated =
                $category->create($categoryEntity)
                && $categoryPermission->add(
                    CategoryPermission::USER,
                    [$categoryEntity->getId()],
                    $permissions['restricted_user'],
                )
                && $categoryPermission->add(
                    CategoryPermission::GROUP,
                    [$categoryEntity->getId()],
                    $permissions['restricted_groups'],
                );
            if ($translated) {
                // Add SERP-Title and Description to the translated category
                $seoEntity = new SeoEntity();
                $seoEntity
                    ->setSeoType(SeoType::CATEGORY)
                    ->setReferenceId($categoryEntity->getId())
                    ->setReferenceLanguage($categoryEntity->getLang())
                    ->setTitle(Filter::filterVar(
                        $request->request->get('serpTitle'),
                        FILTER_SANITIZE_SPECIAL_CHARS,
                        '',
                    ))
                    ->setDescription(Filter::filterVar(
                        $request->request->get('serpDescription'),
                        FILTER_SANITIZE_SPECIAL_CHARS,
                        '',
                    ));

                $existingSeoId = $this->seo->get($seoEntity)->getId();
                if ($existingSeoId === null) {
                    $this->seo->create($seoEntity);
                }

                if ($existingSeoId !== null) {
                    $this->seo->update($seoEntity);
                }

                $templateVars = [
                    ...$templateVars,
                    'isSuccess' => true,
                    'successMessage' => Translation::get(key: 'ad_categ_translated'),
                ];
            }

            if (!$translated) {
                $templateVars = [
                    ...$templateVars,
                    'isError' => true,
                    'errorMessage' => Translation::get(key: 'ad_msg_mysqlerr'),
                ];

                $this->configuration->getLogger()->error('Failed to translate category', [
                    'categoryId' => $categoryId,
                    'sqlError' => $this->configuration->getDb()->error(),
                ]);
            }
        }

        if (!$needsTranslation) {
            $updated = $category->update($categoryEntity);
            if ($updated) {
                $categoryPermission->delete(CategoryPermission::USER, [$categoryEntity->getId()]);
                $categoryPermission->delete(CategoryPermission::GROUP, [$categoryEntity->getId()]);
                $categoryPermission->add(
                    CategoryPermission::USER,
                    [$categoryEntity->getId()],
                    $permissions['restricted_user'],
                );
                $categoryPermission->add(
                    CategoryPermission::GROUP,
                    [$categoryEntity->getId()],
                    $permissions['restricted_groups'],
                );

                if ($hasUploadedImage) {
                    try {
                        $this->categoryImage->upload();
                    } catch (Throwable $exception) {
                        $templateVars = [
                            ...$templateVars,
                            'isWarning' => true,
                            'warningMessage' => $exception->getMessage(),
                        ];
                    }
                }

                // SEO data
                $seoEntity = new SeoEntity();
                $seoEntity
                    ->setSeoType(SeoType::CATEGORY)
                    ->setReferenceId($categoryId)
                    ->setReferenceLanguage($categoryLang)
                    ->setTitle(Filter::filterVar(
                        $request->request->get('serpTitle'),
                        FILTER_SANITIZE_SPECIAL_CHARS,
                        '',
                    ))
                    ->setDescription(Filter::filterVar(
                        $request->request->get('serpDescription'),
                        FILTER_SANITIZE_SPECIAL_CHARS,
                        '',
                    ));

                $existingSeoId = $this->seo->get($seoEntity)->getId();
                if ($existingSeoId === null) {
                    $this->seo->create($seoEntity);
                }

                if ($existingSeoId !== null) {
                    $this->seo->update($seoEntity);
                }

                // Admin Log
                $this->adminLog->log($this->currentUser, AdminLogType::CATEGORY_EDIT->value . ':' . $categoryId);

                $templateVars = [
                    ...$templateVars,
                    'isSuccess' => true,
                    'successMessage' => Translation::get(key: 'ad_categ_updated'),
                ];
            }

            if (!$updated) {
                $this->configuration->getLogger()->error('Failed to update category', [
                    'categoryId' => $categoryId,
                    'sqlError' => $this->configuration->getDb()->error(),
                ]);

                $templateVars = [
                    ...$templateVars,
                    'isError' => true,
                    'errorMessage' => Translation::get(key: 'ad_msg_mysqlerr'),
                ];
            }
        }

        return $this->render(file: '@admin/content/category.main.twig', context: [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            ...$this->getBaseTemplateVars(),
            ...$templateVars,
        ]);
    }

    /**
     * The image file name stored for one translation of a category, empty when there is none.
     */
    private function storedImage(int $categoryId, string $language): string
    {
        $category = new Category($this->configuration, [], withPermission: false);
        $category->setLanguage($language);

        return (string) $category->getCategoryData($categoryId)->getImage();
    }

    /**
     * @throws \Exception
     * @return array<string, mixed>
     */
    private function getBaseTemplateVars(): array
    {
        return [
            'csrfTokenInput' => Token::getInstance($this->session)->getTokenInput(page: 'save-category'),
            'userSelection' => $this->userHelper->getAllUsersForTemplate(),
            'permLevel' => $this->configuration->get(item: 'security.permLevel'),
            'msgAccessAllUsers' => Translation::get(key: 'msgAccessAllUsers'),
            'ad_entry_restricted_users' => Translation::get(key: 'ad_entry_restricted_users'),
            'ad_entry_userpermission' => Translation::get(key: 'ad_entry_userpermission'),
            'ad_categ_add' => Translation::get(key: 'ad_categ_add'),
            'ad_entry_restricted_groups' => Translation::get(key: 'ad_entry_restricted_groups'),
            'restricted_groups' => $this->currentUser->perm instanceof MediumPermission
                ? $this->currentUser->perm->getAllGroupsOptions([], $this->currentUser)
                : '',
            'buttonCancel' => Translation::get(key: 'ad_gen_cancel'),
        ];
    }
}
