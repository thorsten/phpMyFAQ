<?php

/**
 * Writes the skeleton of a new plugin: manifest, entry class, subscriber, test and translation.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Command;

use InvalidArgumentException;
use phpMyFAQ\Plugin\InvalidManifest;
use phpMyFAQ\Plugin\PluginFileHashes;
use phpMyFAQ\Plugin\PluginSkeleton;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Filesystem\Filesystem;
use Throwable;

/**
 * Needs no database and loads no plugin, so it is available before the installation. It creates
 * the directory of the plugin itself and writes only below it: the name is limited by
 * PluginManifest::NAME_PATTERN, an existing entry of that name (also a symbolic link, also one that
 * differs only in case) is never touched, and a failure removes what this run created.
 */
#[AsCommand(name: 'phpmyfaq:plugin:create', description: 'Create the skeleton of a new plugin')]
final class PluginCreateCommand extends Command
{
    public function __construct(
        private readonly Filesystem $filesystem,
        private readonly ?string $installedPluginRoot = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('name', InputArgument::REQUIRED, 'Plugin name in upper camel case, e.g. FaqBadges')
            ->addOption(
                name: 'dir',
                shortcut: null,
                mode: InputOption::VALUE_REQUIRED,
                description: 'Plugin directory, defaults to content/plugins of this installation',
            )
            ->addOption(
                name: 'author',
                shortcut: null,
                mode: InputOption::VALUE_REQUIRED,
                description: 'Author written into the manifest',
                default: 'Your name',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $symfonyStyle = new SymfonyStyle($input, $output);
        $name = (string) $input->getArgument('name');

        try {
            $skeleton = PluginSkeleton::forName($name, (string) $input->getOption('author'));
        } catch (InvalidManifest $invalidManifest) {
            $symfonyStyle->error(sprintf(
                '"%s" is not a valid plugin name. Use upper camel case with letters and digits only, for example '
                . '"FaqBadges". %s',
                self::printable($name),
                $invalidManifest->getMessage(),
            ));

            return Command::FAILURE;
        } catch (InvalidArgumentException $invalidArgumentException) {
            $symfonyStyle->error($invalidArgumentException->getMessage());

            return Command::FAILURE;
        }

        $pluginDirectory = $this->pluginDirectory($input);
        if ($pluginDirectory === null) {
            $symfonyStyle->error(sprintf(
                'The plugin directory "%s" does not exist. Pass an existing directory with --dir.',
                self::printable((string) ($input->getOption('dir') ?? '<content directory>/plugins')),
            ));

            return Command::FAILURE;
        }

        try {
            $existing = $this->existingEntry($skeleton->name, $pluginDirectory);
        } catch (RuntimeException $runtimeException) {
            $symfonyStyle->error($runtimeException->getMessage());

            return Command::FAILURE;
        }

        if ($existing !== null) {
            $symfonyStyle->error(sprintf('"%s" already exists. Choose another name or remove it first.', $existing));

            return Command::FAILURE;
        }

        $target = $pluginDirectory . '/' . $skeleton->name;

        try {
            $this->write($skeleton, $target);
        } catch (Throwable $throwable) {
            $symfonyStyle->error(sprintf('The plugin could not be written: %s', $throwable->getMessage()));

            return Command::FAILURE;
        }

        $symfonyStyle->success(sprintf('Plugin "%s" created in %s', $skeleton->name, $target));
        $symfonyStyle->listing([
            'Edit the plugin, then update the file hashes: php bin/console phpmyfaq:plugin:hash ' . $target,
            'Install it: php bin/console phpmyfaq:plugin:install ' . $skeleton->name,
            'Activate it: php bin/console phpmyfaq:plugin:activate ' . $skeleton->name,
        ]);

        return Command::SUCCESS;
    }

    /**
     * The plugin directory of this installation: the one given to the constructor, else
     * content/plugins, or an empty string before the content directory is known.
     */
    private function installedPluginRoot(): string
    {
        if ($this->installedPluginRoot !== null) {
            return $this->installedPluginRoot;
        }

        return defined('PMF_CONTENT_DIR') ? PMF_CONTENT_DIR . '/plugins' : '';
    }

    /**
     * The real path of the directory the plugin goes into, or null when there is none. A symbolic
     * link given as --dir is followed: the caller chose that directory.
     */
    private function pluginDirectory(InputInterface $input): ?string
    {
        /** @var mixed $directory */
        $directory = $input->getOption('dir');
        if (!is_string($directory) || $directory === '') {
            $directory = $this->installedPluginRoot();
        }

        $real = is_dir($directory) ? realpath($directory) : false;

        return $real === false ? null : $real;
    }

    /**
     * The path of an entry that the new plugin would collide with: in the chosen directory and in
     * the plugin directory of this installation, where the bundled plugins live. Names are compared
     * without regard to case, because PHP does so for namespaces and some file systems do for paths;
     * a symbolic link counts, also a dangling one.
     */
    private function existingEntry(string $name, string $pluginDirectory): ?string
    {
        $directories = [$pluginDirectory];
        $installed = realpath($this->installedPluginRoot());
        if ($installed !== false && $installed !== $pluginDirectory) {
            $directories[] = $installed;
        }

        foreach ($directories as $directory) {
            foreach ($this->entriesOf($directory) as $entry) {
                if (strcasecmp($entry, $name) === 0) {
                    return $directory . '/' . $entry;
                }
            }
        }

        return null;
    }

    /**
     * A collision check that cannot read the directory would pass silently, so it is a failure.
     * scandir() either returns false or, under the error handler of phpMyFAQ, throws.
     *
     * @return list<string>
     * @throws RuntimeException
     */
    private function entriesOf(string $directory): array
    {
        set_error_handler(static fn(): bool => true);

        try {
            $entries = scandir($directory);
        } finally {
            restore_error_handler();
        }

        if ($entries === false) {
            throw new RuntimeException(sprintf('The plugin directory "%s" cannot be read.', $directory));
        }

        return $entries;
    }

    /**
     * Creates the directory (never an existing one), writes the files and then plugin.json with
     * their hashes. A failure removes the directory this call created.
     */
    private function write(PluginSkeleton $skeleton, string $target): void
    {
        $this->createDirectory($target);

        try {
            foreach ($skeleton->files() as $path => $content) {
                $this->filesystem->dumpFile($target . '/' . $path, $content);
            }

            // Written last: the files block holds the hashes of the files that are already on disk
            $this->filesystem->dumpFile(
                $target . '/plugin.json',
                $skeleton->manifest(PluginFileHashes::compute($target)),
            );
        } catch (Throwable $throwable) {
            $this->remove($target, $throwable);

            throw $throwable;
        }
    }

    /**
     * mkdir() without recursion fails when the entry exists, so a plugin that appeared since the
     * check is not merged into.
     */
    private function createDirectory(string $directory): void
    {
        $reason = '';
        set_error_handler(static function (int $level, string $message) use (&$reason): bool {
            $reason = $message;

            return true;
        });

        try {
            $created = mkdir($directory, permissions: 0o755);
        } finally {
            restore_error_handler();
        }

        if ($created) {
            return;
        }

        if (file_exists($directory) || is_link($directory)) {
            throw new RuntimeException(sprintf('"%s" already exists.', $directory));
        }

        throw new RuntimeException(sprintf('The directory "%s" cannot be created: %s', $directory, $reason));
    }

    /**
     * @throws RuntimeException when the incomplete directory stays: the caller has to know
     */
    private function remove(string $directory, Throwable $failure): void
    {
        try {
            $this->filesystem->remove($directory);
        } catch (Throwable $removalFailure) {
            throw new RuntimeException(
                sprintf(
                    '%s The incomplete directory "%s" could not be removed (%s); delete it by hand.',
                    $failure->getMessage(),
                    $directory,
                    $removalFailure->getMessage(),
                ),
                previous: $failure,
            );
        }
    }

    /** A value of the command line, safe to print: no control characters, not unbounded. */
    private static function printable(string $text): string
    {
        $printable = (string) preg_replace('/[^\x20-\x7e]/', replacement: '?', subject: $text);

        return strlen($printable) > 80 ? substr($printable, offset: 0, length: 80) . '...' : $printable;
    }
}
