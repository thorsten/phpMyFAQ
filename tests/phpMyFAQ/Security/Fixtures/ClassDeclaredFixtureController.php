<?php

declare(strict_types=1);

namespace phpMyFAQ\Security\Fixtures;

use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Security\Attribute\Authenticated;
use phpMyFAQ\Security\Attribute\IsGranted;

#[Authenticated]
class ClassDeclaredFixtureController
{
    public function inherits(): string
    {
        return 'inherits';
    }

    #[IsGranted(PermissionType::FAQ_EDIT)]
    public function overrides(): string
    {
        return 'overrides';
    }
}
