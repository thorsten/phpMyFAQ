<?php

declare(strict_types=1);

namespace phpMyFAQ\Security\Fixtures;

use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Plugin\PluginPermission;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Security\Attribute\IsGrantedAny;

/**
 * Routes guarded by the right of a plugin.
 */
final class PluginRightFixtureController
{
    #[IsGranted(new PluginPermission('demo-plugin', 'manage'))]
    public function needsPluginRight(): string
    {
        return 'needsPluginRight';
    }

    #[IsGranted(PermissionType::FAQ_ADD, new PluginPermission('demo-plugin', 'manage'))]
    public function needsCoreAndPluginRight(): string
    {
        return 'needsCoreAndPluginRight';
    }

    #[IsGrantedAny(PermissionType::FAQ_ADD, new PluginPermission('demo-plugin', 'manage'))]
    public function needsCoreOrPluginRight(): string
    {
        return 'needsCoreOrPluginRight';
    }
}
