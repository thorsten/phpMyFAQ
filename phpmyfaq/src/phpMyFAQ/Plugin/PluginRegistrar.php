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

use Closure;
use phpMyFAQ\Scheduler\ScheduledTaskInterface;
use phpMyFAQ\Setup\Migration\MigrationInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Throwable;

/**
 * The only way a plugin extends phpMyFAQ. Every method first checks that plugin.json declares the
 * capability. The registrar only collects; the core wires the result afterwards.
 */
final class PluginRegistrar
{
    /** What a plugin supplies as a service id; the registrar adds the prefix. */
    private const string SERVICE_ID_PATTERN = '/^[A-Za-z_][A-Za-z0-9_.\\\\-]{0,127}$/D';

    /** What follows "plugin.<slug>." in a translation key, route name or task name. */
    private const string NAME_PATTERN = '/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}$/D';

    /** What follows "<slug>:" in a command name. */
    private const string COMMAND_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9:_-]{0,127}$/D';

    /** Set by registrations(): what register() handed over is final. */
    private bool $closed = false;

    /** @var list<MigrationInterface> */
    private array $migrations = [];

    /** @var array<string, PluginPermission> right name => permission */
    private array $permissions = [];

    /** @var array<string, PluginSetting> key => setting */
    private array $settings = [];

    /** @var list<EventSubscriberInterface> */
    private array $subscribers = [];

    /** @var array<string, list<string>> RouteContext value => absolute directories */
    private array $controllerDirectories = [];

    /** @var array<string, Closure> full service id => factory */
    private array $services = [];

    /** @var list<string> */
    private array $templatePaths = [];

    /** @var list<string> */
    private array $stylesheets = [];

    /** @var list<string> */
    private array $scripts = [];

    /** @var list<string> */
    private array $translationDirectories = [];

    /** @var list<AdminNavigationEntry> */
    private array $adminNavigation = [];

    /** @var list<Command> */
    private array $commands = [];

    /** @var array<string, true> every name and alias taken by a command */
    private array $commandNames = [];

    /** @var array<string, ScheduledTaskInterface> task name => task */
    private array $scheduledTasks = [];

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
        $this->open(__FUNCTION__, PluginCapability::Migrations);

        $this->migrations[] = $migration;
    }

    /**
     * @throws PluginException
     */
    public function addPermission(PluginPermission $permission): void
    {
        $this->open(__FUNCTION__, PluginCapability::Permissions);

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
        $this->open(__FUNCTION__, PluginCapability::Settings);

        if (array_key_exists($setting->key, $this->settings)) {
            throw new PluginException(sprintf(
                'Plugin "%s" registers the setting "%s" twice.',
                $this->manifest->name,
                $setting->key,
            ));
        }

        $this->settings[$setting->key] = $setting;
    }

    /**
     * A subscriber of domain events, or, when it implements TemplateExtensionSubscriber, of
     * template extension points. It is stored, not subscribed, and asked for nothing here.
     *
     * @throws UndeclaredCapability
     */
    public function addSubscriber(EventSubscriberInterface $subscriber): void
    {
        $this->open(__FUNCTION__, PluginCapability::Subscribers);

        if (in_array($subscriber, $this->subscribers, strict: true)) {
            throw $this->refused(__FUNCTION__, sprintf('the subscriber %s is already registered', $subscriber::class));
        }

        $this->subscribers[] = $subscriber;
    }

    /**
     * @param string $directory relative to the plugin directory
     * @throws PluginException
     */
    public function addControllers(string $directory, RouteContext $context): void
    {
        $this->open(__FUNCTION__, PluginCapability::Routes);

        $resolved = $this->paths()->directory(__FUNCTION__, $directory);
        foreach ($this->controllerDirectories as $known => $directories) {
            if (in_array($resolved, $directories, strict: true)) {
                throw $this->refused(__FUNCTION__, sprintf(
                    '"%s" is already registered for the context "%s"; a directory belongs to one context',
                    RegistrationRefusal::printable($directory),
                    $known,
                ));
            }
        }

        $this->controllerDirectories[$context->value][] = $resolved;
    }

    /**
     * @param string $id the id without prefix, or the class name of a controller with constructor arguments
     * @param callable $factory builds the service from the plugin services; stored, never called here
     * @throws PluginException
     */
    public function addService(string $id, callable $factory): void
    {
        $this->open(__FUNCTION__, PluginCapability::Services);

        if (preg_match(self::SERVICE_ID_PATTERN, $id) !== 1) {
            throw $this->refused(__FUNCTION__, sprintf(
                'the service id "%s" is invalid; use up to 128 letters, digits, "_", ".", "-" and "\\", starting with a letter or "_"',
                RegistrationRefusal::printable($id),
            ));
        }

        $fullId = $this->prefix() . $id;
        if (array_key_exists($fullId, $this->services)) {
            throw $this->refused(__FUNCTION__, sprintf('the service "%s" is registered twice', $fullId));
        }

        $this->services[$fullId] = Closure::fromCallable($factory);
    }

    /**
     * @param string $directory relative to the plugin directory
     * @throws PluginException
     */
    public function addTemplatePath(string $directory): void
    {
        $this->open(__FUNCTION__, PluginCapability::Templates);

        $this->templatePaths[] = $this->once(
            __FUNCTION__,
            $this->templatePaths,
            $this->paths()->directory(__FUNCTION__, $directory),
            $directory,
        );
    }

    /**
     * @param string $path relative to the plugin directory, ending in ".css"
     * @throws PluginException
     */
    public function addStylesheet(string $path): void
    {
        $this->open(__FUNCTION__, PluginCapability::Assets);

        $this->stylesheets[] = $this->once(
            __FUNCTION__,
            $this->stylesheets,
            $this->paths()->file(__FUNCTION__, $path, '.css'),
            $path,
        );
    }

    /**
     * @param string $path relative to the plugin directory, ending in ".js"
     * @throws PluginException
     */
    public function addScript(string $path): void
    {
        $this->open(__FUNCTION__, PluginCapability::Assets);

        $this->scripts[] = $this->once(
            __FUNCTION__,
            $this->scripts,
            $this->paths()->file(__FUNCTION__, $path, '.js'),
            $path,
        );
    }

    /**
     * @param string $directory relative to the plugin directory, holding language_<code>.php files
     * @throws PluginException
     */
    public function addTranslations(string $directory): void
    {
        $this->open(__FUNCTION__, PluginCapability::Translations);

        $this->translationDirectories[] = $this->once(
            __FUNCTION__,
            $this->translationDirectories,
            $this->paths()->directory(__FUNCTION__, $directory),
            $directory,
        );
    }

    /**
     * @throws PluginException
     */
    public function addAdminNavigation(AdminNavigationEntry $entry): void
    {
        $this->open(__FUNCTION__, PluginCapability::AdminNavigation);

        if ($entry->permission->plugin !== $this->manifest->slug()) {
            throw $this->refused(__FUNCTION__, sprintf(
                'the entry is guarded by "%s", the permission of another plugin',
                RegistrationRefusal::printable($entry->permission->rightName()),
            ));
        }

        if (!$this->isOwnName($entry->labelKey)) {
            throw $this->refused(__FUNCTION__, sprintf(
                'the label "%s" must be a translation key that starts with "%s"',
                RegistrationRefusal::printable($entry->labelKey),
                $this->prefix(),
            ));
        }

        if (!$this->isOwnName($entry->routeName)) {
            throw $this->refused(__FUNCTION__, sprintf(
                'the route name "%s" must start with "%s"',
                RegistrationRefusal::printable($entry->routeName),
                $this->prefix(),
            ));
        }

        $this->adminNavigation[] = $entry;
    }

    /**
     * Reads the name and the aliases of the command, which is all of the plugin's code that runs.
     *
     * @throws PluginException
     */
    public function addCommand(Command $command): void
    {
        $this->open(__FUNCTION__, PluginCapability::Commands);

        try {
            $names = [(string) $command->getName(), ...array_map(strval(...), $command->getAliases())];
        } catch (Throwable $throwable) {
            throw $this->refused(__FUNCTION__, 'the name of the command could not be read', $throwable);
        }

        $prefix = $this->manifest->slug() . ':';
        foreach ($names as $candidate) {
            if (
                !str_starts_with($candidate, $prefix)
                || preg_match(self::COMMAND_PATTERN, substr($candidate, strlen($prefix))) !== 1
            ) {
                throw $this->refused(__FUNCTION__, sprintf(
                    'the command name "%s" must start with "%s" followed by letters, digits, ":", "_" or "-"',
                    RegistrationRefusal::printable($candidate),
                    $prefix,
                ));
            }

            if (array_key_exists($candidate, $this->commandNames)) {
                throw $this->refused(__FUNCTION__, sprintf('the command "%s" is registered twice', $candidate));
            }
        }

        $this->commands[] = $command;
        foreach ($names as $candidate) {
            $this->commandNames[$candidate] = true;
        }
    }

    /**
     * Reads the name of the task, which is all of the plugin's code that runs.
     *
     * @throws PluginException
     */
    public function addScheduledTask(ScheduledTaskInterface $task): void
    {
        $this->open(__FUNCTION__, PluginCapability::ScheduledTasks);

        try {
            $name = $task->getName();
        } catch (Throwable $throwable) {
            throw $this->refused(__FUNCTION__, 'the name of the scheduled task could not be read', $throwable);
        }

        if (!$this->isOwnName($name)) {
            throw $this->refused(__FUNCTION__, sprintf(
                'the scheduled task "%s" must have a name that starts with "%s"',
                RegistrationRefusal::printable($name),
                $this->prefix(),
            ));
        }

        if (array_key_exists($name, $this->scheduledTasks)) {
            throw $this->refused(__FUNCTION__, sprintf('the scheduled task "%s" is registered twice', $name));
        }

        $this->scheduledTasks[$name] = $task;
    }

    public function registrations(): PluginRegistrations
    {
        $this->closed = true;

        return new PluginRegistrations(
            $this->manifest,
            migrations: $this->migrations,
            settings: array_values($this->settings),
            permissions: array_values($this->permissions),
            subscribers: $this->subscribers,
            controllerDirectories: $this->controllerDirectories,
            services: $this->services,
            templatePaths: $this->templatePaths,
            stylesheets: $this->stylesheets,
            scripts: $this->scripts,
            translationDirectories: $this->translationDirectories,
            adminNavigation: $this->adminNavigation,
            commands: $this->commands,
            scheduledTasks: array_values($this->scheduledTasks),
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

    /**
     * @throws PluginException when the capability is not declared or the registrations were taken
     */
    private function open(string $method, PluginCapability $capability): void
    {
        $this->guard($capability);

        if ($this->closed) {
            throw $this->refused($method, 'registrations are closed once register() has returned');
        }
    }

    /**
     * @param list<string> $known
     * @return string the resolved value, unchanged
     * @throws PluginException
     */
    private function once(string $method, array $known, string $resolved, string $given): string
    {
        if (in_array($resolved, $known, strict: true)) {
            throw $this->refused($method, sprintf(
                '"%s" is already registered',
                RegistrationRefusal::printable($given),
            ));
        }

        return $resolved;
    }

    /**
     * The prefix of the identifiers this plugin owns: services, translation keys, route names and
     * scheduled tasks.
     */
    private function prefix(): string
    {
        return 'plugin.' . $this->manifest->slug() . '.';
    }

    /**
     * Whether the name is "plugin.<slug>.<something>" with something made of plain characters.
     */
    private function isOwnName(string $name): bool
    {
        return (
            str_starts_with($name, $this->prefix())
            && preg_match(self::NAME_PATTERN, substr($name, strlen($this->prefix()))) === 1
        );
    }

    private function paths(): PluginPaths
    {
        return new PluginPaths($this->manifest->name, $this->manifest->directory);
    }

    private function refused(string $method, string $what, ?Throwable $previous = null): PluginException
    {
        return RegistrationRefusal::of($this->manifest->name, $method, $what, $previous);
    }
}
