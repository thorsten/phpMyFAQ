<?php

declare(strict_types=1);

namespace phpMyFAQ\Security\Delegation;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

#[CoversNothing]
final class DelegationContractTest extends TestCase
{
    private const array PERMISSION_WRITES = [
        'grantUserRight',
        'refuseAllUserRights',
        'setUserLanguageRestrictions',
        'grantGroupRight',
        'refuseAllGroupRights',
        'setCategoryRestrictions',
        'setLanguageRestrictions',
        'addToGroup',
        'removeFromGroup',
        'removeAllUsersFromGroup',
        'changeGroup',
        'deleteGroup',
        'addGroup',
        'addRight',
        'renameRight',
        'autoJoin',
        'removeFromAllGroups',
        'findOrCreateGroupByName',
    ];

    private const array REMOVED_HELPERS = [
        'mayAssignScope',
        'holdsGroupRightInFullScope',
        'denyUnlessGroupRightsHeld',
        'denyUnlessGroupRightsMayBeReplaced',
        'mayChangeGrant',
        'mayChangeLanguageScope',
        'languageScopeForRegrant',
        'actingUserHoldsAllRightsOf',
        'actingUserHoldsAllRightsInScopeOf',
    ];

    /**
     * Calls that are allowed, as "relative/path.php::method", each with its reason. In a file listed
     * here every call of the method has to be made on `$this->groupRights()`.
     */
    private const array ALLOWED = [
        // GroupController::changeGroup() and ::deleteGroup() are the service's own operations of the same name.
        'Administration/Api/GroupController.php::changeGroup',
        'Administration/Api/GroupController.php::deleteGroup',
    ];

    /**
     * Calls left in place for now, as "relative/path.php::method". The unused helper
     * AbstractAdministrationApiController::restrictGroupRightToScope() still writes restrictions
     * on a permission object because AbstractAdministrationApiControllerTest pins it. Delete the
     * helper together with that test, then delete these entries.
     */
    private const array LEGACY = [
        'Administration/Api/AbstractAdministrationApiController.php::setCategoryRestrictions',
        'Administration/Api/AbstractAdministrationApiController.php::setLanguageRestrictions',
    ];

    /**
     * Writes the delegation rule does not judge, as "relative/path.php::method", each with its reason.
     */
    private const array NOT_DELEGATED = [
        // A new group is empty: it holds no right and has no member, so creating it hands out nothing.
        'Administration/GroupController.php::addGroup',
        // Clears the memberships of an account that mayManageAccount() allowed to delete and that is gone.
        'Administration/Api/UserController.php::removeFromAllGroups',
    ];

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function controllerSources(): iterable
    {
        $root = PMF_SRC_DIR . '/phpMyFAQ/Controller';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() === 'php') {
                $relative = substr($file->getPathname(), strlen($root) + 1);
                yield $relative => [$relative, (string) file_get_contents($file->getPathname())];
            }
        }
    }

    #[DataProvider('controllerSources')]
    public function testNoControllerWritesRightsGroupsOrMemberships(string $relative, string $source): void
    {
        foreach (self::PERMISSION_WRITES as $method) {
            if (in_array($relative . '::' . $method, [...self::LEGACY, ...self::NOT_DELEGATED], strict: true)) {
                continue;
            }

            if (in_array($relative . '::' . $method, self::ALLOWED, strict: true)) {
                $calls = preg_match_all('/->\s*' . $method . '\s*\(/', $source);
                $callsOnTheService = preg_match_all('/groupRights\(\)\s*->\s*' . $method . '\s*\(/', $source);
                self::assertSame(
                    $calls,
                    $callsOnTheService,
                    sprintf(
                        '%s calls %s() on something other than GroupRightsDelegation; use $this->groupRights().',
                        $relative,
                        $method,
                    ),
                );
                continue;
            }

            self::assertDoesNotMatchRegularExpression(
                '/->\s*' . $method . '\s*\(/',
                $source,
                sprintf(
                    '%s calls %s(); rights, groups and memberships are written by UserRightsDelegation and GroupRightsDelegation only.',
                    $relative,
                    $method,
                ),
            );
        }
    }

    #[DataProvider('controllerSources')]
    public function testTheOldDelegationHelpersAreGone(string $relative, string $source): void
    {
        foreach (self::REMOVED_HELPERS as $helper) {
            self::assertStringNotContainsString(
                $helper . '(',
                $source,
                sprintf('%s uses %s(), which was replaced by phpMyFAQ\Security\Delegation.', $relative, $helper),
            );
        }
    }

    public function testTheRightsAdministrationDoesNotReadScopesItself(): void
    {
        foreach (['Administration/Api/UserController.php', 'Administration/Api/GroupController.php'] as $relative) {
            self::assertStringNotContainsString(
                'getScopeForRight(',
                (string) file_get_contents(PMF_SRC_DIR . '/phpMyFAQ/Controller/' . $relative),
                $relative . ' reads a right\'s scope; ask UserRightsDelegation or GroupRightsDelegation instead.',
            );
        }
    }
}
