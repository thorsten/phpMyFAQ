<?php

/**
 * The administration pages for the FAQ templates.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-11
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Core\Exception;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\FaqTemplate\FaqTemplate;
use phpMyFAQ\FaqTemplate\FaqTemplateRepository;
use phpMyFAQ\Filter;
use phpMyFAQ\Security\Attribute\Authenticated;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Session\Token;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Error\LoaderError;

final class FaqTemplateController extends AbstractAdministrationController
{
    public function __construct(
        private readonly FaqTemplateRepository $faqTemplateRepository,
    ) {
        parent::__construct();
    }

    /**
     * @throws LoaderError
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: '/faq-templates', name: 'admin.faq-templates', methods: ['GET'])]
    #[Authenticated]
    public function index(Request $request): Response
    {
        $mayAdd = $this->holds(PermissionType::FAQ_TEMPLATE_ADD);
        $mayEdit = $this->holds(PermissionType::FAQ_TEMPLATE_EDIT);
        $mayDelete = $this->holds(PermissionType::FAQ_TEMPLATE_DELETE);
        if (!$mayAdd && !$mayEdit && !$mayDelete) {
            // Reports the missing right the way every other page does.
            $this->userHasPermission(PermissionType::FAQ_TEMPLATE_ADD);
        }

        return $this->render('@admin/content/faq-templates.twig', [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            'faqTemplates' => $this->faqTemplateRepository->fetchAll(),
            'mayAdd' => $mayAdd,
            'mayEdit' => $mayEdit,
            'mayDelete' => $mayDelete,
            'csrfTokenDelete' => Token::getInstance($this->session)->getTokenString('delete-faq-template'),
        ]);
    }

    /**
     * @throws LoaderError
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: '/faq-template/add', name: 'admin.faq-template.add', methods: ['GET'])]
    #[IsGranted(PermissionType::FAQ_TEMPLATE_ADD)]
    public function add(Request $request): Response
    {
        return $this->renderForm($request, faqTemplate: null);
    }

    /**
     * @throws LoaderError
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: '/faq-template/edit/{templateId}', name: 'admin.faq-template.edit', methods: ['GET'])]
    #[IsGranted(PermissionType::FAQ_TEMPLATE_EDIT)]
    public function edit(Request $request): Response
    {
        $templateId = (int) Filter::filterVar($request->attributes->get('templateId'), FILTER_VALIDATE_INT);
        $faqTemplate = $this->faqTemplateRepository->fetch($templateId);
        if ($faqTemplate === null) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        return $this->renderForm($request, $faqTemplate);
    }

    /**
     * @throws LoaderError
     * @throws Exception
     * @throws \Exception
     */
    private function renderForm(Request $request, ?FaqTemplate $faqTemplate): Response
    {
        return $this->render('@admin/content/faq-template.form.twig', [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            'faqTemplate' => $faqTemplate,
            'isEditorEnabled' => (bool) $this->configuration->get(item: 'main.enableWysiwygEditor'),
            'csrfTokenSave' => Token::getInstance($this->session)->getTokenString('save-faq-template'),
            // The WYSIWYG editor uploads images with this token.
            'csrfTokenEditor' => Token::getInstance($this->session)->getTokenString('pmf-csrf-token'),
        ]);
    }

    private function holds(PermissionType $permissionType): bool
    {
        return $this->currentUser->perm->hasPermission($this->currentUser->getUserId(), $permissionType->value);
    }
}
