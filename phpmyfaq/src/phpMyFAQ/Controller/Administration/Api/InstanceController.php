<?php

/**
 * The Admin Instance Controller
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
 * @since     2023-10-28
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Configuration\DatabaseConfiguration;
use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Entity\InstanceEntity;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Filesystem\Filesystem;
use phpMyFAQ\Filter;
use phpMyFAQ\Instance;
use phpMyFAQ\Instance\Client;
use phpMyFAQ\Instance\Setup;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Session\Token;
use phpMyFAQ\System;
use phpMyFAQ\Translation;
use phpMyFAQ\User;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class InstanceController extends AbstractController
{
    public function __construct(
        private readonly Instance $instance,
        private readonly System $system,
    ) {
        parent::__construct();
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: 'instance/add', name: 'admin.api.instance.add', methods: ['POST'])]
    #[IsGranted(PermissionType::INSTANCE_ADD)]
    public function add(Request $request): JsonResponse
    {
        $this->ensureMasterInstance();

        $data = $this->getJsonObject($request);

        if (!Token::getInstance($this->session)->verifyToken('add-instance', (string) ($data->csrf ?? ''))) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $url = Filter::filterVar($data->url ?? null, FILTER_SANITIZE_SPECIAL_CHARS);
        $instance = Filter::filterVar($data->instance ?? null, FILTER_SANITIZE_SPECIAL_CHARS);
        $comment = Filter::filterVar($data->comment ?? null, FILTER_SANITIZE_SPECIAL_CHARS);
        $email = Filter::filterEmail($data->email ?? null);
        $admin = Filter::filterVar($data->admin ?? null, FILTER_SANITIZE_SPECIAL_CHARS);
        $password = Filter::filterVar($data->password ?? null, FILTER_SANITIZE_SPECIAL_CHARS);

        if (
            $url === ''
            || $url === null
            || $instance === ''
            || $instance === null
            || $comment === ''
            || $comment === null
            || $email === ''
            || $email === null
            || $admin === ''
            || $admin === null
            || $password === ''
            || $password === null
        ) {
            return $this->json(['error' => 'Cannot create instance.'], Response::HTTP_BAD_REQUEST);
        }

        $url = 'https://' . $url . '.' . $request->getHost();
        if (!Filter::filterVar($url, FILTER_VALIDATE_URL)) {
            return $this->json(['error' => 'Cannot create instance: wrong URL'], Response::HTTP_BAD_REQUEST);
        }

        $faqInstanceClient = new Client($this->configuration);
        $faqInstanceClient->setFileSystem(new Filesystem());
        if (!$faqInstanceClient->isValidClientUrl($url)) {
            return $this->json(['error' => 'Cannot create instance: wrong URL'], Response::HTTP_BAD_REQUEST);
        }

        $data = new InstanceEntity();
        $data->setUrl($url)->setInstance($instance)->setComment($comment);

        $instanceId = $this->instance->create($data);

        $faqInstanceClient = new Client($this->configuration);
        $faqInstanceClient->createClient($this->instance);
        $faqInstanceClient->setFileSystem(new Filesystem((string) PMF_ROOT_DIR));

        $urlParts = parse_url($data->getUrl());
        $hostname = $urlParts['host'] ?? '';

        if ($faqInstanceClient->createClientFolder($hostname)) {
            $clientDir = (string) PMF_ROOT_DIR . '/multisite/' . $hostname;
            $clientSetup = new Setup();
            $clientSetup->setRootDir($clientDir);
            $databaseConfiguration = new DatabaseConfiguration((string) PMF_CONFIG_DIR . '/database.php');
            $dbSetup = [
                'dbServer' => $databaseConfiguration->getServer(),
                'dbPort' => $databaseConfiguration->getPort(),
                'dbUser' => $databaseConfiguration->getUser(),
                'dbPassword' => $databaseConfiguration->getPassword(),
                'dbDatabaseName' => $databaseConfiguration->getDatabase(),
                'dbPrefix' => substr($hostname, offset: 0, length: (int) strpos($hostname, needle: '.')),
                'dbType' => $databaseConfiguration->getType(),
            ];

            try {
                $faqInstanceClient->copyConstantsFile($clientDir . '/constants.php');
                $clientSetup->createDatabaseFile($dbSetup, '');

                $faqInstanceClient->setClientUrl('https://' . $hostname);
                $faqInstanceClient->createClientTables($dbSetup['dbPrefix']);

                Database::setTablePrefix($dbSetup['dbPrefix']);

                // add an admin account and rights
                $user = new User($this->configuration);
                $user->createUser($admin, $password, '', 1);
                $user->setStatus('protected');
                $instanceAdminData = [
                    'display_name' => '',
                    'email' => $email,
                ];
                $user->setUserData($instanceAdminData);

                // Add an anonymous user account
                $clientSetup->createAnonymousUser($this->configuration);
            } catch (\Throwable $e) {
                // The instance row lives in the master tables, not in the tables of the failed tenant.
                Database::setTablePrefix($databaseConfiguration->getPrefix());
                $this->instance->delete($instanceId);
                $faqInstanceClient->deleteClientFolder('https://' . $hostname);

                return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
            } finally {
                Database::setTablePrefix($databaseConfiguration->getPrefix());
            }
        }

        if (!$faqInstanceClient->createClientFolder($hostname)) {
            $this->instance->delete($instanceId);
            return $this->json(['error' => 'Cannot create instance.'], Response::HTTP_BAD_REQUEST);
        }

        if (0 !== $instanceId) {
            return $this->json(['added' => $instanceId, 'url' => $data->getUrl()], Response::HTTP_OK);
        }

        return $this->json(['error' => $instanceId], Response::HTTP_BAD_REQUEST);
    }

    /**
     * @throws \Exception
     */
    #[Route(path: 'instance/delete', name: 'admin.api.instance.delete', methods: ['DELETE'])]
    #[IsGranted(PermissionType::INSTANCE_DELETE)]
    public function delete(Request $request): JsonResponse
    {
        $this->ensureMasterInstance();

        $data = $this->getJsonObject($request);

        if (!Token::getInstance($this->session)->verifyToken('delete-instance', (string) ($data->csrf ?? ''))) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $instanceId = Filter::filterVar($data->instanceId ?? null, FILTER_VALIDATE_INT);

        if (null !== $instanceId) {
            $client = new Client($this->configuration);
            $client->setFileSystem(new Filesystem());
            $clientData = $client->getById($instanceId);
            if (!$client->isValidClientUrl((string) $clientData->url)) {
                return $this->json(['error' => $instanceId], Response::HTTP_BAD_REQUEST);
            }

            if (
                1 !== $instanceId
                && $client->deleteClientFolder((string) $clientData->url)
                && $client->delete($instanceId)
            ) {
                return $this->json(['deleted' => $instanceId], Response::HTTP_OK);
            }

            return $this->json(['error' => $instanceId], Response::HTTP_BAD_REQUEST);
        }

        return $this->json(['error' => $instanceId], Response::HTTP_BAD_REQUEST);
    }

    /**
     * Instances are managed on the master instance only: a tenant administrator holds every
     * right inside its tenant but must never create, repoint, or delete other tenants.
     *
     * @throws ForbiddenException
     */
    private function ensureMasterInstance(): void
    {
        if (!$this->system->isMasterInstance()) {
            throw new ForbiddenException(message: 'Instances can only be managed on the master instance.');
        }
    }
}
