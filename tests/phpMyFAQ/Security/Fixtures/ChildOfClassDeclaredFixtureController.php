<?php

declare(strict_types=1);

namespace phpMyFAQ\Security\Fixtures;

/**
 * Carries no attribute itself; the parent's class-level attribute must not apply.
 */
final class ChildOfClassDeclaredFixtureController extends ClassDeclaredFixtureController
{
    public function ownMethod(): string
    {
        return 'ownMethod';
    }
}
