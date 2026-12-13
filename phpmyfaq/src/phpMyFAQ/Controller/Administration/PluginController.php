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
use phpMyFAQ\Plugin\PluginCatalogue;
use phpMyFAQ\Plugin\PluginRegistryUnreadable;
use phpMyFAQ\Security\Attribute\IsGranted;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Error\LoaderError;

final class PluginController extends AbstractAdministrationController
{
    public function __construct(
        private readonly PluginCatalogue $pluginCatalogue,
    ) {
        parent::__construct();
    }

    /**
     * @throws LoaderError
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: '/plugins', name: 'admin.configuration.plugins', methods: ['GET'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function index(Request $request): Response
    {
        try {
            $plugins = $this->pluginCatalogue->entries();
            $registryUnreadable = false;
        } catch (PluginRegistryUnreadable) {
            $plugins = [];
            $registryUnreadable = true;
        }

        return $this->render('@admin/configuration/plugins.twig', [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            'plugins' => $plugins,
            'registryUnreadable' => $registryUnreadable,
        ]);
    }
}
