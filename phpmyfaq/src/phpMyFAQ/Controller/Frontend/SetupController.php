<?php

/**
 * The Setup Controller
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
 * @since     2024-06-01
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend;

use Elastic\Elasticsearch\Exception\AuthenticationException;
use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Filter;
use phpMyFAQ\Language\LanguageCodes;
use phpMyFAQ\Security\Attribute\PublicAccess;
use phpMyFAQ\Setup\Installer;
use phpMyFAQ\Setup\Update;
use phpMyFAQ\Setup\UpdateToken;
use phpMyFAQ\System;
use phpMyFAQ\Twig\TemplateException;
use phpMyFAQ\Twig\TwigWrapper;
use phpMyFAQ\User\CurrentUser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Error\LoaderError;

final class SetupController
{
    /**
     * @throws TemplateException
     * @throws \Exception
     */
    #[Route(path: '/setup', name: 'public.setup.update', methods: ['GET'])]
    #[PublicAccess]
    public function index(Request $request): Response
    {
        $system = new System();

        if (!$system->checkInstallation()) {
            return new Response('phpMyFAQ is already installed.', Response::HTTP_FORBIDDEN);
        }

        $installer = new Installer($system);

        $checkBasicError = '';
        try {
            $installer->checkBasicStuff();
        } catch (Exception $exception) {
            $checkBasicError = $exception->getMessage();
        }

        try {
            $installer->checkInitialRewriteBasePath($request);
        } catch (Exception $exception) {
            $checkBasicError = $exception->getMessage();
        }

        return $this->render('@setup/index.twig', [
            'newVersion' => System::getVersion(),
            'setupType' => 'Setup',
            'currentYear' => date(format: 'Y'),
            'currentLanguage' => 'en',
            'documentationUrl' => System::getDocumentationUrl(),
            'checkBasicError' => $checkBasicError,
            'nonCriticalSettings' => $installer->checkNoncriticalSettings(),
            'filePermissions' => $installer->checkFilesystemPermissions(),
            'supportedDatabases' => $system->getSupportedSafeDatabases(),
            'currentPath' => dirname(path: __DIR__, levels: 4),
            'isLdapEnabled' => $installer->hasLdapSupport(),
            'isElasticsearchEnabled' => $installer->hasElasticsearchSupport(),
            'supportedTranslations' => LanguageCodes::getAllSupported(),
        ]);
    }

    /**
     * @throws TemplateException
     * @throws \Exception
     */
    #[Route(path: '/setup/install', name: 'public.setup.install', methods: ['POST'])]
    #[PublicAccess]
    public function install(): Response
    {
        $system = new System();

        if (!$system->checkInstallation()) {
            return new Response('phpMyFAQ is already installed.', Response::HTTP_FORBIDDEN);
        }

        $installer = new Installer($system);

        $installationError = '';

        try {
            $installer->startInstall();
        } catch (Exception|AuthenticationException $exception) {
            $installationError = $exception->getMessage();
        }

        return $this->render('@setup/install.twig', [
            'newVersion' => System::getVersion(),
            'setupType' => 'Setup',
            'currentYear' => date(format: 'Y'),
            'documentationUrl' => System::getDocumentationUrl(),
            'installationError' => $installationError,
        ]);
    }

    /**
     * @throws TemplateException
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: '/update', name: 'public.update.index', methods: ['GET'])]
    #[Route(path: '/update/', name: 'public.update.index.slash', methods: ['GET'])]
    #[PublicAccess]
    public function update(Request $request): Response
    {
        $currentStep = Filter::filterVar($request->query->get('step') ?? 1, FILTER_VALIDATE_INT);
        if ($currentStep === null || $currentStep < 1 || $currentStep > 3) {
            $currentStep = 1;
        }

        $configuration = Configuration::getConfigurationInstance();

        $update = new Update(new System(), $configuration);

        $checkBasicError = '';
        try {
            $update->checkInitialRewriteBasePath($request);
        } catch (Exception $exception) {
            $checkBasicError = $exception->getMessage();
        }

        $updateTokenError = '';
        $updateTokenRequired = !$this->hasAdministratorSession($configuration);
        if ($updateTokenRequired) {
            try {
                // The token itself is never rendered, it has to be read from the file system
                new UpdateToken((string) PMF_CONFIG_DIR)->getOrCreate();
            } catch (Exception $exception) {
                $updateTokenError = $exception->getMessage();
            }
        }

        return $this->render('@setup/update.twig', [
            'currentStep' => $currentStep,
            'installedVersion' => $configuration->getVersion(),
            'newVersion' => System::getVersion(),
            'checkBasicError' => $checkBasicError,
            'currentYear' => date(format: 'Y'),
            'documentationUrl' => System::getDocumentationUrl(),
            'configTableNotAvailable' => $update->isConfigTableNotAvailable($configuration->getDb()),
            'updateTokenRequired' => $updateTokenRequired,
            'updateTokenError' => $updateTokenError,
            'updateTokenFile' => $this->getRelativeTokenFilePath(),
            'updateTokenLifetime' => (int) (UpdateToken::TOKEN_LIFETIME / 60),
        ]);
    }

    /**
     * Returns true if the update is started by a logged-in administrator. This is only
     * possible as long as the database still matches what the new code expects, so the
     * update wizard falls back to the update token whenever this returns false.
     */
    private function hasAdministratorSession(Configuration $configuration): bool
    {
        try {
            $currentUser = CurrentUser::getCurrentUser($configuration);

            if (!$currentUser->isLoggedIn()) {
                return false;
            }

            return $currentUser->isSuperAdmin()
            || $currentUser->perm->hasPermission($currentUser->getUserId(), PermissionType::CONFIGURATION_EDIT->value);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Returns the path of the token file relative to the phpMyFAQ root directory,
     * so that we can tell the administrator where to find it.
     */
    private function getRelativeTokenFilePath(): string
    {
        $tokenFilePath = new UpdateToken((string) PMF_CONFIG_DIR)->getTokenFilePath();
        $rootDir = (string) PMF_ROOT_DIR;

        if (str_starts_with($tokenFilePath, $rootDir . DIRECTORY_SEPARATOR)) {
            return substr($tokenFilePath, strlen($rootDir) + 1);
        }

        return $tokenFilePath;
    }

    /**
     * Returns a Twig-rendered template as a response.
     *
     * @param array<string, mixed> $templateVars
     * @throws Exception|LoaderError
     */
    public function render(string $pathToTwigFile, array $templateVars = [], ?Response $response = null): Response
    {
        $response ??= new Response();
        $twigWrapper = new TwigWrapper((string) PMF_ROOT_DIR . '/assets/templates', true);
        $templateWrapper = $twigWrapper->loadTemplate($pathToTwigFile);

        $response->setContent($templateWrapper->render($templateVars));

        return $response;
    }
}
