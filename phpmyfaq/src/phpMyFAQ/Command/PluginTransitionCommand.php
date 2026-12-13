<?php

/**
 * Console command for one plugin lifecycle transition.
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

namespace phpMyFAQ\Command;

use Closure;
use phpMyFAQ\Configuration;
use phpMyFAQ\Plugin\InstalledPlugin;
use phpMyFAQ\Plugin\LifecycleStep;
use phpMyFAQ\Plugin\PluginLifecycleActions;
use phpMyFAQ\Plugin\PluginManifest;
use phpMyFAQ\Plugin\PluginRegistryUnreadable;
use phpMyFAQ\Plugin\PluginRepository;
use phpMyFAQ\Plugin\PluginState;
use phpMyFAQ\Plugin\PluginTransition;
use phpMyFAQ\Plugin\Refusal;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Registered once per transition: phpmyfaq:plugin:install, :activate, :deactivate, :update and
 * :uninstall. The console is the way back when a plugin breaks the web interface, so no active
 * plugin is loaded before a transition runs; plugin code runs only inside the operation asked for.
 */
final class PluginTransitionCommand extends Command
{
    /**
     * @param Closure(): PluginLifecycleActions $lifecycleActions resolved when the command runs, so
     *                                                           that a failure to build it only fails this command
     * @param Closure(): Configuration $configuration resolved when the command runs; its logger
     *                                                records the transition
     */
    public function __construct(
        private readonly PluginTransition $transition,
        private readonly Closure $lifecycleActions,
        private readonly Closure $configuration,
    ) {
        parent::__construct('phpmyfaq:plugin:' . $transition->value);
    }

    protected function configure(): void
    {
        $this->setDescription($this->transition->description());
        $this->addArgument(
            name: 'name',
            mode: InputArgument::REQUIRED,
            description: 'The name of the plugin, which is the name of its directory in content/plugins',
        );

        if ($this->transition === PluginTransition::Uninstall) {
            $this->addOption(
                name: 'force',
                shortcut: null,
                mode: InputOption::VALUE_NONE,
                description: 'Uninstall without asking for confirmation',
            );
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $symfonyStyle = new SymfonyStyle($input, $output);
        $errors = $symfonyStyle->getErrorStyle();
        /** @var mixed $name */
        $name = $input->getArgument('name');
        $name = is_string($name) ? $name : '';

        if (preg_match(PluginManifest::NAME_PATTERN, $name) !== 1) {
            $errors->error(sprintf(
                '"%s" is not a valid plugin name. A name starts with a capital letter and has letters and digits only.',
                $name,
            ));
            return Command::FAILURE;
        }

        if (!$this->isConfirmed($input, $symfonyStyle, $name)) {
            return Command::FAILURE;
        }

        try {
            $configuration = ($this->configuration)();
            $repository = new PluginRepository($configuration);
            $before = $this->stored($repository, $name);
            $outcome = $this->transition->apply(($this->lifecycleActions)(), $name, 'Deactivated on the command line.');
            $after = $this->stored($repository, $name);
        } catch (Throwable $throwable) {
            $errors->error(sprintf('Plugin "%s" could not be handled: %s', $name, $throwable->getMessage()));
            return Command::FAILURE;
        }

        $refusal = $outcome->refusal();
        // Nobody is logged in on the console, so the admin log has no entry for this transition
        $configuration->getLogger()->notice('Plugin transition on the console.', [
            'plugin' => $name,
            'transition' => $this->transition->value,
            'versionBefore' => $before instanceof InstalledPlugin ? $before->version : null,
            'versionAfter' => $after instanceof InstalledPlugin ? $after->version : null,
            'outcome' => $refusal === null ? 'done' : 'refused',
            'step' => $refusal?->step->value,
            'detail' => $refusal?->detail,
        ]);

        if ($refusal !== null) {
            $errors->error($this->refusalMessage($name, $refusal, $before, $after));
            return Command::FAILURE;
        }

        $symfonyStyle->success(sprintf('Plugin "%s": %s done.', $name, $this->transition->value));

        return Command::SUCCESS;
    }

    /**
     * The row of the plugin, or the reason it cannot be read. A refused transition may have
     * changed the stored state, so the state is read again instead of being inferred.
     */
    private function stored(PluginRepository $repository, string $name): InstalledPlugin|PluginRegistryUnreadable|null
    {
        try {
            return $repository->find($name);
        } catch (PluginRegistryUnreadable $pluginRegistryUnreadable) {
            return $pluginRegistryUnreadable;
        }
    }

    /**
     * The message goes through SymfonyStyle::error(), which escapes console formatting tags: a
     * refusal detail can contain paths and text taken from plugin.json or from plugin code.
     */
    private function refusalMessage(
        string $name,
        Refusal $refusal,
        InstalledPlugin|PluginRegistryUnreadable|null $before,
        InstalledPlugin|PluginRegistryUnreadable|null $after,
    ): string {
        $message = sprintf(
            'Plugin "%s": %s refused at step "%s". %s',
            $name,
            $this->transition->value,
            $refusal->step->value,
            $refusal->detail,
        );

        if ($before instanceof PluginRegistryUnreadable || $after instanceof PluginRegistryUnreadable) {
            return $message . ' The plugin registry (table faqplugins) could not be read, so the state is unknown.';
        }

        $stateBefore = $before?->state;
        $stateAfter = $after?->state;
        if ($stateBefore === $stateAfter || !$after instanceof InstalledPlugin) {
            return $message;
        }

        if (
            $this->transition === PluginTransition::Deactivate
            && $stateAfter === PluginState::Deactivated
            && in_array($refusal->step, [LifecycleStep::Integrity, LifecycleStep::Hook], strict: true)
        ) {
            return sprintf(
                'Plugin "%s" is deactivated, but its hook was not run (refused at step "%s"). %s',
                $name,
                $refusal->step->value,
                $refusal->detail,
            );
        }

        return sprintf(
            '%s The stored state of the plugin changed anyway: it is now %s.',
            $message,
            $after->state->value,
        );
    }

    /**
     * Uninstalling removes tables, settings, permissions and files and cannot be undone.
     */
    private function isConfirmed(InputInterface $input, SymfonyStyle $symfonyStyle, string $name): bool
    {
        if ($this->transition !== PluginTransition::Uninstall || $input->getOption('force') === true) {
            return true;
        }

        if (!$input->isInteractive()) {
            $symfonyStyle
                ->getErrorStyle()
                ->error(
                    'Uninstalling removes the tables, settings and files of the plugin. Pass --force to do that without confirmation.',
                );
            return false;
        }

        $symfonyStyle->writeln(sprintf(
            'Uninstalling "%s" reverts its migrations (its tables), deletes its settings and permissions and removes its directory.',
            $name,
        ));
        $confirmed = $symfonyStyle->confirm(sprintf('Uninstall plugin "%s"? This cannot be undone.', $name), false);
        if (!$confirmed) {
            $symfonyStyle->getErrorStyle()->warning('Nothing was changed.');
        }

        return $confirmed;
    }
}
