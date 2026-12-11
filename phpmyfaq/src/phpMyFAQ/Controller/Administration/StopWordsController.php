<?php

/**
 * The Administration Stop Words Controller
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

use phpMyFAQ\Core\Exception;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Language\LanguageCodes;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Translation;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Error\LoaderError;

final class StopWordsController extends AbstractAdministrationController
{
    /**
     * @throws LoaderError
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: '/stopwords', name: 'admin.stopwords', methods: ['GET'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function index(Request $request): Response
    {
        $hasPermission = $this->currentUser->perm->hasPermission(
            $this->currentUser->getUserId(),
            PermissionType::CONFIGURATION_EDIT,
        );

        return $this->render('@admin/configuration/stopwords.twig', [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            'adminHeaderStopWords' => Translation::get(key: 'ad_menu_stopwordsconfig'),
            'hasPermission' => $hasPermission,
            'msgDescription' => Translation::get(key: 'ad_stopwords_desc'),
            'csrfToken' => Token::getInstance($this->session)->getTokenInput('stopwords'),
            'msgStopWordsLabel' => Translation::get(key: 'ad_stopwords_desc'),
            'sortedLanguageCodes' => LanguageCodes::getAllSorted(),
            'buttonAdd' => Translation::get(key: 'ad_config_stopword_input'),
        ]);
    }
}
