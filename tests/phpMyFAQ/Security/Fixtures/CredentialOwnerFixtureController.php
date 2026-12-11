<?php

declare(strict_types=1);

namespace phpMyFAQ\Security\Fixtures;

use phpMyFAQ\Enums\ApiKeyScope;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Security\ActsForApiCredentialOwner;
use phpMyFAQ\Security\Attribute\ApiCredential;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\User\CurrentUser;
use Symfony\Component\HttpFoundation\Request;

final class CredentialOwnerFixtureController implements ActsForApiCredentialOwner
{
    public ?ApiKeyScope $requestedScope = null;

    public function __construct(
        private readonly CurrentUser $owner,
    ) {
    }

    public function actAsApiCredentialOwner(Request $request, ApiKeyScope $scope): CurrentUser
    {
        $this->requestedScope = $scope;

        return $this->owner;
    }

    #[ApiCredential(ApiKeyScope::FAQ_WRITE)]
    #[IsGranted(PermissionType::FAQ_ADD)]
    public function create(): string
    {
        return 'create';
    }
}
