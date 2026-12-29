<?php

/**
 * The Admin Configuration Tab Controller
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2023-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2023-10-30
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Administration\Helper;
use phpMyFAQ\Attachment\AttachmentFactory;
use phpMyFAQ\Configuration\UrlSettings;
use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Helper\LanguageHelper;
use phpMyFAQ\Helper\PermissionHelper;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\Translation;
use phpMyFAQ\Twig\TemplateException;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Twig\Error\LoaderError;

final class ConfigurationTabController extends AbstractController
{
    /**
     * @throws TemplateException
     * @throws Exception
     * @throws LoaderError
     * @throws \Exception
     */
    #[Route(path: 'admin/api/configuration/list/{mode}')]
    public function list(Request $request): Response
    {
        $this->userHasPermission(PermissionType::CONFIGURATION_EDIT);

        $language = $this->container->get(id: 'phpmyfaq.language');
        $currentLanguage = $language->setLanguageByAcceptLanguage();

        try {
            Translation::create()
                ->setTranslationsDir(PMF_LANGUAGE_DIR)
                ->setDefaultLanguage(defaultLanguage: 'en')
                ->setCurrentLanguage($currentLanguage)
                ->setMultiByteLanguage();
        } catch (Exception $exception) {
            throw new BadRequestException($exception->getMessage());
        }

        $mode = $request->attributes->get(key: 'mode');
        $configurationList = Translation::getConfigurationItems($mode);

        return $this->render(file: '@admin/configuration/tab-list.twig', context: [
            'mode' => $mode,
            'configurationList' => $configurationList,
            'configurationData' => $this->configuration->getAll(),
            'specialCases' => [
                'ldapSupport' => extension_loaded(extension: 'ldap'),
                'useSslForLogins' => Request::createFromGlobals()->isSecure(),
                'useSslOnly' => Request::createFromGlobals()->isSecure(),
                'ssoSupport' => Request::createFromGlobals()->server->get(key: 'REMOTE_USER'),
                'buttonTes',
            ],
        ]);
    }

    /**
     * @throws \Exception
     */
    #[Route(path: 'admin/api/configuration')]
    public function save(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::CONFIGURATION_EDIT);

        $csrfToken = $request->request->get(key: 'pmf-csrf-token');
        $configurationData = $request->getPayload()->all(key: 'edit');
        $availableFieldsJson = $request->request->get(key: 'availableFields');

        $oldConfigurationData = $this->configuration->getAll();

        if (!Token::getInstance($this->container->get(id: 'session'))->verifyToken(
            page: 'configuration',
            requestToken: $csrfToken,
        )) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        // Parse the list of available fields from the form
        $availableFields = [];
        if ($availableFieldsJson) {
            $availableFields = json_decode($availableFieldsJson, true);
            if (!is_array($availableFields)) {
                $availableFields = [];
            }
        }

        // Set the new values
        $newConfigValues = [];
        $escapeValues = [
            'main.contactInformation',
            'main.customPdfHeader',
            'main.customPdfFooter',
            'main.titleFAQ',
        ];

        // Checkbox items are always persisted as the strings 'true' or 'false'. The list of
        // checkbox keys comes from the configuration schema so that unchecked boxes can be
        // reset without relying on the client-side "availableFields" list.
        $checkboxKeys = $this->getCheckboxKeys();

        // Special checks
        if ($this->isTruthy($configurationData['main.enableMarkdownEditor'] ?? null)) {
            $configurationData['main.enableWysiwygEditor'] = 'false'; // Disable WYSIWYG editor if Markdown is enabled
        }

        if (isset($configurationData['main.currentVersion'])) {
            unset($configurationData['main.currentVersion']); // don't update the version number
        }

        if (isset($configurationData['records.attachmentsPath'])) {
            $realPath = realpath($configurationData['records.attachmentsPath']);

            // Uploaded attachments must never be stored in the directory the updater
            // trusts for downloaded packages, otherwise an uploaded ZIP could be
            // extracted and installed as an update (RCE).
            $realUpgradePath = realpath(PMF_CONTENT_DIR . '/upgrades');
            if (
                false !== $realPath
                && false !== $realUpgradePath
                && (
                    $realPath === $realUpgradePath
                    || str_starts_with($realPath, $realUpgradePath . DIRECTORY_SEPARATOR)
                )
            ) {
                $realPath = false;
            }

            if (false === $realPath) {
                unset($configurationData['records.attachmentsPath']);
            }

            if (false !== $realPath) {
                $configurationData['records.attachmentsPath'] = str_replace(
                    search: Request::createFromGlobals()->server->get(key: 'DOCUMENT_ROOT') . DIRECTORY_SEPARATOR,
                    replace: '',
                    subject: $realPath,
                );
            }
        }

        // Only absolute http(s) URLs are allowed: the value is rendered into href attributes,
        // so authority-form "javascript://..." URLs must not be stored (CVE-2023-5320).
        if (
            isset($configurationData['main.referenceURL'])
            && !UrlSettings::isAllowedReferenceUrl((string) $configurationData['main.referenceURL'])
        ) {
            unset($configurationData['main.referenceURL']);
        }

        // The privacy URL is rendered into href attributes on public pages as well. It is optional,
        // so an empty value is allowed, anything else must be an absolute http(s) URL.
        if (
            isset($configurationData['main.privacyURL'])
            && (string) $configurationData['main.privacyURL'] !== ''
            && !UrlSettings::isAllowedReferenceUrl((string) $configurationData['main.privacyURL'])
        ) {
            unset($configurationData['main.privacyURL']);
        }

        foreach ($configurationData as $key => $value) {
            if (in_array($key, $checkboxKeys, strict: true)) {
                // Normalise submitted checkbox values: the form sends a hidden 'false' plus 'true'
                // when checked; legacy clients may send '1' or 'on'.
                $newConfigValues[$key] = $this->isTruthy($value) ? 'true' : 'false';
                continue;
            }

            $newConfigValues[$key] = (string) $value;
            // Escape some values
            if (isset($escapeValues[$key])) {
                $newConfigValues[$key] = Strings::htmlspecialchars($value, ENT_QUOTES);
            }

            // Custom CSS is rendered verbatim into a <style> block via Twig's |raw filter.
            // Strip HTML tags so a "</style><script>...</script>" payload cannot be stored and
            // break out of the style element as executable script (stored XSS).
            if ($key === 'layout.customCss') {
                $newConfigValues[$key] = strip_tags((string) $value);
            }
        }

        // Fallback for clients that do not send the hidden 'false' value of a checkbox:
        // a checkbox rendered on the current form but missing from the payload was unchecked.
        // Non-checkbox fields keep their stored value.
        foreach ($availableFields as $fieldKey) {
            if (!is_string($fieldKey) || array_key_exists($fieldKey, $newConfigValues)) {
                continue;
            }

            $isCheckbox = $checkboxKeys === []
                ? $this->isTruthy($oldConfigurationData[$fieldKey] ?? null)
                : in_array($fieldKey, $checkboxKeys, strict: true);

            if ($isCheckbox) {
                $newConfigValues[$fieldKey] = 'false';
            }
        }

        // Keep all values that were not in the available fields (from other tabs)
        foreach ($oldConfigurationData as $key => $value) {
            if (array_key_exists($key, $newConfigValues)) {
                continue;
            }

            $newConfigValues[$key] = $value;
        }

        // Replace main.referenceUrl in FAQs
        if ($oldConfigurationData['main.referenceURL'] !== $newConfigValues['main.referenceURL']) {
            $this->configuration->replaceMainReferenceUrl(
                $oldConfigurationData['main.referenceURL'],
                $newConfigValues['main.referenceURL'],
            );
        }

        $this->configuration->update($newConfigValues);

        // Long-running workers bootstrap only once: refresh the attachment
        // factory so new uploads honour the saved encryption settings.
        AttachmentFactory::initFromConfiguration($this->configuration);

        return $this->json(['success' => Translation::get(key: 'ad_config_saved')], Response::HTTP_OK);
    }

    /**
     * Returns all configuration keys rendered as a checkbox in the admin configuration.
     *
     * @return string[]
     */
    private function getCheckboxKeys(): array
    {
        try {
            $items = Translation::getConfigurationItems();
        } catch (\Throwable) {
            return [];
        }

        return array_keys(array_filter(
            $items,
            static fn(array $item): bool => ($item['element'] ?? '') === 'checkbox',
        ));
    }

    /**
     * Normalises a submitted or stored boolean-like configuration value.
     * Accepts 'true', '1', 'on', 'yes' (case-insensitive) as well as real booleans and integers.
     */
    private function isTruthy(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value !== 0;
        }

        if (!is_string($value)) {
            return false;
        }

        return in_array(strtolower(trim($value)), ['true', '1', 'on', 'yes'], strict: true);
    }

    /**
     * @throws \Exception
     */
    #[Route(
        path: 'admin/api/configuration/translations',
        name: 'admin.api.configuration.translations',
        methods: ['GET'],
    )]
    public function translations(): Response
    {
        $this->userHasPermission(PermissionType::CONFIGURATION_EDIT);

        $response = new Response();

        $languages = LanguageHelper::getAvailableLanguages();
        if ($languages !== []) {
            return $response->setContent(LanguageHelper::renderLanguageOptions(
                str_replace(
                    ['language_', '.php'],
                    replace: '',
                    subject: (string) $this->configuration->get(item: 'main.language'),
                ),
                onlyThisLang: false,
                fileLanguageValue: true,
            ));
        }

        return $response->setContent(content: '<option value="language_en.php">English</option>');
    }

    /**
     * @throws \Exception
     */
    #[Route(path: 'admin/api/configuration/templates', name: 'admin.api.configuration.templates', methods: ['GET'])]
    public function templates(): Response
    {
        $this->userHasPermission(PermissionType::CONFIGURATION_EDIT);

        $response = new Response();
        $faqSystem = $this->container->get(id: 'phpmyfaq.system');
        $templates = $faqSystem->getAvailableTemplates();
        $htmlString = '';

        foreach ($templates as $template => $selected) {
            $selectedAttribute = $selected === true ? ' selected' : '';
            $htmlString .= "<option{$selectedAttribute}>{$template}</option>";
        }

        return $response->setContent($htmlString);
    }

    #[Route(
        path: 'admin/api/configuration/faqs-sorting-key',
        name: 'admin.api.configuration.faqs-sorting-key',
        methods: ['GET'],
    )]
    public function faqsSortingKey(Request $request): Response
    {
        $this->userHasPermission(PermissionType::CONFIGURATION_EDIT);

        return new Response(Helper::sortingKeyOptions($request->attributes->get(key: 'current')));
    }

    #[Route(
        path: 'admin/api/configuration/faqs-sorting-order',
        name: 'admin.api.configuration.faqs-sorting-order',
        methods: ['GET'],
    )]
    public function faqsSortingOrder(Request $request): Response
    {
        $this->userHasPermission(PermissionType::CONFIGURATION_EDIT);

        return new Response(Helper::sortingOrderOptions($request->attributes->get(key: 'current')));
    }

    #[Route(
        path: 'admin/api/configuration/faqs-sorting-popular',
        name: 'admin.api.configuration.faqs-sorting-popular',
        methods: ['GET'],
    )]
    public function faqsSortingPopular(Request $request): Response
    {
        $this->userHasPermission(PermissionType::CONFIGURATION_EDIT);

        return new Response(Helper::sortingPopularFaqsOptions($request->attributes->get(key: 'current')));
    }

    #[Route(path: 'admin/api/configuration/perm-level', name: 'admin.api.configuration.perm-level', methods: ['GET'])]
    public function permLevel(Request $request): Response
    {
        $this->userHasPermission(PermissionType::CONFIGURATION_EDIT);

        return new Response(PermissionHelper::permOptions($request->attributes->get(key: 'current')));
    }

    #[Route(
        path: 'admin/api/configuration/release-environment',
        name: 'admin.api.configuration.release-environment',
        methods: ['GET'],
    )]
    public function releaseEnvironment(Request $request): Response
    {
        $this->userHasPermission(PermissionType::CONFIGURATION_EDIT);

        return new Response(Helper::renderReleaseTypeOptions($request->attributes->get(key: 'current')));
    }

    #[Route(
        path: 'admin/api/configuration/search-relevance',
        name: 'admin.api.configuration.search-relevance',
        methods: ['GET'],
    )]
    public function searchRelevance(Request $request): Response
    {
        $this->userHasPermission(PermissionType::CONFIGURATION_EDIT);

        return new Response(Helper::searchRelevanceOptions($request->attributes->get(key: 'current')));
    }

    #[Route(
        path: 'admin/api/configuration/seo-metatags',
        name: 'admin.api.configuration.seo-metatags',
        methods: ['GET'],
    )]
    public function seoMetaTags(Request $request): Response
    {
        $this->userHasPermission(PermissionType::CONFIGURATION_EDIT);

        return new Response(Helper::renderMetaRobotsDropdown($request->attributes->get(key: 'current')));
    }
}
