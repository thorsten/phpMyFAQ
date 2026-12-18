<?php

declare(strict_types=1);

namespace phpMyFAQ\Security\Fixtures;

use phpMyFAQ\Security\Attribute\SuperAdmin;
use Symfony\Component\HttpFoundation\Request;

final class SuperAdminFixtureController
{
    #[SuperAdmin]
    public function manage(Request $request): string
    {
        return 'managed';
    }
}
