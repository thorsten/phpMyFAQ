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

use phpMyFAQ\Administration\AdminMenuBuilder;
use phpMyFAQ\Attachment\AttachmentFactory;
use phpMyFAQ\Configuration\CustomCss;
use phpMyFAQ\Configuration\UrlSettings;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Core\Json;
use phpMyFAQ\Enums\AdminLogType;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Helper\LanguageHelper;
use phpMyFAQ\Helper\PermissionHelper;
use phpMyFAQ\Http\UrlSafetyValidator;
use phpMyFAQ\Language;
use phpMyFAQ\Queue\QueueSettings;
use phpMyFAQ\Queue\QueueStatus;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\System;
use phpMyFAQ\Template\ThemeManager;
use phpMyFAQ\Translation;
use phpMyFAQ\Twig\TemplateException;
use phpMyFAQ\Widget\AllowedOrigins;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Error\LoaderError;

final class ConfigurationTabController extends AbstractAdministrationApiController
{
    /**
     * URLs the server connects to: must be http(s) and must not point at
     * loopback, private or link-local addresses.
     */
    private const array OUTBOUND_URL_KEYS = ['translation.libreTranslateUrl', 'keycloak.baseUrl', 'oidc.discoveryUrl'];

    /**
     * URLs the browser is redirected to: must be http(s), may point anywhere
     * (usually at this installation).
     */
    private const array REDIRECT_URL_KEYS = [
        'keycloak.redirectUri',
        'keycloak.logoutRedirectUrl',
        'oidc.redirectUri',
        'oidc.logoutRedirectUrl',
    ];

    private const array REDIS_DSN_KEYS = ['session.redisDsn', 'storage.redisDsn', 'storage.cacheRedisDsn'];

    private const array HOSTNAME_LIST_KEYS = ['records.allowedMediaHosts'];

    /**
     * Written by the job queue itself: the web cron token is a secret that is rotated on the
     * background jobs page, the last-run values are runtime state. A crafted request must not set them.
     */
    private const array QUEUE_MANAGED_KEYS = ['queue.webCronToken', 'queue.lastRunAt', 'queue.lastRunBy'];

    private readonly UrlSafetyValidator $urlSafetyValidator;

    public function __construct(
        private readonly Language $language,
        private readonly System $faqSystem,
        private readonly ThemeManager $themeManager,
        private readonly QueueStatus $queueStatus,
        ?UrlSafetyValidator $urlSafetyValidator = null,
    ) {
        parent::__construct();
        $this->urlSafetyValidator = $urlSafetyValidator ?? new UrlSafetyValidator();
    }

    /**
     * @throws TemplateException
     * @throws Exception
     * @throws LoaderError
     * @throws \Exception
     */
    #[Route(path: 'configuration/list/{mode}', name: 'admin.api.configuration.list', methods: ['GET'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function list(Request $request): Response
    {
        $currentLanguage = $this->language->setLanguageByAcceptLanguage();

        try {
            Translation::create()
                ->setTranslationsDir(PMF_LANGUAGE_DIR)
                ->setDefaultLanguage(defaultLanguage: 'en')
                ->setCurrentLanguage($currentLanguage)
                ->setMultiByteLanguage();
        } catch (Exception $exception) {
            throw new BadRequestException($exception->getMessage());
        }

        $mode = (string) $request->attributes->get(key: 'mode');
        $configurationList = Translation::getConfigurationItems($mode);

        return $this->render(file: '@admin/configuration/tab-list.twig', context: [
            'mode' => $mode,
            'configurationList' => $configurationList,
            // Plugin settings are shown on the plugin settings page only, which is for super admins
            'configurationData' => array_filter(
                $this->configuration->getAll(),
                static fn(string $key): bool => !str_starts_with($key, 'plugin.'),
                ARRAY_FILTER_USE_KEY,
            ),
            'specialCases' => [
                'ldapSupport' => extension_loaded(extension: 'ldap'),
                'useSslForLogins' => Request::createFromGlobals()->isSecure(),
                'useSslOnly' => Request::createFromGlobals()->isSecure(),
                'ssoSupport' => Request::createFromGlobals()->server->get(key: 'REMOTE_USER'),
            ],
            'themeCsrfToken' => Token::getInstance($this->session)->getTokenString('theme-manager'),
            'activeTheme' => (string) $this->configuration->get('layout.templateSet'),
            'widgetSnippet' => sprintf(
                '<script async src="%sassets/public/widget.js"></script>',
                $this->configuration->getDefaultUrl(),
            ),
        ]);
    }

    /**
     * @throws \Exception
     */
    #[Route(path: 'configuration/themes/upload', name: 'admin.api.configuration.themes.upload', methods: ['POST'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function uploadTheme(Request $request): JsonResponse
    {
        if (!$this->hasValidThemeCsrfToken($request)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $file = $request->files->get('themeArchive');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            return $this->json(['error' => 'No valid ZIP file uploaded.'], Response::HTTP_BAD_REQUEST);
        }

        $themeName = trim((string) $request->request->get('themeName', ''));
        if ($themeName === '') {
            $themeName = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        }

        try {
            $uploadedFiles = $this->themeManager->uploadTheme($themeName, $file->getPathname());

            return $this->json([
                'success' => sprintf('Theme "%s" uploaded (%d files).', $themeName, $uploadedFiles),
            ], Response::HTTP_OK);
        } catch (\RuntimeException $runtimeException) {
            return $this->json(['error' => $runtimeException->getMessage()], Response::HTTP_BAD_REQUEST);
        }
    }

    /**
     * @throws \Exception
     */
    #[Route(path: 'configuration', name: 'admin.api.configuration.save', methods: ['POST'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function save(Request $request): JsonResponse
    {
        $csrfToken = (string) $request->request->get(key: 'pmf-csrf-token');
        $configurationData = $request->getPayload()->all(key: 'edit');
        $availableFieldsJson = (string) $request->request->get(key: 'availableFields');

        $oldConfigurationData = $this->configuration->getAll();

        if (!Token::getInstance($this->session)->verifyToken(page: 'configuration', requestToken: $csrfToken)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        // Parse the list of available fields from the form
        $availableFields = [];
        if ($availableFieldsJson !== '') {
            $decodedFields = Json::decodeAssoc($availableFieldsJson);
            if ($decodedFields !== null) {
                $availableFields = array_map(
                    static fn(mixed $fieldName): string => (string) $fieldName,
                    $decodedFields,
                );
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

        // storage.* points at the Redis server shared across a multisite setup. A tenant admin
        // must never repoint it, otherwise they could read or overwrite the master configuration.
        if (!$this->faqSystem->isMasterInstance()) {
            $isNotStorageKey = static fn(int|string $key): bool => !str_starts_with((string) $key, 'storage.');
            $configurationData = array_filter($configurationData, $isNotStorageKey, ARRAY_FILTER_USE_KEY);
            $availableFields = array_values(array_filter($availableFields, $isNotStorageKey));
        }

        $configurationData = array_diff_key($configurationData, array_flip(self::QUEUE_MANAGED_KEYS));
        $availableFields = array_values(array_diff($availableFields, self::QUEUE_MANAGED_KEYS));

        $invalidQueueKey = QueueSettings::findInvalidKey($configurationData);
        if ($invalidQueueKey !== null) {
            return $this->json([
                'error' => sprintf(Translation::getString(key: 'msgInvalidConfigurationValue'), $invalidQueueKey),
            ], Response::HTTP_BAD_REQUEST);
        }

        // Special checks
        if ($this->isTruthy($configurationData['main.enableMarkdownEditor'] ?? null)) {
            $configurationData['main.enableWysiwygEditor'] = 'false'; // Disable WYSIWYG editor if Markdown is enabled
        }

        if (array_key_exists('main.currentVersion', $configurationData)) {
            unset($configurationData['main.currentVersion']); // don't update the version number
        }

        if (array_key_exists('records.attachmentsPath', $configurationData)) {
            $realPath = realpath((string) $configurationData['records.attachmentsPath']);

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
                    search: (string) Request::createFromGlobals()->server->get(key: 'DOCUMENT_ROOT')
                    . DIRECTORY_SEPARATOR,
                    replace: '',
                    subject: $realPath,
                );
            }
        }

        // Only absolute http(s) URLs are allowed: the value is rendered into href attributes,
        // so authority-form "javascript://..." URLs must not be stored (CVE-2023-5320).
        if (
            array_key_exists('main.referenceURL', $configurationData)
            && !UrlSettings::isAllowedReferenceUrl((string) $configurationData['main.referenceURL'])
        ) {
            unset($configurationData['main.referenceURL']);
        }

        // The privacy URL is rendered into href attributes on public pages as well. It is optional,
        // so an empty value is allowed, anything else must be an absolute http(s) URL or a
        // reference to a custom page ("page:slug").
        if (
            array_key_exists('main.privacyURL', $configurationData)
            && (string) $configurationData['main.privacyURL'] !== ''
            && !str_starts_with((string) $configurationData['main.privacyURL'], 'page:')
            && !UrlSettings::isAllowedReferenceUrl((string) $configurationData['main.privacyURL'])
        ) {
            unset($configurationData['main.privacyURL']);
        }

        $invalidUrlKey = $this->findInvalidUrlValue($configurationData);
        if ($invalidUrlKey !== null) {
            return $this->json([
                'error' => sprintf(Translation::getString(key: 'msgInvalidConfigurationUrl'), $invalidUrlKey),
            ], Response::HTTP_BAD_REQUEST);
        }

        // The allow list of the widget decides which sites may embed it: a line that is not an
        // origin would silently allow nothing, so it is refused before anything is stored.
        if (array_key_exists('widget.allowedOrigins', $configurationData)) {
            $invalidOrigin = AllowedOrigins::firstInvalidLine(
                is_string($configurationData['widget.allowedOrigins'])
                    ? $configurationData['widget.allowedOrigins']
                    : '',
            );
            if ($invalidOrigin !== null) {
                return $this->json([
                    'error' => sprintf(Translation::getString(key: 'msgWidgetInvalidOrigin'), $invalidOrigin),
                ], Response::HTTP_BAD_REQUEST);
            }
        }

        foreach ($configurationData as $key => $value) {
            if (in_array($key, $checkboxKeys, strict: true)) {
                // Normalise submitted checkbox values: the form sends a hidden 'false' plus 'true'
                // when checked; legacy clients may send '1' or 'on'.
                $newConfigValues[$key] = $this->isTruthy($value) ? 'true' : 'false';
                continue;
            }

            $stringValue = is_scalar($value) || $value === null ? (string) $value : '';
            $newConfigValues[(string) $key] = $stringValue;
            // Escape some values
            if (in_array($key, $escapeValues, strict: true)) {
                $newConfigValues[$key] = Strings::htmlspecialchars($stringValue, ENT_QUOTES);
            }

            // Custom CSS is rendered verbatim into a <style> block via Twig's |raw filter, so a
            // payload must not reach the database in the first place. CustomCss is also applied on
            // read, which covers values stored before this check existed.
            if ($key === 'layout.customCss') {
                $newConfigValues[$key] = (string) new CustomCss($stringValue);
            }
        }

        // Fallback for clients that do not send the hidden 'false' value of a checkbox:
        // a checkbox rendered on the current form but missing from the payload was unchecked.
        // Non-checkbox fields keep their stored value.
        foreach ($availableFields as $fieldKey) {
            if (array_key_exists($fieldKey, $newConfigValues)) {
                continue;
            }

            $isCheckbox = $checkboxKeys === []
                ? $this->isTruthy($oldConfigurationData[$fieldKey] ?? null)
                : in_array($fieldKey, $checkboxKeys, strict: true);

            if ($isCheckbox) {
                $newConfigValues[$fieldKey] = 'false';
            }
        }

        // Keep all values that were not in the available fields (from other tabs);
        // runtime objects under core.* keys are never part of the form payload.
        foreach ($oldConfigurationData as $key => $value) {
            // The queue writes these itself; re-adding the snapshot would revert a run or a token
            // rotation that happened since it was taken. update() leaves keys it is not given alone.
            if (array_key_exists($key, $newConfigValues) || in_array($key, self::QUEUE_MANAGED_KEYS, strict: true)) {
                continue;
            }

            if (is_scalar($value) || $value === null) {
                $newConfigValues[$key] = $value === null ? null : (string) $value;
            }
        }

        // Replace "main.referenceUrl" in FAQs
        $oldReferenceUrl = (string) ($oldConfigurationData['main.referenceURL'] ?? '');
        $newReferenceUrl = $newConfigValues['main.referenceURL'] ?? '';
        if ($oldReferenceUrl !== $newReferenceUrl) {
            $this->configuration->replaceMainReferenceUrl($oldReferenceUrl, $newReferenceUrl);
        }

        $this->configuration->update($newConfigValues);

        // Long-running workers bootstrap only once: refresh the attachment
        // factory so new uploads honour the saved encryption settings.
        AttachmentFactory::initFromConfiguration($this->configuration);

        // Filter out non-scalar values from old config before comparison
        $oldConfigComparable = array_filter(
            $oldConfigurationData,
            static fn($value): bool => is_scalar($value) || $value === null,
        );

        $changedKeys = array_keys(array_diff_assoc($newConfigValues, $oldConfigComparable));

        // General configuration change log
        $this->adminLog->log($this->currentUser, AdminLogType::CONFIG_CHANGE->value . ':' . implode(',', $changedKeys));

        // Specific security-related configuration change logs
        $this->logSecurityConfigChanges($changedKeys, $oldConfigurationData, $newConfigValues);

        $warning = null;
        if ($this->configuration->get('mail.useQueue') && !$this->queueStatus->hasActiveRunner()) {
            $warning = Translation::get(key: 'msgQueueNoRunnerForMail');
        }

        return $this->json([
            'success' => Translation::get(key: 'ad_config_saved'),
            'warning' => $warning,
        ], Response::HTTP_OK);
    }

    /**
     * Log specific security-related configuration changes
     */
    /**
     * @param list<string> $changedKeys
     * @param array<array-key, mixed> $oldConfig
     * @param array<array-key, mixed> $newConfig
     */
    private function logSecurityConfigChanges(array $changedKeys, array $oldConfig, array $newConfig): void
    {
        // Maintenance mode changes
        if (in_array('main.maintenanceMode', $changedKeys, strict: true)) {
            if ($newConfig['main.maintenanceMode'] === 'false' && $oldConfig['main.maintenanceMode'] === 'true') {
                $this->adminLog->log($this->currentUser, AdminLogType::SYSTEM_MAINTENANCE_MODE_DISABLED->value);
            }

            if ($newConfig['main.maintenanceMode'] === 'true' && $oldConfig['main.maintenanceMode'] === 'false') {
                $this->adminLog->log($this->currentUser, AdminLogType::SYSTEM_MAINTENANCE_MODE_ENABLED->value);
            }
        }

        // Security configuration keys
        $securityKeys = [
            'security.permLevel',
            'security.enableLoginOnly',
            'security.enableRegistration',
            'security.useSslForLogins',
            'security.useSslOnly',
            'security.forcePasswordUpdate',
            'security.enableWebAuthnSupport',
            'security.bannedIPs',
            'security.loginWithEmailAddress',
            'security.enableSignInWithMicrosoft',
            'security.domainWhiteListForRegistrations',
        ];

        $securityChanges = array_intersect($changedKeys, $securityKeys);
        if ($securityChanges !== []) {
            $details = [];
            foreach ($securityChanges as $key) {
                $oldValue = $this->convertToString($oldConfig[$key] ?? null);
                $newValue = $this->convertToString($newConfig[$key] ?? null);
                $details[] = $key . ':' . $oldValue . '->' . $newValue;
            }
            $this->adminLog->log(
                $this->currentUser,
                AdminLogType::CONFIG_SECURITY_CHANGED->value . ':' . implode(';', $details),
            );
        }

        // LDAP configuration keys
        $ldapKeys = [
            'ldap.ldapSupport',
            'ldap.ldap_server',
            'ldap.ldap_port',
            'ldap.ldap_base',
            'ldap.ldap_groupSupport',
        ];

        $ldapChanges = array_intersect($changedKeys, $ldapKeys);
        if ($ldapChanges !== []) {
            $this->adminLog->log(
                $this->currentUser,
                AdminLogType::CONFIG_LDAP_CHANGED->value . ':' . implode(',', $ldapChanges),
            );
        }

        // SSO configuration keys
        $ssoKeys = [
            'security.ssoSupport',
            'security.ssoLogoutRedirect',
            'keycloak.enable',
            'keycloak.baseUrl',
            'keycloak.realm',
            'keycloak.clientId',
            'keycloak.clientSecret',
            'keycloak.redirectUri',
            'keycloak.scopes',
            'keycloak.autoProvision',
            'keycloak.groupAutoAssign',
            'keycloak.groupSyncOnLogin',
            'keycloak.groupMapping',
            'keycloak.logoutRedirectUrl',
            'oidc.enable',
            'oidc.providerName',
            'oidc.discoveryUrl',
            'oidc.clientId',
            'oidc.clientSecret',
            'oidc.redirectUri',
            'oidc.scopes',
            'oidc.autoProvision',
            'oidc.groupsClaim',
            'oidc.groupAutoAssign',
            'oidc.groupSyncOnLogin',
            'oidc.groupMapping',
            'oidc.logoutRedirectUrl',
        ];

        $ssoChanges = array_intersect($changedKeys, $ssoKeys);
        if ($ssoChanges !== []) {
            $this->adminLog->log(
                $this->currentUser,
                AdminLogType::CONFIG_SSO_CHANGED->value . ':' . implode(',', $ssoChanges),
            );
        }

        // Encryption configuration keys
        $encryptionKeys = [
            'security.encryptionType',
        ];

        $encryptionChanges = array_intersect($changedKeys, $encryptionKeys);
        if ($encryptionChanges !== []) {
            $this->adminLog->log(
                $this->currentUser,
                AdminLogType::CONFIG_ENCRYPTION_CHANGED->value . ':' . implode(',', $encryptionChanges),
            );
        }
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
    #[Route(path: 'configuration/translations', name: 'admin.api.configuration.translations', methods: ['GET'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function translations(): Response
    {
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
    #[Route(path: 'configuration/templates', name: 'admin.api.configuration.templates', methods: ['GET'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function templates(): Response
    {
        $response = new Response();
        $templates = $this->faqSystem->getAvailableTemplates();
        $htmlString = '';

        foreach ($templates as $template => $selected) {
            $selectedAttribute = $selected === true ? ' selected' : '';
            $htmlString .= sprintf('<option%s>%s</option>', $selectedAttribute, $template);
        }

        return $response->setContent($htmlString);
    }

    #[Route(
        path: 'configuration/faqs-sorting-key/{current}',
        name: 'admin.api.configuration.faqs-sorting-key',
        methods: ['GET'],
    )]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function faqsSortingKey(Request $request): Response
    {
        return new Response(AdminMenuBuilder::sortingKeyOptions((string) $request->attributes->get(key: 'current')));
    }

    #[Route(
        path: 'configuration/faqs-sorting-order/{current}',
        name: 'admin.api.configuration.faqs-sorting-order',
        methods: ['GET'],
    )]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function faqsSortingOrder(Request $request): Response
    {
        return new Response(AdminMenuBuilder::sortingOrderOptions((string) $request->attributes->get(key: 'current')));
    }

    #[Route(
        path: 'configuration/faqs-sorting-popular/{current}',
        name: 'admin.api.configuration.faqs-sorting-popular',
        methods: ['GET'],
    )]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function faqsSortingPopular(Request $request): Response
    {
        return new Response(AdminMenuBuilder::sortingPopularFaqsOptions((string) $request->attributes->get(
            key: 'current',
        )));
    }

    #[Route(path: 'configuration/perm-level/{current}', name: 'admin.api.configuration.permLevel', methods: ['GET'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function permLevel(Request $request): Response
    {
        return new Response(PermissionHelper::permOptions((string) $request->attributes->get(key: 'current')));
    }

    #[Route(
        path: 'configuration/release-environment/{current}',
        name: 'admin.api.configuration.release-environment',
        methods: ['GET'],
    )]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function releaseEnvironment(Request $request): Response
    {
        return new Response(AdminMenuBuilder::renderReleaseTypeOptions((string) $request->attributes->get(
            key: 'current',
        )));
    }

    #[Route(
        path: 'configuration/search-relevance/{current}',
        name: 'admin.api.configuration.search-relevance',
        methods: ['GET'],
    )]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function searchRelevance(Request $request): Response
    {
        return new Response(AdminMenuBuilder::searchRelevanceOptions((string) $request->attributes->get(
            key: 'current',
        )));
    }

    #[Route(
        path: 'configuration/seo-metatags/{current}',
        name: 'admin.api.configuration.seo-metatags',
        methods: ['GET'],
    )]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function seoMetaTags(Request $request): Response
    {
        return new Response(AdminMenuBuilder::renderMetaRobotsDropdown((string) $request->attributes->get(
            key: 'current',
        )));
    }

    #[Route(
        path: 'configuration/translation-provider/{current}',
        name: 'admin.api.configuration.translation-provider',
        methods: ['GET'],
    )]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function translationProvider(Request $request): Response
    {
        return new Response(AdminMenuBuilder::renderTranslationProviderOptions((string) $request->attributes->get(
            key: 'current',
        )));
    }

    #[Route(
        path: 'configuration/mail-provider/{current}',
        name: 'admin.api.configuration.mail-provider',
        methods: ['GET'],
    )]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function mailProvider(Request $request): Response
    {
        return new Response(AdminMenuBuilder::renderMailProviderOptions((string) $request->attributes->get(
            key: 'current',
        )));
    }

    #[Route(
        path: 'configuration/cache-adapter/{current}',
        name: 'admin.api.configuration.cache-adapter',
        methods: ['GET'],
    )]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function cacheAdapter(Request $request): Response
    {
        return new Response(AdminMenuBuilder::renderCacheAdapterOptions((string) $request->attributes->get(
            key: 'current',
        )));
    }

    #[Route(path: 'configuration/layout-mode/{current}', name: 'admin.api.configuration.layout-mode', methods: ['GET'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function layoutMode(Request $request): Response
    {
        return new Response(AdminMenuBuilder::renderLayoutModeOptions((string) $request->attributes->get(
            key: 'current',
        )));
    }

    #[Route(
        path: 'configuration/force-layout-mode/{current}',
        name: 'admin.api.configuration.force-layout-mode',
        methods: ['GET'],
    )]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function forceLayoutMode(Request $request): Response
    {
        return new Response(AdminMenuBuilder::renderForceLayoutModeOptions((string) $request->attributes->get(
            key: 'current',
        )));
    }

    /**
     * Converts a value to string safely, handling objects and null values
     */
    private function convertToString(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        if (is_object($value)) {
            return $value::class;
        }

        if (is_array($value)) {
            return 'array';
        }

        return 'unknown';
    }

    /**
     * Returns the first URL-typed configuration key whose submitted value is
     * not acceptable, or null when all of them are. Empty values are allowed
     * (they switch the respective feature off).
     *
     * @param array<array-key, mixed> $configurationData
     */
    private function findInvalidUrlValue(array $configurationData): ?string
    {
        $checks = [
            ...array_fill_keys(self::OUTBOUND_URL_KEYS, fn(
                string $url,
            ): bool => $this->urlSafetyValidator->isSafeOutboundHttpUrl($url, allowPrivateNetworks: true)),
            ...array_fill_keys(self::REDIRECT_URL_KEYS, $this->urlSafetyValidator->isHttpUrl(...)),
            ...array_fill_keys(self::REDIS_DSN_KEYS, $this->urlSafetyValidator->isRedisDsn(...)),
            ...array_fill_keys(self::HOSTNAME_LIST_KEYS, $this->urlSafetyValidator->isHostnameList(...)),
        ];

        foreach ($checks as $key => $isValid) {
            if (!array_key_exists($key, $configurationData)) {
                continue;
            }

            if (!is_scalar($configurationData[$key])) {
                return $key;
            }

            $value = trim((string) $configurationData[$key]);
            if ($value === '') {
                continue;
            }

            if (!$isValid($value)) {
                return $key;
            }
        }

        return null;
    }

    private function hasValidThemeCsrfToken(Request $request): bool
    {
        $csrfToken = (string) $request->request->get('theme-csrf-token', '');
        return Token::getInstance($this->session)->verifyToken('theme-manager', $csrfToken);
    }
}
