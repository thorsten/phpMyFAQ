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
use phpMyFAQ\Permission\RightGrant;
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

/* @mago-expect lint:cyclomatic-complexity - each endpoint validates its payload and the acting user's scope inline; split planned with the admin API rework */
/* @mago-expect lint:kan-defect - permission-level guards on every endpoint raise the score; split planned with the admin API rework */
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
        $currentUser = CurrentUser::getCurrentUser($this->configuration);

        $users = [];
        foreach ($currentUser->getAllUsers(true, false) as $singleUser) {
            $currentUser->getUserById($singleUser, true);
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

        $members = [];
        foreach ($currentUser->perm->getGroupMembers($groupId) as $groupMember) {
            $currentUser->getUserById((int) $groupMember, true);
            $members[] = [
                'user_id' => $currentUser->getUserId(),
                'login' => $currentUser->getLogin(),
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

        $outcome = $this->rightsDelegation()->restrictGroupRightToCategories(
            $this->delegator(),
            $groupId,
            $rightId,
            $categoryIds,
        );
        if ($outcome->isRefused() && $categoryIds === [] && $storedCategoryIds !== []) {
            return $this->storedRestrictionsStay(
                'ad_category_restrictions_kept',
                $permission,
                $rightId,
                $this->categoryNames($storedCategoryIds),
            );
        }

        if ($outcome->isRefused()) {
            return $this->refusalResponse($outcome->verdict(), '', '');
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

        $languages = array_values(array_filter(
            array_map(strval(...), $rawLanguages),
            Language::isASupportedLanguage(...),
        ));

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

        $outcome = $this->rightsDelegation()->restrictGroupRightToLanguages(
            $this->delegator(),
            $groupId,
            $rightId,
            $languages,
        );
        if ($outcome->isRefused() && $languages === [] && $storedLanguages !== []) {
            return $this->storedRestrictionsStay(
                'ad_language_restrictions_kept',
                $permission,
                $rightId,
                $this->languageNames($storedLanguages),
            );
        }

        if ($outcome->isRefused()) {
            return $this->refusalResponse($outcome->verdict(), '', '');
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

        $autoJoin = (bool) ($data['autoJoin'] ?? false);

        // Enabling auto-join makes every newly registered user inherit this group's rights,
        // so a non-SuperAdmin may only enable it on a group whose rights they fully hold
        // (same escalation rule as membership management, fail closed).
        if ($autoJoin) {
            $denied = $this->denyUnlessGroupRightsHeld(
                $groupId,
                'Cannot enable auto-join without group permission support.',
                'Cannot enable auto-join on a group whose rights you do not hold.',
            );
            if ($denied instanceof JsonResponse) {
                return $denied;
            }
        }

        $currentUser = CurrentUser::getCurrentUser($this->configuration);
        if (!$currentUser->perm instanceof MediumPermission) {
            return $this->json(['error' => 'Group permissions are not enabled.'], Response::HTTP_BAD_REQUEST);
        }

        $groupData = [
            'name' => $name,
            'description' => Filter::filterVar($data['description'] ?? '', FILTER_SANITIZE_SPECIAL_CHARS, ''),
            'auto_join' => $autoJoin,
        ];

        if (!$currentUser->perm->changeGroup($groupId, $groupData)) {
            return $this->json(['error' => Translation::get('ad_msg_mysqlerr')], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $this->adminLog?->log($this->currentUser, AdminLogType::GROUP_EDIT->value . ':' . $groupId);

        return $this->json([
            'success' => sprintf(
                '%s %s %s',
                Translation::getString('ad_msg_savedsuc_1'),
                $currentUser->perm->getGroupName($groupId),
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

        $memberIds = array_values(array_filter(
            array_map(intval(...), $rawMemberIds),
            static fn(int $id): bool => $id > 0,
        ));

        // A non-SuperAdmin may only manage membership of a group whose rights they fully hold
        // themselves, in at least the language and category scope the group holds them in.
        // Otherwise an administrator with the delegable GROUP_EDIT right could join themselves
        // (or anyone else) to a privileged group and inherit rights, or a wider scope for a
        // right, they do not possess (privilege escalation via group membership inheritance).
        $denied = $this->denyUnlessGroupRightsHeld(
            $groupId,
            'Cannot manage group membership without group permission support.',
            'Cannot manage a group whose rights you do not hold.',
        );
        if ($denied instanceof JsonResponse) {
            return $denied;
        }

        $currentUser = CurrentUser::getCurrentUser($this->configuration);
        if (!$currentUser->perm instanceof MediumPermission) {
            return $this->json(['error' => 'Group permissions are not enabled.'], Response::HTTP_BAD_REQUEST);
        }

        if (!$currentUser->perm->removeAllUsersFromGroup($groupId)) {
            return $this->json(['error' => Translation::get('ad_msg_mysqlerr')], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $failed = false;
        foreach ($memberIds as $memberId) {
            if ($currentUser->perm->addToGroup($memberId, $groupId)) {
                continue;
            }

            $failed = true;
        }

        if ($failed) {
            return $this->json(['error' => Translation::get('ad_msg_mysqlerr')], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $this->adminLog?->log($this->currentUser, AdminLogType::GROUP_EDIT->value . ' (members):' . $groupId);

        return $this->json([
            'success' => sprintf(
                '%s %s %s',
                Translation::getString('ad_msg_savedsuc_1'),
                $currentUser->perm->getGroupName($groupId),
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

        $rightIds = array_values(array_filter(
            array_map(intval(...), $rawRightIds),
            static fn(int $id): bool => $id > 0,
        ));

        $outcome = $this->rightsDelegation()->replaceGroupRights($this->delegator(), $groupId, $rightIds);
        if ($outcome->isRefused()) {
            return $this->refusalResponse(
                $outcome->verdict(),
                'Cannot change group permissions without group permission support.',
                'Cannot change the permissions of a group whose rights you do not hold.',
            );
        }

        if ($outcome->isFailed()) {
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
     * Denies replacing the group's rights unless the acting user may, and returns null when the
     * save may proceed.
     *
     * A non-SuperAdmin may only edit a group whose rights they all hold themselves. The scope is
     * judged per right: one the group keeps is left as it is, so it may exceed the acting user's
     * scope, while one the save takes away must be held in at least the language and category
     * scope the group holds it in - nobody revokes what they could not grant.
     *
     * @param array<int> $heldRightIds  the rights the group holds now
     * @param array<int> $rightIds      the rights the group is to hold
     * @throws Exception
     */
    private function denyUnlessGroupRightsMayBeReplaced(
        int $groupId,
        array $heldRightIds,
        array $rightIds,
    ): ?JsonResponse {
        if ($this->currentUser->isSuperAdmin()) {
            return null;
        }

        // Fail closed: if the permission backend cannot enumerate group rights, we cannot prove
        // the acting user holds them, so the operation must be denied rather than allowed.
        $actingPermission = $this->currentUser->perm;
        if (!$actingPermission instanceof MediumPermission) {
            return $this->json([
                'error' => 'Cannot change group permissions without group permission support.',
            ], Response::HTTP_FORBIDDEN);
        }

        $actingUserId = $this->currentUser->getUserId();
        foreach ($heldRightIds as $heldRightId) {
            if (!$actingPermission->hasPermission($actingUserId, $heldRightId)) {
                return $this->json([
                    'error' => 'Cannot change the permissions of a group whose rights you do not hold.',
                ], Response::HTTP_FORBIDDEN);
            }
        }

        foreach (array_diff($heldRightIds, $rightIds) as $revokedRightId) {
            if (!$this->holdsGroupRightInFullScope($actingPermission, $groupId, $revokedRightId)) {
                return $this->json([
                    'error' => Translation::get(key: 'ad_permission_scope_exceeded'),
                ], Response::HTTP_FORBIDDEN);
            }
        }

        return null;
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
            Refusal::HandOutExceedsScope => $this->json([
                'error' => Translation::get(key: 'msgNoPermission'),
            ], Response::HTTP_FORBIDDEN),
            default => $this->json(['error' => $forbiddenError], Response::HTTP_FORBIDDEN),
        };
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
     * Whether the acting user may replace the grant a group holds a right in by another one:
     * everything the change adds or takes away must lie within their own scope.
     *
     * @throws Exception
     */
    private function mayChangeGrant(int $rightId, RightGrant $held, RightGrant $submitted): bool
    {
        return (
            $this->currentUser->isSuperAdmin()
            || $this->currentUser
                ->perm
                ->getScopeForRight($this->currentUser->getUserId(), $rightId)
                ->coversChange($held, $submitted)
        );
    }

    /**
     * Returns the languages a newly granted group right must be restricted to, null meaning
     * unrestricted, and the languages a right the group keeps is put back with. Restriction rows
     * that exist are kept. A non-SuperAdmin whose own grant is restricted (a non-null scope) can
     * only hand a right out within that scope: the stored restriction is narrowed to the
     * languages they hold, and an unrestricted or disjoint restriction becomes exactly their
     * own scope. An empty own scope stays empty, so the right is not granted at all.
     *
     * @param array<string> $existingLanguages
     * @param array<string>|null $ownLanguages
     * @return array<string>|null
     */
    private function languageScopeForRegrant(array $existingLanguages, ?array $ownLanguages): ?array
    {
        if ($ownLanguages === null) {
            return $existingLanguages === [] ? null : $existingLanguages;
        }

        $languages = array_values(array_intersect($existingLanguages, $ownLanguages));

        return $languages === [] ? $ownLanguages : $languages;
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

        // A non-SuperAdmin may only delete a group whose rights they fully hold themselves, in at
        // least the language and category scope the group holds them in. Deleting a group destroys
        // the rights, memberships and restrictions it carries, so without this an administrator
        // holding the delegable GROUP_DELETE right could tear down privileges they do not possess
        // and could not grant, join or manage through any of the other, privilege-gated endpoints.
        $denied = $this->denyUnlessGroupRightsHeld(
            $groupId,
            'Cannot delete a group without group permission support.',
            'Cannot delete a group whose rights you do not hold.',
        );
        if ($denied instanceof JsonResponse) {
            return $denied;
        }

        $currentUser = CurrentUser::getCurrentUser($this->configuration);
        if (!$currentUser->perm instanceof MediumPermission) {
            return $this->json(['error' => 'Group permissions are not enabled.'], Response::HTTP_BAD_REQUEST);
        }

        if (!$currentUser->perm->deleteGroup($groupId)) {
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
