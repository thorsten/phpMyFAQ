<?php

/**
 * The Plugin Controller
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2025-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2025-01-18
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Core\Exception;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Plugin\IntegrityResult;
use phpMyFAQ\Plugin\IntegrityViolationKind;
use phpMyFAQ\Plugin\OfferedTransitions;
use phpMyFAQ\Plugin\PluginCatalogue;
use phpMyFAQ\Plugin\PluginCatalogueEntry;
use phpMyFAQ\Plugin\PluginIntegrity;
use phpMyFAQ\Plugin\PluginIntegrityCheck;
use phpMyFAQ\Plugin\PluginManager;
use phpMyFAQ\Plugin\PluginManifest;
use phpMyFAQ\Plugin\PluginRegistrations;
use phpMyFAQ\Plugin\PluginRegistryUnreadable;
use phpMyFAQ\Plugin\PluginRootPath;
use phpMyFAQ\Plugin\PluginSetting;
use phpMyFAQ\Plugin\PluginSettings;
use phpMyFAQ\Plugin\PluginStatus;
use phpMyFAQ\Plugin\PluginTransition;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Security\Attribute\IsGrantedAny;
use phpMyFAQ\Session\Token;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Error\LoaderError;

/**
 * Everything a plugin supplies (names, descriptions, authors, versions, reasons, violations) is
 * passed to the templates as text, which Twig escapes.
 */
final class PluginController extends AbstractAdministrationController
{
    public const string CSRF_PAGE = 'plugin-management';

    /** Violations of one kind shown per plugin; the rest are counted. */
    private const int SHOWN_VIOLATIONS = 10;

    /**
     * @param PluginIntegrityCheck $integrityCheck the full check of the lifecycle operations: the
     *                                             list is no per-request path
     */
    public function __construct(
        private readonly PluginCatalogue $pluginCatalogue,
        private readonly PluginManager $pluginManager,
        private readonly PluginSettings $pluginSettings,
        private readonly PluginIntegrityCheck $integrityCheck = new PluginIntegrity(),
        private readonly PluginRootPath $rootPath = new PluginRootPath(PMF_CONTENT_DIR . '/plugins'),
    ) {
        parent::__construct();
    }

    /**
     * @throws LoaderError
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: '/plugins', name: 'admin.configuration.plugins', methods: ['GET'])]
    #[IsGrantedAny(
        PermissionType::PLUGIN_INSTALL,
        PermissionType::PLUGIN_ACTIVATE,
        PermissionType::PLUGIN_UNINSTALL,
        PermissionType::PLUGIN_SETTINGS,
    )]
    public function index(Request $request): Response
    {
        // Loading first: a plugin that fails to load can be deactivated, which the catalogue then shows
        $skipped = $this->pluginManager->skipped();

        try {
            $entries = $this->pluginCatalogue->entries();
            $registryUnreadable = false;
        } catch (PluginRegistryUnreadable) {
            $entries = [];
            $registryUnreadable = true;
        }

        return $this->render('@admin/configuration/plugins.twig', [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            'plugins' => array_map(fn(PluginCatalogueEntry $entry): array => $this->row(
                $entry,
                $skipped[$entry->name] ?? '',
            ), $entries),
            // Deactivated by the update, by the load checks or by an administrator: the reason says which.
            'deactivatedPlugins' => array_values(array_map(
                fn(PluginCatalogueEntry $entry): array => [
                    'name' => $entry->name,
                    'reason' => $this->rootPath->shorten($entry->problem),
                ],
                array_filter(
                    $entries,
                    static fn(PluginCatalogueEntry $entry): bool => (
                        $entry->status === PluginStatus::Deactivated
                        && $entry->problem !== ''
                    ),
                ),
            )),
            'registryUnreadable' => $registryUnreadable,
            'csrfToken' => Token::getInstance($this->session)->getTokenString(self::CSRF_PAGE),
        ]);
    }

    /**
     * @throws LoaderError
     * @throws Exception
     * @throws \Exception
     */
    #[Route(
        path: '/plugin-settings/{plugin}',
        name: 'admin.configuration.plugins.settings',
        requirements: ['plugin' => '[A-Z][A-Za-z0-9]{1,63}'],
        methods: ['GET'],
    )]
    #[IsGranted(PermissionType::PLUGIN_SETTINGS)]
    public function settings(Request $request, string $plugin): Response
    {
        // Only a loaded, that is an active, plugin has registrations.
        $registrations = $this->pluginManager->registrations()[$plugin] ?? null;
        if (!$registrations instanceof PluginRegistrations) {
            throw new NotFoundHttpException(sprintf('The plugin "%s" is not active.', $plugin));
        }

        $slug = $registrations->manifest->slug();

        return $this->render('@admin/configuration/plugins.settings.twig', [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            'pluginName' => $registrations->manifest->name,
            'settings' => array_map(fn(PluginSetting $setting): array => [
                'key' => $setting->key,
                'labelKey' => $setting->labelKey,
                'type' => $setting->type->value,
                'value' => $this->pluginSettings->get($slug, $setting->key) ?? $setting->default,
            ], $registrations->settings),
            'csrfToken' => Token::getInstance($this->session)->getTokenString(self::CSRF_PAGE),
        ]);
    }

    /**
     * @param string $skipped why the plugin was not loaded in this request, or ''
     * @return array<string, mixed>
     */
    private function row(PluginCatalogueEntry $entry, string $skipped): array
    {
        $integrity = $entry->manifest instanceof PluginManifest
            ? $this->integrityCheck->verify($entry->manifest)
            : IntegrityResult::intact();

        return [
            'entry' => $entry,
            'problem' => $this->rootPath->shorten($entry->problem),
            'skipped' => $entry->status === PluginStatus::Active ? $this->rootPath->shorten($skipped) : '',
            'tampered' => $this->violations($integrity, IntegrityViolationKind::Tampered),
            'unavailable' => $this->violations($integrity, IntegrityViolationKind::Unavailable),
            // The page offers what the state of the plugin allows and the user holds the right for
            'transitions' => array_values(array_filter(
                OfferedTransitions::of($entry),
                fn(PluginTransition $transition): bool => $this->userMay($transition->permission()),
            )),
            'hasSettingsPage' =>
                OfferedTransitions::hasSettingsPage($entry) && $this->userMay(PermissionType::PLUGIN_SETTINGS),
        ];
    }

    /**
     * @return array{shown: list<string>, more: int}
     */
    private function violations(IntegrityResult $integrity, IntegrityViolationKind $kind): array
    {
        $violations = $integrity->violationsOf($kind);

        return [
            'shown' => array_map(
                $this->rootPath->shorten(...),
                array_slice($violations, offset: 0, length: self::SHOWN_VIOLATIONS),
            ),
            'more' => max(0, count($violations) - self::SHOWN_VIOLATIONS),
        ];
    }
}
