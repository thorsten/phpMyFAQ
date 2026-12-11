<?php

/**
 * The administration API for the FAQ templates.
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

namespace phpMyFAQ\Controller\Administration\Api;

use InvalidArgumentException;
use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\FaqTemplate\FaqTemplate;
use phpMyFAQ\FaqTemplate\FaqTemplateRepository;
use phpMyFAQ\Filter;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Translation;
use stdClass;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class FaqTemplateController extends AbstractController
{
    public function __construct(
        private readonly FaqTemplateRepository $faqTemplateRepository,
    ) {
        parent::__construct();
    }

    /**
     * @throws Exception|\Exception
     */
    #[Route(path: 'faq-template/create', name: 'admin.api.faq-template.create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::FAQ_TEMPLATE_ADD);

        $data = $this->getJsonObject($request);
        if (!$this->hasCsrfToken($data, 'save-faq-template')) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $faqTemplate = FaqTemplate::unsaved($this->name($data), $this->content($data));
        } catch (InvalidArgumentException) {
            return $this->invalid();
        }

        if ($this->faqTemplateRepository->add($faqTemplate) === null) {
            return $this->json([
                'error' => Translation::get(key: 'msgFaqTemplateSaveError'),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $this->json(['success' => Translation::get(key: 'msgFaqTemplateSaved')], Response::HTTP_CREATED);
    }

    /**
     * @throws Exception|\Exception
     */
    #[Route(path: 'faq-template/update', name: 'admin.api.faq-template.update', methods: ['PUT'])]
    public function update(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::FAQ_TEMPLATE_EDIT);

        $data = $this->getJsonObject($request);
        if (!$this->hasCsrfToken($data, 'save-faq-template')) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $templateId = $this->storedId($data);
        if ($templateId === null) {
            return $this->json(['error' => Translation::get(key: 'msgFaqTemplateNotFound')], Response::HTTP_NOT_FOUND);
        }

        try {
            $faqTemplate = new FaqTemplate($templateId, $this->name($data), $this->content($data));
        } catch (InvalidArgumentException) {
            return $this->invalid();
        }

        if (!$this->faqTemplateRepository->update($faqTemplate)) {
            return $this->json([
                'error' => Translation::get(key: 'msgFaqTemplateSaveError'),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        // Deleted by someone else since it was looked up: the update changed nothing.
        if ($this->faqTemplateRepository->fetch($templateId) === null) {
            return $this->json(['error' => Translation::get(key: 'msgFaqTemplateNotFound')], Response::HTTP_NOT_FOUND);
        }

        return $this->json(['success' => Translation::get(key: 'msgFaqTemplateSaved')], Response::HTTP_OK);
    }

    /**
     * @throws Exception|\Exception
     */
    #[Route(path: 'faq-template/delete', name: 'admin.api.faq-template.delete', methods: ['DELETE'])]
    public function delete(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::FAQ_TEMPLATE_DELETE);

        $data = $this->getJsonObject($request);
        if (!$this->hasCsrfToken($data, 'delete-faq-template')) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $templateId = $this->storedId($data);
        if ($templateId === null) {
            return $this->json(['error' => Translation::get(key: 'msgFaqTemplateNotFound')], Response::HTTP_NOT_FOUND);
        }

        if (!$this->faqTemplateRepository->delete($templateId)) {
            return $this->json([
                'error' => Translation::get(key: 'msgFaqTemplateDeleteError'),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $this->json(['success' => Translation::get(key: 'msgFaqTemplateDeleted')], Response::HTTP_OK);
    }

    private function hasCsrfToken(stdClass $data, string $page): bool
    {
        return Token::getInstance($this->session)->verifyToken(
            page: $page,
            requestToken: is_string($data->csrfToken ?? null) ? $data->csrfToken : '',
        );
    }

    /**
     * @return int|null the id of a template that exists
     */
    private function storedId(stdClass $data): ?int
    {
        $templateId = Filter::filterVar($data->id ?? null, FILTER_VALIDATE_INT);
        if (!is_int($templateId) || $this->faqTemplateRepository->fetch($templateId) === null) {
            return null;
        }

        return $templateId;
    }

    /**
     * The name is plain text: it is stored as typed and escaped where it is shown.
     */
    private function name(stdClass $data): string
    {
        return is_string($data->name ?? null) ? strip_tags($data->name) : '';
    }

    /**
     * The content is HTML from the editor: only the HtmlSanitizer may filter it, like the answer of a FAQ.
     */
    private function content(stdClass $data): string
    {
        return Filter::removeAttributes(
            is_string($data->content ?? null) ? $data->content : '',
            $this->configuration->getAllowedMediaHosts(),
        );
    }

    private function invalid(): JsonResponse
    {
        return $this->json(['error' => Translation::get(key: 'msgFaqTemplateInvalid')], Response::HTTP_BAD_REQUEST);
    }
}
