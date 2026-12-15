<?php

/**
 * The Administration Instances Controller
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
 * @since     2024-11-22
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Entity\InstanceEntity;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Filesystem\Filesystem;
use phpMyFAQ\Filter;
use phpMyFAQ\Instance;
use phpMyFAQ\Instance\Client;
use phpMyFAQ\Session\Token;
use phpMyFAQ\System;
use phpMyFAQ\Translation;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Error\LoaderError;

final class InstanceController extends AbstractAdministrationController
{
    public function __construct(
        private readonly Instance $instance,
        private readonly Client $instanceClient,
        private readonly System $system,
    ) {
        parent::__construct();
    }

    /**
     * @throws LoaderError
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: '/instances', name: 'admin.instances', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->userHasPermission(PermissionType::INSTANCE_ADD);
        $this->ensureMasterInstance();

        return $this->render('@admin/configuration/instances.twig', [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            ...$this->getBaseTemplateVars(),
        ]);
    }

    /**
     * @throws Exception
     * @throws LoaderError
     * @throws \Exception
     */
    #[Route(path: '/instance/edit/{id}', name: 'admin.instance.edit', methods: ['GET'])]
    public function edit(Request $request): Response
    {
        $this->userHasPermission(PermissionType::INSTANCE_EDIT);
        $this->ensureMasterInstance();

        $instanceId = (int) Filter::filterVar($request->attributes->get('id'), FILTER_VALIDATE_INT);

        $instanceData = $this->instance->getById($instanceId);

        return $this->render('@admin/configuration/instances.edit.twig', [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            'ad_menu_instances' => Translation::get(key: 'ad_menu_instances'),
            'instanceConfig' => $this->instance->getInstanceConfig((int) $instanceData->id),
            'ad_instance_url' => Translation::get(key: 'ad_instance_url'),
            'ad_instance_button' => Translation::get(key: 'ad_instance_button'),
            'ad_instance_path' => Translation::get(key: 'ad_instance_path'),
            'ad_instance_name' => Translation::get(key: 'ad_instance_name'),
            'ad_instance_config' => Translation::get(key: 'ad_instance_config'),
            'ad_entry_back' => Translation::get(key: 'ad_entry_back'),
            'instance' => $instanceData,
            'csrfTokenUpdateInstance' => Token::getInstance($this->session)->getTokenString('update-instance'),
        ]);
    }

    /**
     * @throws LoaderError
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: '/instance/update', name: 'admin.instance.update', methods: ['POST'])]
    public function update(Request $request): Response
    {
        $this->userHasPermission(PermissionType::INSTANCE_EDIT);
        $this->ensureMasterInstance();

        $csrfToken = Filter::filterVar($request->request->get('pmf-csrf-token'), FILTER_SANITIZE_SPECIAL_CHARS);
        if (!Token::getInstance($this->session)->verifyToken('update-instance', $csrfToken)) {
            throw new UnauthorizedHttpException('Invalid CSRF token');
        }

        $instanceId = (int) Filter::filterVar($request->request->get('id'), FILTER_VALIDATE_INT);

        $fileSystem = new Filesystem((string) PMF_ROOT_DIR);
        $currentClient = clone $this->instanceClient;
        $currentClient->setFileSystem($fileSystem);

        $updatedClient = clone $this->instanceClient;

        $moveInstance = false;
        $this->instance->setId($instanceId);

        // Collect updated data for database
        $instanceEntity = new InstanceEntity();
        $instanceUrl = Filter::filterVar($request->request->get('url'), FILTER_VALIDATE_URL);
        $instanceEntity->setUrl(is_string($instanceUrl) ? $instanceUrl : '');
        $instanceEntity->setInstance(Filter::filterVar(
            $request->request->get('instance'),
            FILTER_SANITIZE_SPECIAL_CHARS,
            '',
        ));
        $instanceEntity->setComment(Filter::filterVar(
            $request->request->get('comment'),
            FILTER_SANITIZE_SPECIAL_CHARS,
            '',
        ));

        if (!$updatedClient->isValidClientUrl($instanceEntity->getUrl())) {
            $result = ['updateError' => 'Invalid instance URL.'];

            return $this->render('@admin/configuration/instances.twig', [
                ...$result,
                ...$this->getHeader($request),
                ...$this->getFooter(),
                ...$this->getBaseTemplateVars(),
            ]);
        }

        // Original data
        $originalData = $currentClient->getById($instanceId);

        if ($originalData->url !== $instanceEntity->getUrl() && !$this->instance->getConfig('isMaster')) {
            $moveInstance = true;
        }

        if ($moveInstance && !$this->isFreeClientHostname($instanceEntity->getUrl(), $request->getHost())) {
            return $this->render('@admin/configuration/instances.twig', [
                'updateError' => 'Invalid instance URL.',
                ...$this->getHeader($request),
                ...$this->getFooter(),
                ...$this->getBaseTemplateVars(),
            ]);
        }

        $result = [];
        if ($moveInstance && !$currentClient->isValidClientUrl((string) $originalData->url)) {
            $this->configuration->getLogger()->error('Instance URL is null during update', [
                'instanceId' => $instanceId,
                'sqlError' => $this->configuration->getDb()->error(),
            ]);

            $result = ['updateError' => Translation::get(key: 'ad_msg_mysqlerr')];
        }

        $isUpdated = $updatedClient->update($instanceId, $instanceEntity);

        if ($isUpdated) {
            if ($moveInstance) {
                $updatedClient->moveClientFolder((string) $originalData->url, $instanceEntity->getUrl());
                $updatedClient->deleteClientFolder((string) $originalData->url);
            }

            $result = ['updateSuccess' => Translation::get(key: 'ad_config_saved')];
        }

        if (!$isUpdated) {
            $this->configuration->getLogger()->error('Failed to update instance', [
                'instanceId' => $instanceId,
                'sqlError' => $this->configuration->getDb()->error(),
            ]);

            $result = ['updateError' => Translation::get(key: 'ad_msg_mysqlerr')];
        }

        return $this->render('@admin/configuration/instances.twig', [
            ...$result,
            ...$this->getHeader($request),
            ...$this->getFooter(),
            ...$this->getBaseTemplateVars(),
        ]);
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

    /**
     * A client may only move to an unused "<label>.<master host>" hostname, the form new instances
     * are created with. Anything else would let the move take over the folder of another instance.
     */
    private function isFreeClientHostname(string $clientUrl, string $masterHost): bool
    {
        $clientHost = (string) parse_url($clientUrl, PHP_URL_HOST);
        if ($masterHost === '' || !str_ends_with($clientHost, '.' . $masterHost)) {
            return false;
        }

        return !file_exists((string) PMF_ROOT_DIR . '/multisite/' . $clientHost);
    }

    /**
     * @return array<string, mixed>
     * @throws \Exception
     * @throws LoaderError
     * @throws Exception
     */
    private function getBaseTemplateVars(): array
    {
        $userPermInstanceAdd = $this->currentUser->perm->hasPermission(
            $this->currentUser->getUserId(),
            PermissionType::INSTANCE_ADD->value,
        );

        $mainConfig = [];
        foreach ($this->instance->getAll() as $site) {
            $mainConfig[(int) $site->id] = $this->instance->getInstanceConfig((int) $site->id)['isMaster'] ?? '';
        }

        return [
            'userPermInstanceAdd' => $userPermInstanceAdd,
            'multisiteFolderIsWritable' => is_writable((string) PMF_ROOT_DIR . DIRECTORY_SEPARATOR . 'multisite'),
            'ad_instance_add' => Translation::get(key: 'ad_instance_add'),
            'allInstances' => $this->instance->getAll(),
            'csrfTokenDeleteInstance' => Token::getInstance($this->session)->getTokenString('delete-instance'),
            'csrfTokenAddInstance' => Token::getInstance($this->session)->getTokenString('add-instance'),
            'mainConfig' => $mainConfig,
            'requestHost' => Request::createFromGlobals()->getHost(),
            'ad_instance_button' => Translation::get(key: 'ad_instance_button'),
            'ad_instance_hint' => Translation::get(key: 'ad_instance_hint'),
            'ad_instance_admin' => Translation::get(key: 'ad_instance_admin'),
            'ad_instance_password' => Translation::get(key: 'ad_instance_password'),
            'ad_instance_email' => Translation::get(key: 'ad_instance_email'),
            'ad_instance_name' => Translation::get(key: 'ad_instance_name'),
            'ad_instance_path' => Translation::get(key: 'ad_instance_path'),
            'ad_instance_url' => Translation::get(key: 'ad_instance_url'),
            'ad_instance_error_notwritable' => Translation::get(key: 'ad_instance_error_notwritable'),
            'ad_menu_instances' => Translation::get(key: 'ad_menu_instances'),
        ];
    }
}
