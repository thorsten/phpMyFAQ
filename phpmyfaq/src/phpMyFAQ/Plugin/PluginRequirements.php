<?php

/**
 * The checks a plugin lifecycle transition makes before any code of the plugin runs.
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

/**
 * Each method returns null when the check passes, or the refused outcome.
 */
final readonly class PluginRequirements
{
    public function __construct(
        private PluginRepository $repository,
        private PluginIntegrityCheck $integrity,
        private PluginDirectory $directory,
        private string $phpMyFaqVersion,
    ) {
    }

    /**
     * The name must not be stored yet, and no stored plugin may have the same slug: the slug
     * prefixes settings, rights, migration records and routes.
     */
    public function refuseIfInstalled(PluginManifest $manifest): ?LifecycleOutcome
    {
        if ($this->repository->find($manifest->name) instanceof InstalledPlugin) {
            return LifecycleOutcome::refused(LifecycleStep::State, sprintf(
                'Plugin "%s" is already installed.',
                $manifest->name,
            ));
        }

        $other = $this->repository->findBySlug($manifest->slug());
        if ($other instanceof InstalledPlugin) {
            return LifecycleOutcome::refused(LifecycleStep::State, sprintf(
                'Plugin "%s" cannot be installed next to "%s": both would use the identifier "%s" for their settings, rights and routes.',
                $manifest->name,
                $other->name,
                $manifest->slug(),
            ));
        }

        return null;
    }

    public function refuseIfNotNewer(PluginManifest $manifest, InstalledPlugin $installed): ?LifecycleOutcome
    {
        if ($manifest->version === $installed->version) {
            return LifecycleOutcome::refused(LifecycleStep::State, sprintf(
                'Plugin "%s" is already at version %s.',
                $manifest->name,
                $installed->version,
            ));
        }

        if (version_compare($manifest->version, $installed->version, operator: '<')) {
            return LifecycleOutcome::refused(LifecycleStep::State, sprintf(
                'The files of plugin "%s" are version %s, which is older than the installed version %s. A plugin cannot be downgraded.',
                $manifest->name,
                $manifest->version,
                $installed->version,
            ));
        }

        return null;
    }

    /**
     * The checks that have to pass before any code of the plugin is included.
     */
    public function refuseBeforeLoading(PluginManifest $manifest, bool $requireActive): ?LifecycleOutcome
    {
        $integrity = $this->integrity->verify($manifest);
        if (!$integrity->passed()) {
            return LifecycleOutcome::refused(LifecycleStep::Integrity, $this->describeViolations(
                $manifest,
                $integrity,
            ));
        }

        if (!$manifest->supports($this->phpMyFaqVersion)) {
            return LifecycleOutcome::refused(LifecycleStep::Compatibility, sprintf(
                'Plugin "%s" %s requires phpMyFAQ %s; this installation runs %s.',
                $manifest->name,
                $manifest->version,
                $manifest->phpMyFaqRange,
                $this->phpMyFaqVersion,
            ));
        }

        foreach ($manifest->requires as $requiredName => $constraint) {
            $problem = $this->problemWithRequirement($requiredName, $constraint, $requireActive);
            if ($problem !== null) {
                return LifecycleOutcome::refused(LifecycleStep::Dependencies, sprintf(
                    'Plugin "%s" requires plugin "%s" %s, %s.',
                    $manifest->name,
                    $requiredName,
                    $constraint,
                    $problem,
                ));
            }
        }

        return null;
    }

    public function describeViolations(PluginManifest $manifest, IntegrityResult $integrity): string
    {
        return sprintf(
            'The files of plugin "%s" do not match its plugin.json: %s.',
            $manifest->name,
            implode('; ', $integrity->violations()),
        );
    }

    /**
     * Refuses when another installed plugin names this one in its "requires".
     */
    public function refuseIfRequired(string $name, string $action): ?LifecycleOutcome
    {
        $dependants = [];
        foreach ($this->repository->all() as $other) {
            if ($other->name === $name) {
                continue;
            }

            $manifest = $this->directory->manifest($other->name);
            if ($manifest instanceof PluginManifest && array_key_exists($name, $manifest->requires)) {
                $dependants[] = $other->name;
            }
        }

        if ($dependants === []) {
            return null;
        }

        return LifecycleOutcome::refused(LifecycleStep::Dependants, sprintf(
            'Plugin "%s" cannot be %s while these installed plugins require it: %s. Uninstall them first.',
            $name,
            $action,
            implode(', ', $dependants),
        ));
    }

    private function problemWithRequirement(string $requiredName, string $constraint, bool $requireActive): ?string
    {
        $required = $this->repository->find($requiredName);

        return match (true) {
            !$required instanceof InstalledPlugin => 'which is not installed',
            !VersionConstraint::fromString($constraint)->isSatisfiedBy($required->version) => sprintf(
                'but version %s is installed',
                $required->version,
            ),
            $requireActive && $required->state !== PluginState::Active => 'which is not active',
            default => null,
        };
    }
}
