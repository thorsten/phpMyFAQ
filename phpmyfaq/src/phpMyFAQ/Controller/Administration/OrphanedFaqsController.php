<?php

/**
 * The Orphaned FAQs Controller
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
 * @since     2025-03-02
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Administration\Faq as AdminFaq;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Faq\EditScope;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Twig\Extensions\LanguageCodeTwigExtension;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Error\LoaderError;
use Twig\Extension\AttributeExtension;

final class OrphanedFaqsController extends AbstractAdministrationController
{
    public function __construct(
        private readonly AdminFaq $adminFaq,
    ) {
        parent::__construct();
    }

    /**
     * @throws Exception
     * @throws LoaderError
     * @throws \Exception
     */
    #[Route(path: '/orphaned-faqs', name: 'admin.content.orphaned-faqs', methods: ['GET'])]
    #[IsGranted(PermissionType::FAQ_EDIT)]
    public function index(Request $request): Response
    {
        $faq = $this->adminFaq;

        $this->addExtension(new AttributeExtension(LanguageCodeTwigExtension::class));

        return $this->render('@admin/content/orphaned-faqs.twig', [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            'orphanedFaqs' => $faq->getOrphanedFaqs(EditScope::forUser(
                $this->currentUser->perm,
                $this->currentUser->getUserId(),
            )),
        ]);
    }
}
