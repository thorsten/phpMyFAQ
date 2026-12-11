<?php

/**
 * The Administration Elasticsearch Controller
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
 * @since     2025-05-09
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Core\Exception;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Translation;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Error\LoaderError;

final class OpenSearchController extends AbstractAdministrationController
{
    /**
     * @throws LoaderError
     * @throws Exception
     */
    #[Route(path: '/opensearch', name: 'admin.opensearch', methods: ['GET'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function index(Request $request): Response
    {
        if (!$this->configuration->get(item: 'search.enableOpenSearch')) {
            return $this->renderFeatureDisabled($request, Translation::getString(key: 'msgAdminHeaderOpenSearch'));
        }

        return $this->render('@admin/configuration/opensearch.twig', [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            'csrfToken' => Token::getInstance($this->session)->getTokenString('opensearch'),
        ]);
    }
}
