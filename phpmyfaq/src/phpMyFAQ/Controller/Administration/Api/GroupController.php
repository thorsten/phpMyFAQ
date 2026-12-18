<?php

/**
 * The Admin Group Controller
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
 * @since     2023-10-27
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Administration\Category;
use phpMyFAQ\Category\Order;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Enums\AdminLogType;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Filter;
use phpMyFAQ\Helper\LanguageHelper;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Security\Delegation\DelegationVerdict;
use phpMyFAQ\Security\Delegation\Refusal;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class GroupController extends AbstractAdministrationApiController
{
    /**
     * @throws Exception
     */
    #[Route(path: 'group/groups', name: 'admin.api.group.groups', methods: ['GET'])]
    #[IsGranted(
        PermissionType::USER_ADD,
        PermissionType::USER_EDIT,
        PermissionType::USER_DELETE,
        PermissionType::GROUP_EDIT,
    )]
    public function listGroups(): JsonResponse
    {
        $currentUser = CurrentUser::getCurrentUser($this->configuration);

        $groups = [];
        $permission = $currentUser->perm;
        if ($permission instanceof MediumPermission) {
            foreach ($permission->getAllGroups($currentUser) as $groupId) {
                $data = $permission->getGroupData((int) $groupId);
                $groups[] = [
                    'group_id' => (int) ($data['group_id'] ?? 0),
                    'name' => (string) ($data['name'] ?? ''),
                ];
            }
        }

        return $this->json($groups, Response::HTTP_OK);
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'group/users', name: 'admin.api.group.users', methods: ['GET'])]
    #[IsGranted(
        PermissionType::USER_ADD,
        PermissionType::USER_EDIT,
        PermissionType::USER_DELETE,
        PermissionType::GROUP_EDIT,
    )]
    public function listUsers(): JsonResponse
    {
        // A non-SuperAdmin cannot add a SuperAdmin or protected account to a group, so neither is
        // offered. The acting user is captured before any account is loaded below.
        $delegator = $this->delegator();

        $currentUser = CurrentUser::getCurrentUser($this->configuration);

        $users = [];
        foreach ($currentUser->getAllUsers(true, false) as $singleUser) {
            // An account that does not load would otherwise be listed as the account loaded before it.
            if (!$currentUser->getUserById($singleUser, true)) {
                continue;
            }

            if (!$this->userRights()->mayTouchAccount($delegator, $currentUser)->isAllowed()) {
                continue;
            }

            $users[] = [
                'user_id' => $currentUser->getUserId(),
                'login' => $currentUser->getLogin(),
            ];
        }

        return $this->json($users, Response::HTTP_OK);
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'group/data/{groupId}', name: 'admin.api.group.data', methods: ['GET'])]
    #[IsGranted(
        PermissionType::USER_ADD,
        PermissionType::USER_EDIT,
        PermissionType::USER_DELETE,
        PermissionType::GROUP_EDIT,
    )]
    public function groupData(Request $request): JsonResponse
    {
        $currentUser = CurrentUser::getCurrentUser($this->configuration);

        $groupId = (int) $request->attributes->get('groupId');

        if (!$currentUser->perm instanceof MediumPermission) {
            return $this->json(['error' => 'Group permissions are not enabled.'], Response::HTTP_BAD_REQUEST);
        }

        return $this->json($currentUser->perm->getGroupData($groupId), Response::HTTP_OK);
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'group/members/{groupId}', name: 'admin.api.group.members', methods: ['GET'])]
    #[IsGranted(
        PermissionType::USER_ADD,
        PermissionType::USER_EDIT,
        PermissionType::USER_DELETE,
        PermissionType::GROUP_EDIT,
    )]
    public function listMembers(Request $request): JsonResponse
    {
        $currentUser = CurrentUser::getCurrentUser($this->configuration);

        $groupId = (int) $request->attributes->get('groupId');

        if (!$currentUser->perm instanceof MediumPermission) {
            return $this->json(['error' => 'Group permissions are not enabled.'], Response::HTTP_BAD_REQUEST);
        }

        // The acting user is captured before any account is loaded below.
        $delegator = $this->delegator();

        // The list stays complete, SuperAdmin and protected members included: the client sends it
        // back on save, and a member left out here would be removed from the group. Whether the
        // acting user may take a member out is said per member instead.
        $members = [];
        foreach ($currentUser->perm->getGroupMembers($groupId) as $groupMember) {
            // A member that does not load would otherwise be listed as the account loaded before it.
            if (!$currentUser->getUserById((int) $groupMember, true)) {
                continue;
            }

            $members[] = [
                'user_id' => $currentUser->getUserId(),
                'login' => $currentUser->getLogin(),
                'removable' => $this->userRights()->mayTouchAccount($delegator, $currentUser)->isAllowed(),
            ];
        }

        return $this->json($members, Response::HTTP_OK);
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'group/permissions/{groupId}', name: 'admin.api.group.permissions', methods: ['GET'])]
    #[IsGranted(
        PermissionType::USER_ADD,
        PermissionType::USER_EDIT,
        PermissionType::USER_DELETE,
        PermissionType::GROUP_EDIT,
    )]
    public function listPermissions(Request $request): JsonResponse
    {
        $currentUser = CurrentUser::getCurrentUser($this->configuration);

        $groupId = (int) $request->attributes->get('groupId');

        if (!$currentUser->perm instanceof MediumPermission) {
            return $this->json(['error' => 'Group permissions are not enabled.'], Response::HTTP_BAD_REQUEST);
        }

        return $this->json($currentUser->perm->getGroupRights($groupId), Response::HTTP_OK);
    }

    /**
     * @throws Exception
     */
    #[Route(
        path: 'group/category-restrictions/{groupId}',
        name: 'admin.api.group.category-restrictions',
        methods: ['GET'],
    )]
    #[IsGranted(
        PermissionType::USER_ADD,
        PermissionType::USER_EDIT,
        PermissionType::USER_DELETE,
        PermissionType::GROUP_EDIT,
    )]
    public function listCategoryRestrictions(Request $request): JsonResponse
    {
        $currentUser = CurrentUser::getCurrentUser($this->configuration);

        $groupId = (int) $request->attributes->get('groupId');

        if (!$currentUser->perm instanceof MediumPermission) {
            return $this->json(new \stdClass(), Response::HTTP_OK);
        }

        $restrictions = $currentUser->perm->getAllCategoryRestrictions($groupId);

        return $this->json($restrictions === [] ? new \stdClass() : $restrictions, Response::HTTP_OK);
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'group/category-restrictions', name: 'admin.api.group.category-restrictions.save', methods: ['POST'])]
    #[IsGranted(
        PermissionType::USER_ADD,
        PermissionType::USER_EDIT,
        PermissionType::USER_DELETE,
        PermissionType::GROUP_EDIT,
    )]
    public function saveCategoryRestrictions(Request $request): JsonResponse
    {
        $currentUser = CurrentUser::getCurrentUser($this->configuration);

        $permission = $currentUser->perm;
        if (!$permission instanceof MediumPermission) {
            return $this->json(['error' => 'Group permissions are not enabled.'], Response::HTTP_BAD_REQUEST);
        }

        $data = $this->decodeJsonArray($request);
        if ($data === null) {
            return $this->json(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
        }

        if (!Token::getInstance($this->session)->verifyToken(
            'save-category-restrictions',
            (string) ($data['csrfToken'] ?? ''),
        )) {
            return $this->json(['error' => 'Invalid CSRF token.'], Response::HTTP_FORBIDDEN);
        }

        $groupId = (int) ($data['groupId'] ?? 0);
        $rightId = (int) ($data['rightId'] ?? 0);

        if ($groupId <= 0 || $rightId <= 0) {
            return $this->json(['error' => 'Invalid group or right ID.'], Response::HTTP_BAD_REQUEST);
        }

        $rawCategoryIds = $data['categoryIds'] ?? [];
        if (!is_array($rawCategoryIds)) {
            return $this->json(['error' => 'categoryIds must be an array.'], Response::HTTP_BAD_REQUEST);
        }

        $categoryIds = array_values(array_unique(array_filter(
            array_map(intval(...), $rawCategoryIds),
            static fn(int $id): bool => $id > 0,
        )));

        // An empty set means "unrestricted". Dropping every invalid ID would silently
        // turn a narrowing request into a grant, so refuse it instead.
        if ($rawCategoryIds !== [] && $categoryIds === []) {
            return $this->json([
                'error' => Translation::get(key: 'ad_category_restrictions_no_category'),
            ], Response::HTTP_BAD_REQUEST);
        }

        // The delegation service judges the save: a right the group holds by what the save
        // changes, a right it does not hold yet as a hand-out of the scope submitted.
        $storedCategoryIds = $permission->getCategoryRestrictions($groupId, $rightId);

        $outcome = $this->groupRights()->restrictGroupRightToCategories(
            $this->delegator(),
            $groupId,
            $rightId,
            $categoryIds,
        );
        // Only a scope refusal is answered with the restrictions that stay; every other refusal,
        // an unknown group with leftover rows among them, keeps its own answer.
        if (
            $outcome->isRefused()
            && $categoryIds === []
            && $storedCategoryIds !== []
            && $this->exceedsScope($outcome->verdict())
        ) {
            return $this->storedRestrictionsStay(
                'ad_category_restrictions_kept',
                $permission,
                $rightId,
                $this->categoryNames($storedCategoryIds),
            );
        }

        if ($outcome->isRefused()) {
            return $this->refusalResponse(
                $outcome->verdict(),
                'Group permissions are not enabled.',
                Translation::getString(key: 'msgNoPermission'),
            );
        }

        if ($outcome->isFailed()) {
            return $this->json([
                'error' => 'Failed to save category restrictions.',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $this->json(['success' => true], Response::HTTP_OK);
    }

    /**
     * @throws Exception
     */
    #[Route(
        path: 'group/language-restrictions/{groupId}',
        name: 'admin.api.group.language-restrictions',
        methods: ['GET'],
    )]
    #[IsGranted(
        PermissionType::USER_ADD,
        PermissionType::USER_EDIT,
        PermissionType::USER_DELETE,
        PermissionType::GROUP_EDIT,
    )]
    public function listLanguageRestrictions(Request $request): JsonResponse
    {
        $currentUser = CurrentUser::getCurrentUser($this->configuration);

        $groupId = (int) $request->attributes->get('groupId');

        if (!$currentUser->perm instanceof MediumPermission) {
            return $this->json(new \stdClass(), Response::HTTP_OK);
        }

        $restrictions = $currentUser->perm->getAllLanguageRestrictions($groupId);

        return $this->json($restrictions === [] ? new \stdClass() : $restrictions, Response::HTTP_OK);
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'group/language-restrictions', name: 'admin.api.group.language-restrictions.save', methods: ['POST'])]
    #[IsGranted(
        PermissionType::USER_ADD,
        PermissionType::USER_EDIT,
        PermissionType::USER_DELETE,
        PermissionType::GROUP_EDIT,
    )]
    public function saveLanguageRestrictions(Request $request): JsonResponse
    {
        $currentUser = CurrentUser::getCurrentUser($this->configuration);

        $permission = $currentUser->perm;
        if (!$permission instanceof MediumPermission) {
            return $this->json(['error' => 'Group permissions are not enabled.'], Response::HTTP_BAD_REQUEST);
        }

        $data = $this->decodeJsonArray($request);
        if ($data === null) {
            return $this->json(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
        }

        if (!Token::getInstance($this->session)->verifyToken(
            'save-language-restrictions',
            (string) ($data['csrfToken'] ?? ''),
        )) {
            return $this->json(['error' => 'Invalid CSRF token.'], Response::HTTP_FORBIDDEN);
        }

        $groupId = (int) ($data['groupId'] ?? 0);
        $rightId = (int) ($data['rightId'] ?? 0);

        if ($groupId <= 0 || $rightId <= 0) {
            return $this->json(['error' => 'Invalid group or right ID.'], Response::HTTP_BAD_REQUEST);
        }

        $rawLanguages = $data['languages'] ?? [];
        if (!is_array($rawLanguages)) {
            return $this->json(['error' => 'languages must be an array.'], Response::HTTP_BAD_REQUEST);
        }

        // The supported-language lookup folds the case of the code, so "en" and "EN" both pass the
        // filter and are two distinct rows for one language. That hits the primary key of the
        // restriction table and rolls the replace back, leaving the restriction unsaved. Lower case
        // is also the form the stored code has to be in: the permission check compares it strictly
        // against the request language, and the admin list builds its checkboxes from the lower
        // case keys of the supported codes.
        $languages = array_values(array_unique(array_filter(
            array_map(static fn(mixed $language): string => strtolower((string) $language), $rawLanguages),
            Language::isASupportedLanguage(...),
        )));

        // An empty set means "unrestricted". Dropping every unsupported code would
        // silently turn a narrowing request into a grant, so refuse it instead.
        if ($rawLanguages !== [] && $languages === []) {
            return $this->json([
                'error' => Translation::get(key: 'ad_language_restrictions_no_language'),
            ], Response::HTTP_BAD_REQUEST);
        }

        // The delegation service judges the save: a right the group holds by what the save
        // changes, a right it does not hold yet as a hand-out of the scope submitted.
        $storedLanguages = $permission->getLanguageRestrictions($groupId, $rightId);

        $outcome = $this->groupRights()->restrictGroupRightToLanguages(
            $this->delegator(),
            $groupId,
            $rightId,
            $languages,
        );
        // Only a scope refusal is answered with the restrictions that stay; every other refusal,
        // an unknown group with leftover rows among them, keeps its own answer.
        if (
            $outcome->isRefused()
            && $languages === []
            && $storedLanguages !== []
            && $this->exceedsScope($outcome->verdict())
        ) {
            return $this->storedRestrictionsStay(
                'ad_language_restrictions_kept',
                $permission,
                $rightId,
                $this->languageNames($storedLanguages),
            );
        }

        if ($outcome->isRefused()) {
            return $this->refusalResponse(
                $outcome->verdict(),
                'Group permissions are not enabled.',
                Translation::getString(key: 'msgNoPermission'),
            );
        }

        if ($outcome->isFailed()) {
            return $this->json([
                'error' => 'Failed to save language restrictions.',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $this->json(['success' => true], Response::HTTP_OK);
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'group/languages', name: 'admin.api.group.languages', methods: ['GET'])]
    #[IsGranted(
        PermissionType::USER_ADD,
        PermissionType::USER_EDIT,
        PermissionType::USER_DELETE,
        PermissionType::GROUP_EDIT,
    )]
    public function listLanguages(): JsonResponse
    {
        $languages = [];
        foreach (LanguageHelper::getAvailableLanguages() as $code => $label) {
            $languages[] = ['code' => $code, 'label' => $label];
        }

        return $this->json($languages, Response::HTTP_OK);
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'group/update', name: 'admin.api.group.update', methods: ['POST'])]
    #[IsGranted(PermissionType::GROUP_EDIT)]
    public function updateGroup(Request $request): JsonResponse
    {
        $data = $this->decodeJsonArray($request);
        if ($data === null) {
            return $this->json(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
        }

        if (!Token::getInstance($this->session)->verifyToken('update-group', (string) ($data['csrfToken'] ?? ''))) {
            return $this->json(['error' => 'Invalid CSRF token.'], Response::HTTP_FORBIDDEN);
        }

        $groupId = (int) ($data['groupId'] ?? 0);
        if ($groupId <= 0) {
            return $this->json(['error' => 'Invalid group ID.'], Response::HTTP_BAD_REQUEST);
        }

        $name = Filter::filterVar($data['name'] ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        if (trim($name) === '') {
            return $this->json(['error' => Translation::get('ad_group_error_noName')], Response::HTTP_BAD_REQUEST);
        }

        $groupData = [
            'name' => $name,
            'description' => Filter::filterVar($data['description'] ?? '', FILTER_SANITIZE_SPECIAL_CHARS, ''),
            'auto_join' => (bool) ($data['autoJoin'] ?? false),
        ];

        // Enabling auto-join makes every newly registered user inherit this group's rights and the
        // name decides which group directory logins join, so the delegation service lets a
        // non-SuperAdmin change a group only when they hold its rights.
        $outcome = $this->groupRights()->changeGroup($this->delegator(), $groupId, $groupData);
        if ($outcome->isRefused()) {
            [$unsupportedError, $forbiddenError] = $groupData['auto_join']
                ? [
                    'Cannot enable auto-join without group permission support.',
                    'Cannot enable auto-join on a group whose rights you do not hold.',
                ]
                : [
                    'Cannot change a group without group permission support.',
                    'Cannot change a group whose rights you do not hold.',
                ];

            return $this->refusalResponse($outcome->verdict(), $unsupportedError, $forbiddenError);
        }

        if ($outcome->isFailed()) {
            return $this->json(['error' => Translation::get('ad_msg_mysqlerr')], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $currentUser = CurrentUser::getCurrentUser($this->configuration);

        $this->adminLog?->log($this->currentUser, AdminLogType::GROUP_EDIT->value . ':' . $groupId);

        return $this->json([
            'success' => sprintf(
                '%s %s %s',
                Translation::getString('ad_msg_savedsuc_1'),
                $currentUser->perm instanceof MediumPermission ? $currentUser->perm->getGroupName($groupId) : '',
                Translation::getString('ad_msg_savedsuc_2'),
            ),
        ], Response::HTTP_OK);
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'group/members', name: 'admin.api.group.members.update', methods: ['POST'])]
    #[IsGranted(PermissionType::GROUP_EDIT)]
    public function updateMembers(Request $request): JsonResponse
    {
        $data = $this->decodeJsonArray($request);
        if ($data === null) {
            return $this->json(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
        }

        if (!Token::getInstance($this->session)->verifyToken(
            'update-group-members',
            (string) ($data['csrfToken'] ?? ''),
        )) {
            return $this->json(['error' => 'Invalid CSRF token.'], Response::HTTP_FORBIDDEN);
        }

        $groupId = (int) ($data['groupId'] ?? 0);
        if ($groupId <= 0) {
            return $this->json(['error' => 'Invalid group ID.'], Response::HTTP_BAD_REQUEST);
        }

        $rawMemberIds = $data['memberIds'] ?? [];
        if (!is_array($rawMemberIds)) {
            return $this->json(['error' => 'memberIds must be an array.'], Response::HTTP_BAD_REQUEST);
        }

        // A duplicated id would hit the primary key of the membership table and fail the save.
        $memberIds = array_values(array_unique(array_filter(
            array_map(intval(...), $rawMemberIds),
            static fn(int $id): bool => $id > 0,
        )));

        $outcome = $this->groupRights()->replaceGroupMembers($this->delegator(), $groupId, $memberIds);
        if ($outcome->isRefused()) {
            return $this->refusalResponse(
                $outcome->verdict(),
                'Cannot manage group membership without group permission support.',
                'Cannot manage a group whose rights you do not hold.',
            );
        }

        // A save that failed after it started writing changed the members all the same, so it is
        // logged as incomplete; one that failed before its first write changed nothing.
        if ($outcome->isFailed()) {
            if ($outcome->mayHaveWritten()) {
                $this->adminLog?->log(
                    $this->currentUser,
                    AdminLogType::GROUP_EDIT->value . ' (members, incomplete):' . $groupId,
                );
            }

            return $this->json(['error' => Translation::get('ad_msg_mysqlerr')], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $currentUser = CurrentUser::getCurrentUser($this->configuration);

        $this->adminLog?->log($this->currentUser, AdminLogType::GROUP_EDIT->value . ' (members):' . $groupId);

        return $this->json([
            'success' => sprintf(
                '%s %s %s',
                Translation::getString('ad_msg_savedsuc_1'),
                $currentUser->perm instanceof MediumPermission ? $currentUser->perm->getGroupName($groupId) : '',
                Translation::getString('ad_msg_savedsuc_2'),
            ),
        ], Response::HTTP_OK);
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'group/permissions', name: 'admin.api.group.permissions.update', methods: ['POST'])]
    #[IsGranted(PermissionType::GROUP_EDIT)]
    public function updatePermissions(Request $request): JsonResponse
    {
        $data = $this->decodeJsonArray($request);
        if ($data === null) {
            return $this->json(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
        }

        if (!Token::getInstance($this->session)->verifyToken(
            'update-group-permissions',
            (string) ($data['csrfToken'] ?? ''),
        )) {
            return $this->json(['error' => 'Invalid CSRF token.'], Response::HTTP_FORBIDDEN);
        }

        $groupId = (int) ($data['groupId'] ?? 0);
        if ($groupId <= 0) {
            return $this->json(['error' => 'Invalid group ID.'], Response::HTTP_BAD_REQUEST);
        }

        /** @var mixed $rawRightIds */
        $rawRightIds = $data['rightIds'] ?? [];
        if (!is_array($rawRightIds)) {
            return $this->json(['error' => 'rightIds must be an array.'], Response::HTTP_BAD_REQUEST);
        }

        // A right listed twice would hit the primary key of the group-right table and fail the save.
        $rightIds = array_values(array_unique(array_filter(
            array_map(intval(...), $rawRightIds),
            static fn(int $id): bool => $id > 0,
        )));

        $outcome = $this->groupRights()->replaceGroupRights($this->delegator(), $groupId, $rightIds);
        if ($outcome->isRefused()) {
            return $this->refusalResponse(
                $outcome->verdict(),
                'Cannot change group permissions without group permission support.',
                'Cannot change the permissions of a group whose rights you do not hold.',
            );
        }

        // A save that failed after it started writing changed the rights all the same, so it is
        // logged as incomplete; one that failed before its first write changed nothing.
        if ($outcome->isFailed()) {
            if ($outcome->mayHaveWritten()) {
                $this->adminLog?->log(
                    $this->currentUser,
                    AdminLogType::GROUP_CHANGE_PERMISSIONS->value . ' (incomplete):' . $groupId,
                );
            }

            return $this->json(['error' => Translation::get('ad_msg_mysqlerr')], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $currentUser = CurrentUser::getCurrentUser($this->configuration);

        $this->adminLog?->log($this->currentUser, AdminLogType::GROUP_CHANGE_PERMISSIONS->value . ':' . $groupId);

        return $this->json([
            'success' => sprintf(
                '%s %s %s',
                Translation::getString('ad_msg_savedsuc_1'),
                $currentUser->perm instanceof MediumPermission ? $currentUser->perm->getGroupName($groupId) : '',
                Translation::getString('ad_msg_savedsuc_2'),
            ),
        ], Response::HTTP_OK);
    }

    /**
     * The answer to a refused delegation. The two messages name what the endpoint was about to do.
     */
    private function refusalResponse(
        DelegationVerdict $verdict,
        string $unsupportedError,
        string $forbiddenError,
    ): JsonResponse {
        return match ($verdict->refusal()) {
            Refusal::GroupsDisabled => $this->json([
                'error' => 'Group permissions are not enabled.',
            ], Response::HTTP_BAD_REQUEST),
            Refusal::GroupUnknown => $this->json([
                'error' => Translation::get(key: 'ad_group_error_unknown'),
            ], Response::HTTP_BAD_REQUEST),
            Refusal::AccountUnknown => $this->json([
                'error' => Translation::get(key: 'ad_user_error_noId'),
            ], Response::HTTP_BAD_REQUEST),
            Refusal::GroupSupportMissing => $this->json(['error' => $unsupportedError], Response::HTTP_FORBIDDEN),
            Refusal::RightNotHeld => $this->json([
                'error' => 'Cannot grant a right you do not hold.',
            ], Response::HTTP_FORBIDDEN),
            Refusal::SeparateGrants => $this->json([
                'error' => sprintf(
                    'Cannot grant right %d: you hold it in different scopes through separate grants.',
                    (int) $verdict->rightId(),
                ),
            ], Response::HTTP_FORBIDDEN),
            Refusal::ChangeExceedsScope => $this->json([
                'error' => Translation::get(key: 'ad_permission_scope_exceeded'),
            ], Response::HTTP_FORBIDDEN),
            Refusal::HandOutExceedsScope, Refusal::TargetPrivileged => $this->json([
                'error' => Translation::get(key: 'msgNoPermission'),
            ], Response::HTTP_FORBIDDEN),
            default => $this->json(['error' => $forbiddenError], Response::HTTP_FORBIDDEN),
        };
    }

    /**
     * Whether a refusal is about the acting user's scope, the only case in which stored
     * restrictions that may not be cleared are worth naming.
     */
    private function exceedsScope(DelegationVerdict $verdict): bool
    {
        return in_array($verdict->refusal(), [Refusal::HandOutExceedsScope, Refusal::ChangeExceedsScope], strict: true);
    }

    /**
     * Names the categories in the language of the administration; a category without a
     * translation in that language is named by its ID.
     *
     * @param array<int> $categoryIds
     * @return array<string>
     */
    private function categoryNames(array $categoryIds): array
    {
        $category = new Category($this->configuration);
        $category->setLanguage($this->configuration->getLanguage()->getLanguage());
        $categories = $category->loadCategories();

        return array_map(
            static fn(int $categoryId): string => (string) ($categories[$categoryId]['name'] ?? '#' . $categoryId),
            $categoryIds,
        );
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'group/delete', name: 'admin.api.group.delete', methods: ['POST'])]
    #[IsGranted(PermissionType::GROUP_DELETE)]
    public function deleteGroup(Request $request): JsonResponse
    {
        /** @var mixed $data */
        $data = $this->decodeJsonArray($request);
        if ($data === null) {
            return $this->json(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
        }

        if (!Token::getInstance($this->session)->verifyToken('delete-group', (string) ($data['csrfToken'] ?? ''))) {
            return $this->json(['error' => 'Invalid CSRF token.'], Response::HTTP_FORBIDDEN);
        }

        $groupId = (int) ($data['groupId'] ?? 0);
        if ($groupId <= 0) {
            return $this->json(['error' => 'Invalid group ID.'], Response::HTTP_BAD_REQUEST);
        }

        $outcome = $this->groupRights()->deleteGroup($this->delegator(), $groupId);
        if ($outcome->isRefused()) {
            return $this->refusalResponse(
                $outcome->verdict(),
                'Cannot delete a group without group permission support.',
                'Cannot delete a group whose rights you do not hold.',
            );
        }

        // A deletion that failed while deleting cannot tell whether a step before the failing one
        // removed something, so it is logged as incomplete; one that failed before its first write
        // removed nothing.
        if ($outcome->isFailed()) {
            if ($outcome->mayHaveWritten()) {
                $this->adminLog?->log(
                    $this->currentUser,
                    AdminLogType::GROUP_DELETE->value . ' (incomplete):' . $groupId,
                );
            }

            return $this->json([
                'error' => Translation::get('ad_group_error_delete'),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $this->adminLog?->log($this->currentUser, AdminLogType::GROUP_DELETE->value . ':' . $groupId);

        return $this->json(['success' => Translation::get('ad_group_deleted')], Response::HTTP_OK);
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'group/categories', name: 'admin.api.group.categories', methods: ['GET'])]
    #[IsGranted(
        PermissionType::USER_ADD,
        PermissionType::USER_EDIT,
        PermissionType::USER_DELETE,
        PermissionType::GROUP_EDIT,
    )]
    public function listCategories(): JsonResponse
    {
        $category = new Category($this->configuration);
        // Restrict to the current UI language — loadCategories() would
        // otherwise return every translation of each category, with an
        // arbitrary one winning the per-id overwrite.
        $category->setLanguage($this->configuration->getLanguage()->getLanguage());

        // Depth-first tree order with nesting levels, sibling order taken
        // from the stored category order (same as the category overview page).
        $orderedCategories = new Order($this->configuration)->getOrderedFlatList($category->loadCategories());

        $categories = array_map(static fn(array $cat): array => [
            'id' => $cat['id'],
            'name' => $cat['name'],
            'parent_id' => $cat['parent_id'],
            'level' => $cat['level'],
        ], $orderedCategories);

        return $this->json($categories, Response::HTTP_OK);
    }
}
