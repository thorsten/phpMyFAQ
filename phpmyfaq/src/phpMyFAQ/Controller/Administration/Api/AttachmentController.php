<?php

/**
 * The Admin Attachment Controller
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
 * @since     2023-10-26
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Administration\Faq as AdminFaq;
use phpMyFAQ\Attachment\ActiveContentDenyList;
use phpMyFAQ\Attachment\AttachmentException;
use phpMyFAQ\Attachment\AttachmentFactory;
use phpMyFAQ\Attachment\Filename;
use phpMyFAQ\Attachment\Filesystem\File\FileException;
use phpMyFAQ\Category;
use phpMyFAQ\Category\Relation;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Enums\AdminLogType;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Faq\FaqRepository;
use phpMyFAQ\Filter;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use Symfony\Component\HttpFoundation\File\Exception\FileNotFoundException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class AttachmentController extends AbstractAdministrationApiController
{
    /**
     * @throws \Exception
     */
    #[Route(path: 'content/attachments', name: 'admin.api.content.attachments', methods: ['DELETE'])]
    public function delete(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::ATTACHMENT_DELETE);

        $deleteData = $this->getJsonObject($request);
        try {
            if (!$this->verifySessionCsrfToken('delete-attachment', (string) ($deleteData->csrf ?? ''))) {
                return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
            }

            $attId = Filter::filterVar($deleteData->attId ?? null, FILTER_VALIDATE_INT);
            if (!$attId) {
                return $this->json(['error' => 'Invalid attachment ID'], Response::HTTP_BAD_REQUEST);
            }

            $attId = (int) $attId;
            $attachment = AttachmentFactory::create($attId);
            $this->userHasPermissionForFaq(
                PermissionType::ATTACHMENT_DELETE,
                $attachment->getRecordId(),
                $attachment->getRecordLang(),
            );

            if ($attachment->delete()) {
                $this->adminLog->log($this->currentUser, AdminLogType::ATTACHMENT_DELETE->value . ':' . $attId);

                return $this->json(['success' => Translation::get(key: 'msgAttachmentsDeleted')], Response::HTTP_OK);
            }

            return $this->json(['error' => Translation::get(key: 'ad_att_delfail')], Response::HTTP_BAD_REQUEST);
        } catch (AttachmentException $attachmentException) {
            $result = ['error' => $attachmentException->getMessage()];
            return $this->json($result, Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * @throws \Exception
     */
    #[Route(path: 'content/attachments/refresh', name: 'admin.api.content.attachments.refresh', methods: ['POST'])]
    public function refresh(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::ATTACHMENT_DELETE);

        $dataToCheck = $this->getJsonObject($request);
        try {
            if (!$this->verifySessionCsrfToken('refresh-attachment', (string) ($dataToCheck->csrf ?? ''))) {
                return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
            }

            $attId = Filter::filterVar($dataToCheck->attId ?? null, FILTER_VALIDATE_INT);
            if (!$attId) {
                return $this->json(['error' => 'Invalid attachment ID'], Response::HTTP_BAD_REQUEST);
            }

            $attId = (int) $attId;
            $attachment = AttachmentFactory::create($attId);
            $this->userHasPermissionForFaq(
                PermissionType::ATTACHMENT_DELETE,
                $attachment->getRecordId(),
                $attachment->getRecordLang(),
            );

            $result = [
                'success' => Translation::get(key: 'msgAdminAttachmentRefreshed'),
                'delete' => false,
            ];
            if (!$attachment->isStorageOk()) {
                $attachment->deleteMeta();
                $result = ['success' => Translation::get(key: 'ad_att_delsuc'), 'delete' => true];
            }

            return $this->json($result, Response::HTTP_OK);
        } catch (AttachmentException $attachmentException) {
            $result = ['error' => $attachmentException->getMessage()];
            return $this->json($result, Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * @throws AttachmentException
     * @throws FileException
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: 'content/attachments/upload', name: 'admin.api.content.attachments.upload', methods: ['POST'])]
    public function upload(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::ATTACHMENT_ADD);

        $csrfToken = (string) Filter::filterVar(
            $request->request->get('pmf-csrf-token'),
            FILTER_SANITIZE_SPECIAL_CHARS,
        );
        if (!$this->verifySessionCsrfToken('upload-attachment', $csrfToken)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $files = $request->files->get('filesToUpload');

        if (!$files) {
            return $this->json(['error' => Translation::get(key: 'msgNoImagesForUpload')], Response::HTTP_BAD_REQUEST);
        }

        $files = is_array($files) ? $files : [$files];

        // Validate every file and the target FAQ before anything is written, so a
        // rejected request never leaves a partial set of attachments behind.
        /** @var array<array-key, UploadedFile> $validatedFiles */
        $validatedFiles = [];
        foreach ($files as $index => $file) {
            if (!$file instanceof UploadedFile) {
                return $this->json([
                    'error' => Translation::get(key: 'msgNoImagesForUpload'),
                ], Response::HTTP_BAD_REQUEST);
            }

            if (
                !$file->isValid()
                || (int) $file->getSize() > (int) $this->configuration->get(item: 'records.maxAttachmentSize')
            ) {
                return $this->json(['error' => Translation::get(key: 'msgImageTooLarge')], Response::HTTP_BAD_REQUEST);
            }

            // Executable and active content is refused by extension and by the detected MIME type
            $deniedReason = ActiveContentDenyList::deniedReason($file->getClientOriginalName(), $file->getMimeType());
            if ($deniedReason !== null) {
                return $this->json([
                    'error' => sprintf(Translation::getString(key: 'msgAttachmentTypeNotAllowed'), $deniedReason),
                ], Response::HTTP_BAD_REQUEST);
            }

            $validatedFiles[$index] = $file;
        }

        $recordId = Filter::filterVar($request->request->get('record_id'), FILTER_VALIDATE_INT);

        if ($recordId === null) {
            return $this->json([
                'error' => Translation::get(key: 'msgNoImagesForUpload'),
            ], Response::HTTP_BAD_REQUEST);
        }

        $recordId = (int) $recordId;
        $recordLang = Filter::filterVar($request->request->get('record_lang'), FILTER_SANITIZE_SPECIAL_CHARS, '');

        $this->userHasPermissionForFaq(PermissionType::ATTACHMENT_ADD, $recordId, $recordLang);

        $uploadedFiles = [];
        $customFileNames = $request->request->all('customFileNames');

        foreach ($validatedFiles as $index => $file) {
            $attachment = AttachmentFactory::create();
            $attachment->setRecordId($recordId);
            $attachment->setRecordLang($recordLang);
            try {
                $customFileName = array_key_exists($index, $customFileNames) ? $customFileNames[$index] : null;
                $filename = Filename::compose(
                    $file->getClientOriginalName(),
                    is_string($customFileName) ? $customFileName : null,
                );
                if (!$attachment->save($file->getPathname(), $filename)) {
                    return $this->json([
                        'error' => Translation::get('msgImageCouldNotBeUploaded'),
                    ], Response::HTTP_INTERNAL_SERVER_ERROR);
                }
            } catch (AttachmentException|FileNotFoundException $exception) {
                return $this->json(['error' => $exception->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
            }

            $uploadedFiles[] = [
                'attachmentId' => $attachment->getId(),
                'fileName' => $attachment->getFilename(),
                'faqId' => $request->request->get('record_id'),
                'faqLanguage' => $request->request->get('record_lang'),
            ];
        }

        if ($uploadedFiles !== []) {
            $attachmentIds = array_column($uploadedFiles, 'attachmentId');
            $this->adminLog->log(
                $this->currentUser,
                AdminLogType::ATTACHMENT_ADD->value . ':' . implode(',', $attachmentIds),
            );
        }

        return $this->json($uploadedFiles, Response::HTTP_OK);
    }

    /**
     * Attachments inherit the authorization scope of the FAQ they belong to: the global
     * attachment right alone must not let a category- or language-restricted editor touch
     * files of FAQs outside the categories assigned to their group, nor let anyone touch
     * files of an FAQ the record ACL hides from them unless they may edit that FAQ.
     *
     * @throws UnauthorizedHttpException|ForbiddenException|Exception
     */
    private function userHasPermissionForFaq(PermissionType $permissionType, int $faqId, string $faqLanguage): void
    {
        $categoryRelation = new Relation(
            $this->configuration,
            new Category($this->configuration, [], withPermission: false),
        );
        $categoryIds = array_keys($categoryRelation->getCategories($faqId, $faqLanguage));

        $this->userHasPermissionForCategoriesInLanguage($permissionType, $categoryIds, $faqLanguage);

        if ($this->recordAclAdmitsUser($faqId)) {
            return;
        }

        // The record ACL says who may read an FAQ; whether the user may edit it is decided by
        // the category and language scope of the edit right.
        $this->userHasPermission(PermissionType::FAQ_EDIT);
        $this->userHasPermissionForCategoriesInLanguage(PermissionType::FAQ_EDIT, $categoryIds, $faqLanguage);
    }

    /**
     * An FAQ that does not exist has no record ACL to honour: the editor uploads attachments
     * for a new FAQ before it is saved, and attachments of a deleted FAQ must stay removable.
     */
    private function recordAclAdmitsUser(int $faqId): bool
    {
        if (!new FaqRepository($this->configuration)->exists($faqId)) {
            return true;
        }

        [$currentUserId, $currentGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

        return new AdminFaq($this->configuration)->isPermittedByRecordAcl($faqId, $currentUserId, $currentGroups);
    }
}
