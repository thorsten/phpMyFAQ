<?php

/**
 * Console command that writes the file hashes of a plugin into its plugin.json.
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

use JsonException;
use phpMyFAQ\Plugin\PluginException;
use phpMyFAQ\Plugin\PluginFileHashes;
use phpMyFAQ\Plugin\PluginManifest;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Needs no database and loads no plugin, so it is available before the installation. plugin.json is
 * replaced in one step (a new file renamed over it), never through a symbolic link, and only with
 * a manifest the plugin loader accepts.
 */
#[AsCommand(
    name: 'phpmyfaq:plugin:hash',
    description: 'Write the SHA-256 hash of every plugin file into the "files" block of plugin.json',
)]
final class PluginHashCommand extends Command
{
    private const int JSON_FLAGS =
        JSON_PRETTY_PRINT
            | JSON_UNESCAPED_SLASHES
            | JSON_UNESCAPED_UNICODE
            | JSON_PRESERVE_ZERO_FRACTION
            | JSON_THROW_ON_ERROR;

    /** The temporary files replace() writes, and nothing else. */
    private const string TEMPORARY_FILE_PATTERN = '/^\.plugin\.json\.[0-9a-f]{16}\.tmp$/D';

    protected function configure(): void
    {
        $this->addArgument(
            name: 'directory',
            mode: InputArgument::REQUIRED,
            description: 'Path to the plugin directory that contains plugin.json',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $symfonyStyle = new SymfonyStyle($input, $output);
        /** @var mixed $argument */
        $argument = $input->getArgument('directory');
        $directory = rtrim(is_string($argument) ? $argument : '', characters: '/\\');
        $manifestFile = $directory . '/' . PluginManifest::FILE_NAME;

        set_error_handler(static fn(): bool => true);

        try {
            $hashes = $this->hashes($directory);
            $manifest = $this->manifestWith($hashes, $directory, $manifestFile);
            $json = (string) json_encode($manifest, self::JSON_FLAGS);
            $this->replace($manifestFile, $json . "\n");
        } catch (PluginException|JsonException $exception) {
            $symfonyStyle->error($exception->getMessage());

            return Command::FAILURE;
        } finally {
            restore_error_handler();
        }

        $output->writeln(OutputFormatter::escape((string) json_encode([
            'files' => (object) $hashes,
        ], self::JSON_FLAGS)));
        $symfonyStyle->success(sprintf('%d file hashes written to %s.', count($hashes), $manifestFile));

        return Command::SUCCESS;
    }

    /**
     * @return array<string, string>
     * @throws PluginException
     */
    private function hashes(string $directory): array
    {
        // Before anything is deleted or written: never act on the target of a link
        if (is_link($directory)) {
            throw new PluginException(sprintf(
                'The plugin directory "%s" is a symbolic link. Name the real directory.',
                $directory,
            ));
        }

        if (!is_dir($directory)) {
            throw new PluginException(sprintf('"%s" is not a directory.', $directory));
        }

        $this->removeTemporaryFiles($directory);

        return PluginFileHashes::compute($directory);
    }

    /**
     * A run that ended between writing and renaming leaves its temporary file behind. It is removed
     * rather than left out of the listing, so the integrity check needs no exception for it.
     *
     * @throws PluginException
     */
    private function removeTemporaryFiles(string $directory): void
    {
        $entries = scandir($directory);
        foreach ($entries === false ? [] : $entries as $entry) {
            $path = $directory . '/' . $entry;
            if (preg_match(self::TEMPORARY_FILE_PATTERN, $entry) !== 1 || !is_file($path) && !is_link($path)) {
                continue;
            }

            if (!unlink($path)) {
                throw new PluginException(sprintf('"%s" is left from an earlier run and cannot be removed.', $path));
            }
        }
    }

    /**
     * plugin.json is decoded to objects for writing, so an empty object stays "{}", and to arrays
     * for the validation of the manifest.
     *
     * @param array<string, string> $hashes
     * @return \stdClass plugin.json with the given "files" block
     * @throws PluginException|JsonException
     */
    private function manifestWith(array $hashes, string $directory, string $manifestFile): \stdClass
    {
        $contents = $this->read($manifestFile);
        /** @var array<string, mixed> $data */
        $data = json_decode($contents, associative: true, depth: 16, flags: JSON_THROW_ON_ERROR);
        /** @var mixed $manifest */
        $manifest = json_decode($contents, associative: false, depth: 16, flags: JSON_THROW_ON_ERROR);
        if (!$manifest instanceof \stdClass) {
            throw new PluginException(sprintf('"%s" has to contain a JSON object.', $manifestFile));
        }

        $manifest->files = (object) $hashes;

        try {
            PluginManifest::fromArray([...$data, 'files' => $hashes], $directory);
        } catch (Throwable $throwable) {
            throw new PluginException(
                sprintf('plugin.json was not changed: %s', $throwable->getMessage()),
                previous: $throwable,
            );
        }

        return $manifest;
    }

    /**
     * @return string the bytes of plugin.json, which hold a JSON object
     * @throws PluginException|JsonException
     */
    private function read(string $manifestFile): string
    {
        if (is_link($manifestFile)) {
            throw new PluginException(sprintf('"%s" is a symbolic link. Replace it with a file.', $manifestFile));
        }

        if (!is_file($manifestFile)) {
            throw new PluginException(sprintf('"%s" does not exist. Create plugin.json first.', $manifestFile));
        }

        $contents = file_get_contents($manifestFile, length: PluginManifest::MAX_FILE_BYTES + 1);
        if ($contents === false || strlen($contents) > PluginManifest::MAX_FILE_BYTES) {
            throw new PluginException(sprintf(
                '"%s" cannot be read or holds more than %d bytes.',
                $manifestFile,
                PluginManifest::MAX_FILE_BYTES,
            ));
        }

        /** @var mixed $manifest */
        $manifest = json_decode($contents, associative: true, depth: 16, flags: JSON_THROW_ON_ERROR);
        if (!is_array($manifest) || array_is_list($manifest)) {
            throw new PluginException(sprintf('"%s" has to contain a JSON object.', $manifestFile));
        }

        return $contents;
    }

    /**
     * Writes a new file next to plugin.json and renames it over plugin.json: a reader sees the old
     * or the new manifest, never a part of it. The new file keeps the permissions of the old one.
     *
     * @throws PluginException
     */
    private function replace(string $manifestFile, string $contents): void
    {
        $temporary = dirname($manifestFile) . '/.plugin.json.' . bin2hex(random_bytes(8)) . '.tmp';
        $permissions = fileperms($manifestFile);
        // "x" refuses to open anything that exists, a symbolic link included
        $handle = fopen($temporary, mode: 'x');
        if ($handle === false) {
            throw new PluginException(sprintf('"%s" could not be written.', $manifestFile));
        }

        $complete = fwrite($handle, $contents) === strlen($contents);
        $written =
            fclose($handle)
            && $complete
            && ($permissions === false || chmod($temporary, $permissions & 0o777))
            && rename($temporary, $manifestFile);

        if (!$written) {
            if (is_file($temporary)) {
                unlink($temporary);
            }

            throw new PluginException(sprintf('"%s" could not be written.', $manifestFile));
        }
    }
}
