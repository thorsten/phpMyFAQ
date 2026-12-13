<?php

/**
 * Collects what a plugin adds to phpMyFAQ.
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
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use phpMyFAQ\Setup\Migration\MigrationInterface;

/**
 * The only way a plugin extends phpMyFAQ. Every method first checks that plugin.json declares the
 * capability. The registrar only collects; the core wires the result afterwards.
 */
final class PluginRegistrar
{
    /** @var list<MigrationInterface> */
    private array $migrations = [];

    /** @var array<string, PluginPermission> right name => permission */
    private array $permissions = [];

    /** @var array<string, PluginSetting> key => setting */
    private array $settings = [];

    public function __construct(
        private readonly PluginManifest $manifest,
        private readonly PluginContext $context,
    ) {
    }

    /**
     * The settings, the logger and the directory of the plugin, for what it builds in register().
     */
    public function context(): PluginContext
    {
        return $this->context;
    }

    /**
     * @throws UndeclaredCapability
     */
    public function addMigration(MigrationInterface $migration): void
    {
        $this->guard(PluginCapability::Migrations);

        $this->migrations[] = $migration;
    }

    /**
     * @throws PluginException
     */
    public function addPermission(PluginPermission $permission): void
    {
        $this->guard(PluginCapability::Permissions);

        if ($permission->plugin !== $this->manifest->slug()) {
            throw new PluginException(sprintf(
                'Plugin "%s" may only add permissions of its own ("plugin.%s.<key>"), not "%s".',
                $this->manifest->name,
                $this->manifest->slug(),
                $permission->rightName(),
            ));
        }

        if (array_key_exists($permission->rightName(), $this->permissions)) {
            throw new PluginException(sprintf(
                'Plugin "%s" registers the permission "%s" twice.',
                $this->manifest->name,
                $permission->rightName(),
            ));
        }

        $this->permissions[$permission->rightName()] = $permission;
    }

    /**
     * @throws PluginException
     */
    public function addSetting(PluginSetting $setting): void
    {
        $this->guard(PluginCapability::Settings);

        if (array_key_exists($setting->key, $this->settings)) {
            throw new PluginException(sprintf(
                'Plugin "%s" registers the setting "%s" twice.',
                $this->manifest->name,
                $setting->key,
            ));
        }

        $this->settings[$setting->key] = $setting;
    }

    public function registrations(): PluginRegistrations
    {
        return new PluginRegistrations(
            $this->manifest,
            migrations: $this->migrations,
            settings: array_values($this->settings),
            permissions: array_values($this->permissions),
        );
    }

    /**
     * @throws UndeclaredCapability
     */
    private function guard(PluginCapability $capability): void
    {
        if ($this->manifest->declares($capability)) {
            return;
        }

        throw new UndeclaredCapability(sprintf(
            'Plugin "%s" registers something that needs the capability "%s", but its plugin.json does not declare that capability. Add "%s" to "capabilities".',
            $this->manifest->name,
            $capability->value,
            $capability->value,
        ));
    }
}
