<?php

/**
 * The Admin Tag Controller
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2023-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2023-10-27
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Entity\Tag;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Filter;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Tags;
use phpMyFAQ\Translation;
use stdClass;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class TagController extends AbstractController
{
    public function __construct(
        private readonly Tags $tags,
    ) {
        parent::__construct();
    }

    /**
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: 'content/tag', name: 'admin.api.content.tag', methods: ['PUT'])]
    public function update(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::FAQ_EDIT);
        $this->userMayManageTags();

        $postData = $this->getJsonObject($request);

        if (!Token::getInstance($this->session)->verifyToken('tags', (string) ($postData->csrf ?? ''))) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $id = Filter::filterVar($postData->id ?? null, FILTER_VALIDATE_INT);

        if (!is_int($id)) {
            return $this->json(['error' => Translation::get(key: 'msgErrorOccurred')], Response::HTTP_BAD_REQUEST);
        }

        $newTag = Filter::filterVar($postData->tag ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');

        $tag = new Tag();
        $tag->setId($id);
        $tag->setName($newTag);

        if ($this->tags->update($tag)) {
            return $this->json(['updated' => Translation::get(key: 'ad_entryins_suc')], Response::HTTP_OK);
        }

        return $this->json(['error' => Translation::get(key: 'msgErrorOccurred')], Response::HTTP_BAD_REQUEST);
    }

    /**
     * @throws Exception|\Exception
     */
    #[Route(path: 'content/tags', name: 'admin.api.content.tags', methods: ['GET'])]
    public function search(Request $request): JsonResponse
    {
        $this->userHasAnyPermission(PermissionType::FAQ_EDIT, PermissionType::FAQ_ADD);

        $this->tags->setBypassPermissionCheck();

        $autoCompleteValue = Filter::filterVar($request->query->get('search'), FILTER_SANITIZE_SPECIAL_CHARS);

        $tags = [];
        if (!is_null($autoCompleteValue)) {
            if (str_contains($autoCompleteValue, needle: ',')) {
                $arrayOfValues = explode(separator: ',', string: $autoCompleteValue);
                $autoCompleteValue = end($arrayOfValues);
            }

            $tags = $this->tags->getAllTags(strtolower(trim($autoCompleteValue)), PMF_TAGS_CLOUD_RESULT_SET_SIZE);
        }

        if (is_null($autoCompleteValue)) {
            $tags = $this->tags->getAllTags();
        }

        $tagNames = [];
        $suggestions = array_slice(
            $tags,
            offset: 0,
            length: PMF_TAGS_AUTOCOMPLETE_RESULT_SET_SIZE,
            preserve_keys: true,
        );

        foreach ($suggestions as $tagId => $tag) {
            $currentTag = new stdClass();
            $currentTag->id = (string) $tagId;
            $currentTag->name = $tag;
            $tagNames[] = $currentTag;
        }

        return $this->json($tagNames, Response::HTTP_OK);
    }

    /**
     * @throws \Exception
     */
    #[Route(path: 'content/tags/{tagId}', name: 'admin.api.content.tags.id', methods: ['DELETE'])]
    public function delete(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::FAQ_EDIT);
        $this->userMayManageTags();

        $data = $this->getJsonObject($request);

        if (!Token::getInstance($this->session)->verifyToken('tags', (string) ($data->csrfToken ?? ''))) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $tagId = (int) Filter::filterVar($request->attributes->get('tagId'), FILTER_VALIDATE_INT);

        if ($this->tags->delete($tagId)) {
            return $this->json(['success' => Translation::get(key: 'ad_tag_delete_success')], Response::HTTP_OK);
        }

        return $this->json(['error' => Translation::get(key: 'ad_tag_delete_error')], Response::HTTP_BAD_REQUEST);
    }

    /**
     * Ensures the user holds the FAQ edit right without category or language restriction.
     *
     * A tag is a global record shared by FAQs of every category and language: renaming or
     * deleting it changes all of them. An editor whose right is limited to some categories or
     * languages would thereby alter FAQs outside that scope, so only an unrestricted right
     * may manage tags.
     *
     * @throws ForbiddenException
     */
    private function userMayManageTags(): void
    {
        $scope = $this->currentUser->perm->getScopeForRight(
            $this->currentUser->getUserId(),
            PermissionType::FAQ_EDIT->value,
        );

        if (!$scope->isUnrestricted()) {
            throw new ForbiddenException(
                message: 'Managing tags requires the FAQ edit right without category or language restriction.',
            );
        }
    }
}
