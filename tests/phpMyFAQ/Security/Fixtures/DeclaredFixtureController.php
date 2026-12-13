<?php

declare(strict_types=1);

namespace phpMyFAQ\Security\Fixtures;

use phpMyFAQ\Enums\ApiKeyScope;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Security\Attribute\ApiCredential;
use phpMyFAQ\Security\Attribute\ApiToken;
use phpMyFAQ\Security\Attribute\Authenticated;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Security\Attribute\IsGrantedAny;
use phpMyFAQ\Security\Attribute\PublicAccess;
use phpMyFAQ\Security\Attribute\SuperAdmin;

/**
 * One method per declaration the access control has to tell apart.
 */
final class DeclaredFixtureController
{
    #[PublicAccess]
    public function open(): string
    {
        return 'open';
    }

    #[Authenticated]
    public function loginOnly(): string
    {
        return 'loginOnly';
    }

    #[IsGranted(PermissionType::FAQ_ADD, PermissionType::FAQ_EDIT)]
    public function needsBoth(): string
    {
        return 'needsBoth';
    }

    #[IsGrantedAny(PermissionType::FAQ_ADD, PermissionType::FAQ_EDIT)]
    public function needsOne(): string
    {
        return 'needsOne';
    }

    #[ApiToken]
    #[IsGranted(PermissionType::BACKUP)]
    public function tokenAndRight(): string
    {
        return 'tokenAndRight';
    }

    #[ApiCredential(ApiKeyScope::FAQ_WRITE)]
    #[IsGranted(PermissionType::FAQ_ADD)]
    public function credentialAndRight(): string
    {
        return 'credentialAndRight';
    }

    public function undeclared(): string
    {
        return 'undeclared';
    }

    #[PublicAccess]
    #[Authenticated]
    public function twoAccessAttributes(): string
    {
        return 'twoAccessAttributes';
    }

    #[ApiToken]
    #[ApiCredential(ApiKeyScope::FAQ_WRITE)]
    #[PublicAccess]
    public function twoCredentialAttributes(): string
    {
        return 'twoCredentialAttributes';
    }

    #[ApiToken]
    public function credentialWithoutAccess(): string
    {
        return 'credentialWithoutAccess';
    }

    #[IsGranted]
    public function grantWithoutRight(): string
    {
        return 'grantWithoutRight';
    }

    #[SuperAdmin]
    public function superAdminOnly(): string
    {
        return 'superAdminOnly';
    }

    #[SuperAdmin]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function superAdminAndRight(): string
    {
        return 'superAdminAndRight';
    }

    #[SuperAdmin]
    #[PublicAccess]
    public function superAdminAndPublic(): string
    {
        return 'superAdminAndPublic';
    }
}
