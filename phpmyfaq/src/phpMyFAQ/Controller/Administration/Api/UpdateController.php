<?php

/**
 * The Admin Update Controller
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
 * @since     2023-07-29
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use DateTime;
use DateTimeInterface;
use phpMyFAQ\Administration\RemoteApiClient;
use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Filter;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Setup\EnvironmentConfigurator;
use phpMyFAQ\Setup\Update;
use phpMyFAQ\Setup\Upgrade;
use phpMyFAQ\System;
use phpMyFAQ\Translation;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\RedirectionExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

final class UpdateController extends AbstractController
{
    private const string VERSION_NUMBER_PATTERN = '/^[0-9A-Za-z.\-]+$/';

    public function __construct(
        private readonly Upgrade $upgrade,
        private readonly RemoteApiClient $adminApi,
        private readonly Update $update,
        private readonly EnvironmentConfigurator $configurator,
        private readonly System $system,
    ) {
        parent::__construct();
    }

    /**
     * @throws Exception|\Exception
     */
    #[Route(path: 'health-check', name: 'admin.api.health-check', methods: ['GET'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function healthCheck(): JsonResponse
    {
        $dateTime = new DateTime();
        $dateLastChecked = $dateTime->format(DateTimeInterface::ATOM);

        if (!$this->upgrade->isMaintenanceEnabled()) {
            return $this->json([
                'warning' => Translation::get(key: 'msgNotInMaintenanceMode'),
                'dateLastChecked' => $dateLastChecked,
            ], Response::HTTP_CONFLICT);
        }

        try {
            $this->upgrade->checkFilesystem();
            return $this->json([
                'success' => Translation::get(key: 'healthCheckOkay'),
                'dateLastChecked' => $dateLastChecked,
            ], Response::HTTP_OK);
        } catch (Exception $exception) {
            return $this->json([
                'error' => $exception->getMessage(),
                'dateLastChecked' => $dateLastChecked,
            ], Response::HTTP_BAD_REQUEST);
        }
    }

    #[Route(path: 'versions', name: 'admin.api.versions', methods: ['GET'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function versions(): JsonResponse
    {
        try {
            $versions = HttpClient::create(['timeout' => 30])->request('GET', 'https://api.phpmyfaq.de/versions');
            return $this->json($versions->getContent(), Response::HTTP_OK);
        } catch (
            TransportExceptionInterface|ClientExceptionInterface|ServerExceptionInterface|RedirectionExceptionInterface $exception
        ) {
            return $this->json($exception->getMessage(), Response::HTTP_BAD_REQUEST);
        }
    }

    /**
     * @throws Exception|\Exception
     */
    #[Route(path: 'update-check', name: 'admin.api.update-check', methods: ['POST'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function updateCheck(): JsonResponse
    {
        $dateTime = new DateTime();
        $dateLastChecked = $dateTime->format(DateTimeInterface::ATOM);
        $branch = (string) $this->configuration->get(item: 'upgrade.releaseEnvironment');

        try {
            $versions = $this->adminApi->getVersions();
            $this->configuration->set('upgrade.dateLastChecked', $dateLastChecked);

            $installed = $versions['installed'];
            $available = $versions[$branch];

            if (version_compare($installed, $available, operator: '<')) {
                return $this->json([
                    'version' => $available,
                    'message' => Translation::getString(key: 'msgCurrentVersion') . $available,
                    'dateLastChecked' => $dateLastChecked,
                ], Response::HTTP_OK);
            }

            if ($branch !== 'nightly' && version_compare($installed, $available, operator: '>')) {
                return $this->json([
                    'version' => $available,
                    'message' => Translation::get(key: 'msgInstalledNewerThanAvailable'),
                    'dateLastChecked' => $dateLastChecked,
                ], Response::HTTP_CONFLICT);
            }

            return $this->json([
                'version' => $installed,
                'message' => Translation::get(key: 'versionIsUpToDate'),
                'dateLastChecked' => $dateLastChecked,
            ], Response::HTTP_OK);
        } catch (TransportExceptionInterface|DecodingExceptionInterface $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
    }

    /**
     * @throws TransportExceptionInterface
     * @throws ServerExceptionInterface
     * @throws RedirectionExceptionInterface
     * @throws ClientExceptionInterface
     * @throws \JsonException
     * @throws Exception|\Exception
     */
    #[Route(path: 'download-package/{versionNumber}', name: 'admin.api.download-package', methods: ['POST'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function downloadPackage(Request $request): JsonResponse
    {
        $this->ensureMasterInstance();

        if (!$this->isValidUpdatePackageToken($request)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $versionNumber = Filter::filterVar(
            $request->attributes->get('versionNumber'),
            FILTER_SANITIZE_SPECIAL_CHARS,
            '',
        );

        // The version becomes part of the download URL and the package file name
        if (preg_match(self::VERSION_NUMBER_PATTERN, $versionNumber) !== 1) {
            return $this->json([
                'error' => Translation::get(key: 'msgInvalidVersionNumber'),
            ], Response::HTTP_BAD_REQUEST);
        }

        // A nightly is always the build of the day; the version in the path does not name it.
        if (!$this->upgrade->isNightly() && version_compare($versionNumber, System::getVersion(), operator: '<')) {
            return $this->json([
                'error' => sprintf(
                    Translation::getString(key: 'msgDowngradeNotAllowed'),
                    $versionNumber,
                    System::getVersion(),
                ),
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $pathToPackage = $this->upgrade->downloadPackage($versionNumber);
        } catch (Exception $exception) {
            return $this->json(['error' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        $verified = $this->upgrade->isNightly()
            ? $this->upgrade->verifyNightlyPackage($pathToPackage)
            : $this->upgrade->verifyPackage($pathToPackage, $versionNumber);

        if (!$verified) {
            return $this->json([
                'error' => Translation::get(key: 'verificationFailure'),
            ], Response::HTTP_BAD_GATEWAY);
        }

        $this->configuration->set('upgrade.lastDownloadedPackage', urlencode($pathToPackage));

        return $this->json(['success' => Translation::get(key: 'downloadSuccessful')], Response::HTTP_OK);
    }

    #[Route(path: 'extract-package', name: 'admin.api.extract-package', methods: ['POST'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function extractPackage(Request $request): Response
    {
        $this->ensureMasterInstance();

        if (!$this->isValidUpdatePackageToken($request)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $pathToPackage = urldecode((string) $this->configuration->get(item: 'upgrade.lastDownloadedPackage'));

        return new StreamedResponse(function () use ($pathToPackage): void {
            $progressCallback = static function ($progress): void {
                echo (string) json_encode(['progress' => $progress]) . "\n";
                ob_flush();
                flush();
            };
            try {
                if ($this->upgrade->extractPackage($pathToPackage, $progressCallback)) {
                    echo json_encode(['message' => Translation::get(key: 'extractSuccessful')]);
                    return;
                }

                echo json_encode(['error' => Translation::get(key: 'extractFailure')]);
            } catch (Exception $exception) {
                echo json_encode([
                    'error' => Translation::getString(key: 'extractFailure') . ' ' . $exception->getMessage(),
                ]);
            }
        });
    }

    #[Route(path: 'create-temporary-backup', name: 'admin.api.create-temporary-backup', methods: ['POST'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function createTemporaryBackup(Request $request): Response
    {
        $this->ensureMasterInstance();

        if (!$this->isValidUpdatePackageToken($request)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $backupHash = bin2hex(random_bytes(16));

        return new StreamedResponse(function () use ($backupHash): void {
            $progressCallback = static function ($progress): void {
                echo (string) json_encode(['progress' => $progress]) . "\n";
                ob_flush();
                flush();
            };
            try {
                if ($this->upgrade->createTemporaryBackup($backupHash . '.zip', $progressCallback)) {
                    echo json_encode(['success' => 'Backup successful']);
                    return;
                }

                echo json_encode(['error' => 'Backup failed']);
            } catch (Exception $exception) {
                echo json_encode(['error' => 'Backup failed: ' . $exception->getMessage()]);
            }
        });
    }

    #[Route(path: 'install-package', name: 'admin.api.install-package', methods: ['POST'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function installPackage(Request $request): Response
    {
        $this->ensureMasterInstance();

        if (!$this->isValidUpdatePackageToken($request)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        return new StreamedResponse(function (): void {
            $progressCallback = static function ($progress): void {
                echo (string) json_encode(['progress' => $progress]) . "\n";
                ob_flush();
                flush();
            };
            try {
                if (
                    $this->upgrade->installPackage($progressCallback)
                    && $this->configurator->adjustRewriteBaseHtaccess()
                ) {
                    echo json_encode(['success' => 'Package successfully installed.']);
                    return;
                }

                echo json_encode(['error' => 'Install package failed']);
            } catch (Exception $exception) {
                echo json_encode(['error' => 'Install package failed: ' . $exception->getMessage()]);
            }
        });
    }

    #[Route(path: 'update-database', name: 'admin.api.update-database', methods: ['POST'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function updateDatabase(Request $request): JsonResponse
    {
        if (!$this->isValidUpdatePackageToken($request) && !$this->isLegacyUpdateDatabaseRequest($request)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $this->update->version = (string) $this->configuration->get('main.currentVersion');

        try {
            if ($this->update->applyUpdates()) {
                $this->configuration->set('main.maintenanceMode', 'false');
                return new JsonResponse([
                    'success' => 'Database successfully updated.',
                    ...$this->deactivatedPluginsNotice(),
                ], Response::HTTP_OK);
            }

            $this->configuration->set('main.maintenanceMode', 'false');
            return new JsonResponse(['error' => 'Update database failed.'], Response::HTTP_BAD_GATEWAY);
        } catch (Exception|\Exception $exception) {
            $this->configuration->set('main.maintenanceMode', 'false');
            return new JsonResponse([
                'error' => 'Update database failed: ' . $exception->getMessage(),
            ], Response::HTTP_BAD_GATEWAY);
        }
    }

    /**
     * @throws Exception|\Exception
     */
    #[Route(path: 'cleanup', name: 'admin.api.cleanup', methods: ['POST'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function cleanUp(Request $request): JsonResponse
    {
        $this->ensureMasterInstance();

        if (!$this->isValidUpdatePackageToken($request)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $this->upgrade->cleanUp();

        return $this->json(['message' => 'Cleanup successful.'], Response::HTTP_OK);
    }

    /**
     * The package steps replace the code in the document root, which every instance of a multisite
     * installation runs from: a tenant administrator holds every right inside its tenant but must
     * never choose the release the master and the other tenants run. A tenant brings its own tables
     * up to date with update-database after the master installed the package.
     *
     * @throws ForbiddenException
     */
    private function ensureMasterInstance(): void
    {
        if (!$this->system->isMasterInstance()) {
            throw new ForbiddenException(message: 'The online update is only available on the master instance.');
        }
    }

    /**
     * Verifies the CSRF token sent with the updater package actions.
     */
    private function isValidUpdatePackageToken(Request $request): bool
    {
        $csrfToken = (string) ($this->decodeJsonObject($request)->csrf ?? '');

        return Token::getInstance($this->session)->verifyToken('update-package', $csrfToken);
    }

    /**
     * The updater JavaScript of phpMyFAQ 4.1.8 and earlier calls update-database without a CSRF token.
     * As install-package already replaced the PHP files at that point, this request hits the current
     * controller while the old JavaScript is still running in the browser. Accept it only without a body,
     * during maintenance mode and when the browser proves a same-origin request. A JSON content type
     * forces a CORS preflight for cross-origin requests, so the request cannot be forged by another site.
     */
    private function isLegacyUpdateDatabaseRequest(Request $request): bool
    {
        if ($request->getContent() !== '' || $request->getContentTypeFormat() !== 'json') {
            return false;
        }

        if (!filter_var($this->configuration->get('main.maintenanceMode'), FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }

        $fetchSite = $request->headers->get('Sec-Fetch-Site');
        if ($fetchSite !== null) {
            return $fetchSite === 'same-origin';
        }

        return $request->headers->get('Origin') === $request->getSchemeAndHttpHost();
    }

    /**
     * The plugins the update deactivated because they do not support the new version. Their
     * names come from faqplugins; the page that shows the warning shows it as text.
     *
     * @return array{deactivatedPlugins?: list<string>, warning?: string}
     */
    private function deactivatedPluginsNotice(): array
    {
        $deactivatedPlugins = $this->update->getDeactivatedPlugins();
        if ($deactivatedPlugins === []) {
            return [];
        }

        return [
            'deactivatedPlugins' => $deactivatedPlugins,
            'warning' => sprintf(
                Translation::getString(key: 'msgPluginsDeactivatedByUpdate'),
                implode(', ', $deactivatedPlugins),
            ),
        ];
    }
}
