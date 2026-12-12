<?php

declare(strict_types=1);

/**
 * The abstract Administration API controller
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
 * @since     2026-01-06
 */

namespace phpMyFAQ\Controller\Administration\Api;

use Override;
use phpMyFAQ\Administration\AdminLog;
use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Language\LanguageCodes;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Security\Delegation\Delegator;
use phpMyFAQ\Security\Delegation\GroupRightsDelegation;
use phpMyFAQ\Security\Delegation\UserRightsDelegation;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

abstract class AbstractAdministrationApiController extends AbstractController
{
    protected AdminLog $adminLog;

    private ?UserRightsDelegation $userRights = null;

    private ?GroupRightsDelegation $groupRights = null;

    #[Override]
    protected function initializeFromContainer(): void
    {
        parent::initializeFromContainer();

        $this->userRights = null;
        $this->groupRights = null;

        $adminLog = $this->container->get(id: 'phpmyfaq.admin.admin-log');
        if (!$adminLog instanceof AdminLog) {
            throw new \LogicException('AdminLog service not found in container.');
        }

        $this->adminLog = $adminLog;
    }

    protected function delegator(): Delegator
    {
        return Delegator::of($this->currentUser);
    }

    protected function userRights(): UserRightsDelegation
    {
        return $this->userRights ??= new UserRightsDelegation();
    }

    protected function groupRights(): GroupRightsDelegation
    {
        return $this->groupRights ??= new GroupRightsDelegation(
            $this->configuration,
            CurrentUser::getCurrentUser($this->configuration)->perm,
        );
    }

    /**
     * The refusal for an empty restriction list the acting user may not write while the right
     * still has restrictions stored: an empty list means "unrestricted". Unticking a right keeps
     * its restrictions, so the restriction panels submit exactly that for it. The message names
     * the right and what stays stored.
     *
     * @param array<string> $storedRestrictions Names of the categories or languages that stay
     */
    protected function storedRestrictionsStay(
        string $messageKey,
        PermissionInterface $permission,
        int $rightId,
        array $storedRestrictions,
    ): JsonResponse {
        $rightName = (string) ($permission->getRightData($rightId)['name'] ?? '');
        $translationKey = 'permission::' . $rightName;

        return $this->json([
            'error' => sprintf(
                Translation::getString($messageKey),
                Translation::has($translationKey) ? Translation::getString($translationKey) : $rightName,
                implode(', ', $storedRestrictions),
            ),
        ], Response::HTTP_FORBIDDEN);
    }

    /**
     * @param array<string> $languageCodes
     * @return array<string>
     */
    protected function languageNames(array $languageCodes): array
    {
        return array_map(static fn(string $code): string => LanguageCodes::get($code) ?? $code, $languageCodes);
    }

    /**
     * Restricts the group's right to the languages and categories the acting user holds it in,
     * so a delegated grant never exceeds the granter's own scope. A null scope means the acting
     * user is unrestricted in that dimension and the group's restrictions are left alone; an
     * empty scope means the right is not held at all and cannot be granted.
     *
     * @param array<string>|null $ownLanguages
     * @param array<int|string>|null $ownCategories
     */
    protected function restrictGroupRightToScope(
        MediumPermission $permission,
        int $groupId,
        int $rightId,
        ?array $ownLanguages,
        ?array $ownCategories,
    ): bool {
        if ($ownLanguages !== null) {
            if ($ownLanguages === [] || !$permission->setLanguageRestrictions($groupId, $rightId, $ownLanguages)) {
                return false;
            }
        }

        if ($ownCategories !== null) {
            $ownCategories = array_map(intval(...), $ownCategories);
            if ($ownCategories === [] || !$permission->setCategoryRestrictions($groupId, $rightId, $ownCategories)) {
                return false;
            }
        }

        return true;
    }
}
