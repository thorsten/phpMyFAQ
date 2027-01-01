<?php

/**
 * The Page Administration Controller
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
 * @since     2026-01-15
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Core\Exception;
use phpMyFAQ\CustomPage;
use phpMyFAQ\Enums\PageType;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Filter;
use phpMyFAQ\Helper\LanguageHelper;
use phpMyFAQ\Pagination;
use phpMyFAQ\Pagination\UrlConfig;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Translation;
use phpMyFAQ\Twig\Extensions\FormatDateTwigExtension;
use phpMyFAQ\Twig\Extensions\IsoDateTwigExtension;
use phpMyFAQ\Twig\Extensions\LanguageCodeTwigExtension;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Error\LoaderError;
use Twig\Extension\AttributeExtension;

final class PageController extends AbstractAdministrationController
{
    /** The value format of an input of type datetime-local */
    private const string DATETIME_LOCAL_FORMAT = 'Y-m-d\TH:i';

    public function __construct(
        private readonly CustomPage $customPage,
    ) {
        parent::__construct();
    }

    /**
     * @throws Exception
     * @throws LoaderError
     * @throws \Exception
     */
    #[Route(path: '/pages', name: 'admin.pages', methods: ['GET'])]
    #[IsGranted(PermissionType::PAGE_ADD, PermissionType::PAGE_DELETE, PermissionType::PAGE_EDIT)]
    public function index(Request $request): Response
    {
        $customPage = $this->customPage;

        $itemsPerPage = 25;
        $page = Filter::filterVar($request->query->get('page'), FILTER_VALIDATE_INT, 1);
        $type = PageType::tryFrom($request->query->get('type', ''));

        // Get ALL pages across all languages
        $totalPages = $customPage->countAllLanguages(activeOnly: false, type: $type);

        $pagination = new Pagination(
            baseUrl: $request->getUri(),
            total: $totalPages,
            perPage: $itemsPerPage,
            urlConfig: new UrlConfig(pageParamName: 'page'),
        );

        $offset = ($page - 1) * $itemsPerPage;
        $pages = $customPage->getAllLanguagesPaginated(
            activeOnly: false,
            limit: $itemsPerPage,
            offset: $offset,
            sortField: 'id',
            sortOrder: 'DESC',
            type: $type,
        );

        $this->addExtension(new AttributeExtension(IsoDateTwigExtension::class));
        $this->addExtension(new AttributeExtension(FormatDateTwigExtension::class));
        $this->addExtension(new AttributeExtension(LanguageCodeTwigExtension::class));
        return $this->render('@admin/content/pages.twig', [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            ...$this->getBaseTemplateVars(),
            'pages' => $pages,
            'typeFilter' => $type->value ?? '',
            'pagination' => $pagination->render(),
        ]);
    }

    /**
     * @throws LoaderError
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: '/page/add', name: 'admin.page.add', methods: ['GET'])]
    #[IsGranted(PermissionType::PAGE_ADD)]
    public function add(Request $request): Response
    {
        $this->addExtension(new AttributeExtension(IsoDateTwigExtension::class));
        $this->addExtension(new AttributeExtension(FormatDateTwigExtension::class));
        return $this->render('@admin/content/page.add.twig', [
            'csrfTokenEditor' => Token::getInstance($this->session)->getTokenString('pmf-csrf-token'),
            ...$this->getHeader($request),
            ...$this->getFooter(),
            ...$this->getBaseTemplateVars(),
            'userEmail' => $this->currentUser->getUserData('email'),
            'userName' => $this->currentUser->getUserData('display_name'),
            'pageType' => PageType::Page->value,
        ]);
    }

    /**
     * @throws LoaderError
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: '/page/translate/{pageId}', name: 'admin.page.translate', methods: ['GET'])]
    #[IsGranted(PermissionType::PAGE_ADD)]
    public function translate(Request $request): Response
    {
        $pageId = (int) Filter::filterVar($request->attributes->get('pageId'), FILTER_VALIDATE_INT);

        $customPage = $this->customPage;
        $pageEntity = $customPage->getById($pageId);

        if ($pageEntity === null) {
            throw new Exception('Page not found');
        }

        // Get all existing languages for this page ID
        $existingLanguages = $customPage->getExistingLanguages($pageId);

        // Get available languages that don't have translations yet
        $allLanguages = LanguageHelper::getAvailableLanguages();
        $availableLanguages = array_diff_key($allLanguages, array_flip($existingLanguages));

        if ($availableLanguages === []) {
            // All languages already have translations - redirect back to list
            return new RedirectResponse('./pages');
        }

        $this->addExtension(new AttributeExtension(IsoDateTwigExtension::class));
        $this->addExtension(new AttributeExtension(FormatDateTwigExtension::class));
        $this->addExtension(new AttributeExtension(LanguageCodeTwigExtension::class));
        return $this->render('@admin/content/page.translate.twig', [
            'csrfTokenEditor' => Token::getInstance($this->session)->getTokenString('pmf-csrf-token'),
            ...$this->getHeader($request),
            ...$this->getFooter(),
            ...$this->getBaseTemplateVars(),
            'pageId' => $pageId,
            'originalTitle' => $pageEntity->getPageTitle(),
            'originalLanguage' => $pageEntity->getLanguage(),
            'originalSlug' => $pageEntity->getSlug(),
            'originalTypeLabel' => Translation::get(key: 'ad_page_type_' . $pageEntity->getPageType()->value),
            'existingLanguages' => $existingLanguages,
            'availableLanguages' => $availableLanguages,
            'userEmail' => $this->currentUser->getUserData('email'),
            'userName' => $this->currentUser->getUserData('display_name'),
            'csrfTokenTranslate' => Token::getInstance($this->session)->getTokenString('translate'),
        ]);
    }

    /**
     * @throws LoaderError
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: '/page/edit/{pageId}', name: 'admin.page.edit', methods: ['GET'])]
    #[IsGranted(PermissionType::PAGE_EDIT)]
    public function edit(Request $request): Response
    {
        $pageId = (int) Filter::filterVar($request->attributes->get('pageId'), FILTER_VALIDATE_INT);

        $customPage = $this->customPage;
        $pageEntity = $customPage->getById($pageId);

        if ($pageEntity === null) {
            throw new Exception('Page not found');
        }

        // Convert entity to array for template
        $pageData = [
            'id' => $pageEntity->getId(),
            'lang' => $pageEntity->getLanguage(),
            'page_title' => $pageEntity->getPageTitle(),
            'slug' => $pageEntity->getSlug(),
            'content' => $pageEntity->getContent(),
            'author_name' => $pageEntity->getAuthorName(),
            'author_email' => $pageEntity->getAuthorEmail(),
            'active' => $pageEntity->isActive() ? 'y' : 'n',
            'seo_title' => $pageEntity->getSeoTitle(),
            'seo_description' => $pageEntity->getSeoDescription(),
            'seo_robots' => $pageEntity->getSeoRobots(),
        ];

        $externalLink = $pageEntity->getExternalLink();

        $this->addExtension(new AttributeExtension(IsoDateTwigExtension::class));
        $this->addExtension(new AttributeExtension(FormatDateTwigExtension::class));
        return $this->render('@admin/content/page.edit.twig', [
            'csrfTokenEditor' => Token::getInstance($this->session)->getTokenString('pmf-csrf-token'),
            ...$this->getHeader($request),
            ...$this->getFooter(),
            ...$this->getBaseTemplateVars(),
            'pageData' => $pageData,
            'pageType' => $pageEntity->getPageType()->value,
            'published' => $pageEntity->getPublished()?->format(self::DATETIME_LOCAL_FORMAT) ?? '',
            'expires' => $pageEntity->getExpires()?->format(self::DATETIME_LOCAL_FORMAT) ?? '',
            'link' => $externalLink->url ?? '',
            'linkTitle' => $externalLink->title ?? '',
            'linkTarget' => $externalLink->target ?? 'self',
            'allowComments' => $pageEntity->allowsComments(),
            'pageDataContent' => htmlspecialchars($pageEntity->getContent(), ENT_QUOTES),
            'pageId' => $pageId,
            'availableLanguages' => LanguageHelper::getAvailableLanguages(),
        ]);
    }

    /**
     * @return array<string, mixed>
     * @throws \Exception
     */
    private function getBaseTemplateVars(): array
    {
        $user = $this->currentUser;
        $language = $this->configuration->getLanguage()->getLanguage();

        return [
            'permissionAddPage' => $user?->perm->hasPermission($user->getUserId(), PermissionType::PAGE_ADD),
            'permissionEditPage' => $user->perm->hasPermission($user->getUserId(), PermissionType::PAGE_EDIT),
            'permissionDeletePage' => $user->perm->hasPermission($user->getUserId(), PermissionType::PAGE_DELETE),
            'linkTargetLabels' => [
                'self' => Translation::get(key: 'ad_news_link_faq'),
                'blank' => Translation::get(key: 'ad_news_link_window'),
                'parent' => Translation::get(key: 'ad_news_link_parent'),
            ],
            'ad_page_type' => Translation::get(key: 'ad_page_type'),
            'ad_page_type_page' => Translation::get(key: 'ad_page_type_page'),
            'ad_page_type_news' => Translation::get(key: 'ad_page_type_news'),
            'ad_page_published' => Translation::get(key: 'ad_page_published'),
            'ad_page_expires' => Translation::get(key: 'ad_page_expires'),
            'ad_page_expires_help' => Translation::get(key: 'ad_page_expires_help'),
            'ad_page_link' => Translation::get(key: 'ad_page_link'),
            'ad_page_link_title' => Translation::get(key: 'ad_page_link_title'),
            'ad_page_link_target' => Translation::get(key: 'ad_page_link_target'),
            'ad_page_allow_comments' => Translation::get(key: 'ad_page_allow_comments'),
            'ad_page_filter_all' => Translation::get(key: 'ad_page_filter_all'),
            'defaultUrl' => $this->configuration->getDefaultUrl(),
            'enableWysiwyg' => $this->configuration->get(item: 'main.enableWysiwygEditor'),
            'ad_page_add' => Translation::get(key: 'ad_page_add'),
            'csrfToken_savePage' => Token::getInstance($this->session)->getTokenString('save-page'),
            'ad_page_author_name' => Translation::get(key: 'ad_page_author_name'),
            'ad_page_author_email' => Translation::get(key: 'ad_page_author_email'),
            'ad_page_set_active' => Translation::get(key: 'ad_page_set_active'),
            'selectLanguage' => LanguageHelper::renderSelectLanguage($language, false, [], 'lang'),
            'ad_menu_pages' => Translation::get(key: 'ad_menu_pages'),
            'ad_page_title' => Translation::get(key: 'ad_page_title'),
            'ad_page_slug' => Translation::get(key: 'ad_page_slug'),
            'ad_page_created' => Translation::get(key: 'ad_page_created'),
            'ad_page_updated' => Translation::get(key: 'ad_page_updated'),
            'ad_page_update' => Translation::get(key: 'ad_page_update'),
            'ad_page_delete' => Translation::get(key: 'ad_page_delete'),
            'ad_page_nodata' => Translation::get(key: 'ad_page_nodata'),
            'ad_page_edit' => Translation::get(key: 'ad_page_edit'),
            'ad_page_content' => Translation::get(key: 'ad_page_content'),
            'msgLanguage' => Translation::get(key: 'msgLanguage'),
            'ad_page_insertfail' => Translation::get(key: 'ad_page_insertfail'),
            'msgPages' => Translation::get(key: 'msgPages'),
            'msgCancel' => Translation::get(key: 'msgCancel'),
            'ad_page_del' => Translation::get(key: 'ad_page_del'),
            'ad_page_nodelete' => Translation::get(key: 'ad_page_nodelete'),
            'ad_page_yesdelete' => Translation::get(key: 'ad_page_yesdelete'),
            'ad_page_delsuc' => Translation::get(key: 'ad_page_delsuc'),
            'ad_page_updatesuc' => Translation::get(key: 'ad_page_updatesuc'),
            'msgDeletePage' => Translation::get(key: 'msgDeletePage'),
            'csrfToken_deletePage' => Token::getInstance($this->session)->getTokenString('delete-page'),
            'csrfToken_updatePage' => Token::getInstance($this->session)->getTokenString('update-page'),
            'ad_entry_active' => Translation::get(key: 'ad_entry_active'),
            'csrfToken_activatePage' => Token::getInstance($this->session)->getTokenString('activate-page'),
            'ad_page_tab_content' => Translation::get(key: 'ad_page_tab_content'),
            'ad_page_tab_seo' => Translation::get(key: 'ad_page_tab_seo'),
            'ad_page_tab_settings' => Translation::get(key: 'ad_page_tab_settings'),
            'ad_page_seo_title' => Translation::get(key: 'ad_page_seo_title'),
            'ad_page_seo_description' => Translation::get(key: 'ad_page_seo_description'),
            'ad_page_seo_robots' => Translation::get(key: 'ad_page_seo_robots'),
            'ad_page_slug_help' => Translation::get(key: 'ad_page_slug_help'),
            'ad_page_lang_cannot_change' => Translation::get(key: 'ad_page_lang_cannot_change'),
            'ad_page_add_translation' => Translation::get(key: 'ad_page_add_translation'),
            'ad_page_translate' => Translation::get(key: 'ad_page_translate'),
            'ad_page_original_language' => Translation::get(key: 'ad_page_original_language'),
            'ad_page_select_translation_language' => Translation::get(key: 'ad_page_select_translation_language'),
            'ad_page_existing_translations' => Translation::get(key: 'ad_page_existing_translations'),
            'ad_page_no_available_languages' => Translation::get(key: 'ad_page_no_available_languages'),
        ];
    }
}
