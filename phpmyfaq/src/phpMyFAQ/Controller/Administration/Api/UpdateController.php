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
use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Filter;
use phpMyFAQ\Instance\ImageDirectoryResolver;
use phpMyFAQ\Session\Token;
use phpMyFAQ\System;
use phpMyFAQ\Translation;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\RedirectionExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

final class UpdateController extends AbstractController
{
    /**
     * @throws Exception|\Exception
     */
    #[Route(path: 'admin/api/health-check')]
    public function healthCheck(): JsonResponse
    {
        $this->userHasPermission(PermissionType::CONFIGURATION_EDIT);

        $dateTime = new DateTime();
        $dateLastChecked = $dateTime->format(DateTimeInterface::ATOM);
        $upgrade = $this->container->get(id: 'phpmyfaq.setup.upgrade');

        if (!$upgrade->isMaintenanceEnabled()) {
            return $this->json([
                'warning' => Translation::get(key: 'msgNotInMaintenanceMode'),
                'dateLastChecked' => $dateLastChecked,
            ], Response::HTTP_CONFLICT);
        }

        try {
            $upgrade->checkFilesystem();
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

    #[Route(path: 'admin/api/versions')]
    public function versions(): JsonResponse
    {
        $this->userHasPermission(PermissionType::CONFIGURATION_EDIT);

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
    #[Route(path: 'admin/api/update-check')]
    public function updateCheck(): JsonResponse
    {
        $this->userHasPermission(PermissionType::CONFIGURATION_EDIT);

        $dateTime = new DateTime();
        $dateLastChecked = $dateTime->format(DateTimeInterface::ATOM);
        $branch = $this->configuration->get(item: 'upgrade.releaseEnvironment');

        try {
            $versions = $this->container->get(id: 'phpmyfaq.admin.api')->getVersions();
            $this->configuration->set('upgrade.dateLastChecked', $dateLastChecked);

            $installed = $versions['installed'];
            $available = $versions[$branch];

            if (version_compare($installed, $available, operator: '<')) {
                return $this->json([
                    'version' => $available,
                    'message' => Translation::get(key: 'msgCurrentVersion') . $available,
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
    #[Route(path: 'admin/api/download-package')]
    public function downloadPackage(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::CONFIGURATION_EDIT);
        $this->ensureMasterInstance();

        if (!$this->isValidUpdatePackageToken($request)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $versionNumber = Filter::filterVar($request->attributes->get('versionNumber'), FILTER_SANITIZE_SPECIAL_CHARS);

        $upgrade = $this->container->get(id: 'phpmyfaq.setup.upgrade');
        try {
            $pathToPackage = $upgrade->downloadPackage($versionNumber);
        } catch (Exception $exception) {
            return $this->json(['error' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        if ($pathToPackage === false) {
            return $this->json(['error' => Translation::get(key: 'downloadFailure')], Response::HTTP_BAD_GATEWAY);
        }

        if (!$upgrade->isNightly()) {
            $result = $upgrade->verifyPackage($pathToPackage, $versionNumber);
            if ($result === false) {
                return $this->json([
                    'error' => Translation::get(key: 'verificationFailure'),
                ], Response::HTTP_BAD_GATEWAY);
            }
        }

        $this->configuration->set('upgrade.lastDownloadedPackage', urlencode($pathToPackage));

        return $this->json(['success' => Translation::get(key: 'downloadSuccessful')], Response::HTTP_OK);
    }

    #[Route(path: 'admin/api/extract-package')]
    public function extractPackage(Request $request): Response
    {
        $this->userHasPermission(PermissionType::CONFIGURATION_EDIT);
        $this->ensureMasterInstance();

        if (!$this->isValidUpdatePackageToken($request)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $upgrade = $this->container->get(id: 'phpmyfaq.setup.upgrade');
        $pathToPackage = urldecode((string) $this->configuration->get(item: 'upgrade.lastDownloadedPackage'));

        return new StreamedResponse(static function () use ($upgrade, $pathToPackage): void {
            $progressCallback = static function ($progress): void {
                echo json_encode(['progress' => $progress]) . "\n";
                ob_flush();
                flush();
            };
            try {
                if ($upgrade->extractPackage($pathToPackage, $progressCallback)) {
                    echo json_encode(['message' => Translation::get(key: 'extractSuccessful')]);
                } else {
                    echo json_encode(['error' => Translation::get(key: 'extractFailure')]);
                }
            } catch (Exception $exception) {
                echo json_encode([
                    'error' => Translation::get(key: 'extractFailure') . ' ' . $exception->getMessage(),
                ]);
            }
        });
    }

    #[Route(path: 'admin/api/create-temporary-backup')]
    public function createTemporaryBackup(Request $request): Response
    {
        $this->userHasPermission(PermissionType::CONFIGURATION_EDIT);
        $this->ensureMasterInstance();

        if (!$this->isValidUpdatePackageToken($request)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $upgrade = $this->container->get(id: 'phpmyfaq.setup.upgrade');
        $backupHash = md5(uniqid());

        return new StreamedResponse(static function () use ($upgrade, $backupHash): void {
            $progressCallback = static function ($progress): void {
                echo json_encode(['progress' => $progress]) . "\n";
                ob_flush();
                flush();
            };
            try {
                if ($upgrade->createTemporaryBackup($backupHash . '.zip', $progressCallback)) {
                    echo json_encode(['success' => 'Backup successful']);
                } else {
                    echo json_encode(['error' => 'Backup failed']);
                }
            } catch (Exception $exception) {
                echo json_encode(['error' => 'Backup failed: ' . $exception->getMessage()]);
            }
        });
    }

    #[Route(path: 'admin/api/install-package')]
    public function installPackage(Request $request): Response
    {
        $this->userHasPermission(PermissionType::CONFIGURATION_EDIT);
        $this->ensureMasterInstance();

        if (!$this->isValidUpdatePackageToken($request)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $upgrade = $this->container->get(id: 'phpmyfaq.setup.upgrade');
        $configurator = $this->container->get(id: 'phpmyfaq.setup.environment_configurator');
        return new StreamedResponse(static function () use ($upgrade, $configurator): void {
            $progressCallback = static function ($progress): void {
                echo json_encode(['progress' => $progress]) . "\n";
                ob_flush();
                flush();
            };
            try {
                if ($upgrade->installPackage($progressCallback) && $configurator->adjustRewriteBaseHtaccess()) {
                    echo json_encode(['success' => 'Package successfully installed.']);
                } else {
                    echo json_encode(['error' => 'Install package failed']);
                }
            } catch (Exception $exception) {
                echo json_encode(['error' => 'Install package failed: ' . $exception->getMessage()]);
            }
        });
    }

    #[Route(path: 'admin/api/update-database')]
    public function updateDatabase(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::CONFIGURATION_EDIT);

        if (!$this->isValidUpdatePackageToken($request) && !$this->isLegacyUpdateDatabaseRequest($request)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $update = $this->container->get(id: 'phpmyfaq.setup.update');
        $update->setVersion($this->configuration->get('main.currentVersion'));

        try {
            if ($update->applyUpdates()) {
                $this->configuration->set('main.maintenanceMode', 'false');
                return new JsonResponse(['success' => 'Database successfully updated.'], Response::HTTP_OK);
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
    #[Route(path: 'admin/api/cleanup')]
    public function cleanUp(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::CONFIGURATION_EDIT);
        $this->ensureMasterInstance();

        if (!$this->isValidUpdatePackageToken($request)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $upgrade = $this->container->get(id: 'phpmyfaq.setup.upgrade');
        $upgrade->cleanUp();

        return $this->json(['message' => 'Cleanup successful.'], Response::HTTP_OK);
    }

    /**
     * The package actions replace the installed files. All instances of a multisite installation run from
     * the same document root, so only the master instance may download, extract, back up or install a
     * package. A client instance still updates its own database tables with update-database.
     *
     * @throws ForbiddenException
     */
    private function ensureMasterInstance(): void
    {
        $instanceConfigDir = ImageDirectoryResolver::currentInstanceConfigDir();
        if ($instanceConfigDir !== null && $instanceConfigDir !== '') {
            throw new ForbiddenException(message: 'The online update is only available on the master instance.');
        }
    }

    /**
     * Verifies the CSRF token sent with the updater package actions.
     */
    private function isValidUpdatePackageToken(Request $request): bool
    {
        $data = json_decode((string) $request->getContent());
        $csrfToken = is_object($data) ? (string) ($data->csrf ?? '') : '';

        return Token::getInstance($this->container->get(id: 'session'))->verifyToken('update-package', $csrfToken);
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
        if ((string) $request->getContent() !== '' || $request->getContentTypeFormat() !== 'json') {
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
}
