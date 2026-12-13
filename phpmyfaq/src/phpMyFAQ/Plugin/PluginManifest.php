<?php

/**
 * The validated plugin.json of a plugin.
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

use InvalidArgumentException;
use JsonException;

/**
 * A manifest object exists only for a plugin.json that passed every check, so no caller has to
 * validate a name, a path or an entry class again.
 */
final readonly class PluginManifest
{
    public const string FILE_NAME = 'plugin.json';

    public const string NAME_PATTERN = '/^[A-Z][A-Za-z0-9]{1,63}$/D';

    /** Length of faqmigrations.version, which stores "plugin.<slug>.<version>". */
    private const int RECORD_KEY_MAX_LENGTH = 50;

    /** A real plugin.json is a few hundred bytes; anything above this is not read. */
    public const int MAX_FILE_BYTES = 262_144;

    private const string VERSION_PATTERN = '/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/D';

    private const string HASH_PATTERN = '/^sha256:[0-9a-f]{64}$/D';

    private const string CLASS_NAME_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/D';

    /**
     * @param array<string, string> $requires plugin name => version constraint
     * @param list<PluginCapability> $capabilities
     * @param array<string, string> $files relative path => 'sha256:<hex>'
     */
    /* @mago-expect lint:excessive-parameter-list - the validated manifest keys as one immutable value */
    private function __construct(
        public string $name,
        public string $version,
        public string $description,
        public string $author,
        public string $phpMyFaqRange,
        public string $entry,
        public string $directory,
        public array $requires,
        public array $capabilities,
        public array $files,
        private VersionConstraint $supportedVersions,
    ) {
    }

    /**
     * @throws InvalidManifest
     */
    public static function fromFile(string $manifestFile): self
    {
        if (!is_file($manifestFile)) {
            throw new InvalidManifest(sprintf('Plugin manifest "%s" not found.', $manifestFile));
        }

        $size = filesize($manifestFile);
        if ($size === false || $size > self::MAX_FILE_BYTES) {
            throw new InvalidManifest(sprintf(
                'Plugin manifest "%s" is too large: it may hold at most %d bytes.',
                $manifestFile,
                self::MAX_FILE_BYTES,
            ));
        }

        $contents = file_get_contents($manifestFile);
        if ($contents === false) {
            throw new InvalidManifest(sprintf('Plugin manifest "%s" cannot be read.', $manifestFile));
        }

        try {
            /** @var mixed $data */
            $data = json_decode($contents, associative: true, depth: 16, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            throw new InvalidManifest(sprintf(
                'Plugin manifest "%s" is not valid JSON: %s',
                $manifestFile,
                $jsonException->getMessage(),
            ));
        }

        if (!is_array($data) || array_is_list($data)) {
            throw new InvalidManifest(sprintf('Plugin manifest "%s" must be a JSON object.', $manifestFile));
        }

        /** @var array<string, mixed> $data */
        return self::fromArray($data, dirname($manifestFile));
    }

    /**
     * @param array<string, mixed> $data
     * @throws InvalidManifest
     */
    public static function fromArray(array $data, string $directory): self
    {
        $directory = rtrim($directory, characters: '/');
        $name = self::name($data['name'] ?? null);
        if (basename($directory) !== $name) {
            throw new InvalidManifest(sprintf(
                'Plugin "%s" must live in a directory of the same name, not in "%s".',
                $name,
                basename($directory),
            ));
        }

        $range = self::text($data, 'phpmyfaq', $name);
        $version = self::version($data['version'] ?? null, $name);

        $recordKey = 'plugin.' . self::slugOf($name) . '.' . $version;
        if (strlen($recordKey) > self::RECORD_KEY_MAX_LENGTH) {
            throw new InvalidManifest(sprintf(
                'Plugin "%s": name and version are too long together. "%s" has %d characters, but a migration record holds %d. Shorten the name or the version.',
                $name,
                $recordKey,
                strlen($recordKey),
                self::RECORD_KEY_MAX_LENGTH,
            ));
        }

        return new self(
            name: $name,
            version: $version,
            description: self::text($data, 'description', $name, optional: true),
            author: self::text($data, 'author', $name, optional: true),
            phpMyFaqRange: $range,
            entry: self::entry($data['entry'] ?? null, $name),
            directory: $directory,
            requires: self::requires($data['requires'] ?? [], $name),
            capabilities: self::capabilities($data['capabilities'] ?? [], $name),
            files: self::files($data['files'] ?? [], $name),
            supportedVersions: self::constraint($range, 'phpmyfaq', $name),
        );
    }

    public static function slugOf(string $name): string
    {
        return strtolower((string) preg_replace('/(?<=[a-z0-9])[A-Z]/', replacement: '-$0', subject: $name));
    }

    public function slug(): string
    {
        return self::slugOf($this->name);
    }

    public function declares(PluginCapability $capability): bool
    {
        return in_array($capability, $this->capabilities, strict: true);
    }

    public function supports(string $phpMyFaqVersion): bool
    {
        return $this->supportedVersions->isSatisfiedBy($phpMyFaqVersion);
    }

    public function namespacePrefix(): string
    {
        return 'phpMyFAQ\\Plugin\\' . $this->name . '\\';
    }

    public function entryFile(): string
    {
        return $this->directory . '/' . substr($this->entry, strlen($this->namespacePrefix())) . '.php';
    }

    /**
     * SHA-256 over plugin.json and the entry file as they are on disk now. A missing file counts
     * as empty, so the hash of a removed plugin never equals the stored one.
     */
    public function hash(): string
    {
        return hash(
            'sha256',
            self::contentsOf($this->directory . '/' . self::FILE_NAME) . "\0" . self::contentsOf($this->entryFile()),
        );
    }

    private static function contentsOf(string $file): string
    {
        if (!is_file($file)) {
            return '';
        }

        $contents = file_get_contents($file);

        return $contents === false ? '' : $contents;
    }

    /**
     * @throws InvalidManifest
     */
    private static function name(mixed $name): string
    {
        if (!is_string($name) || preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new InvalidManifest(
                'The "name" of a plugin must start with an upper-case letter and consist of 2 to 64 letters and digits.',
            );
        }

        return $name;
    }

    /**
     * @throws InvalidManifest
     */
    private static function version(mixed $version, string $name): string
    {
        if (!is_string($version) || preg_match(self::VERSION_PATTERN, $version) !== 1) {
            throw new InvalidManifest(sprintf(
                'Plugin "%s": "version" must be a semantic version such as "1.0.0".',
                $name,
            ));
        }

        return $version;
    }

    /**
     * @param array<string, mixed> $data
     * @throws InvalidManifest
     */
    private static function text(array $data, string $key, string $name, bool $optional = false): string
    {
        /** @var mixed $value */
        $value = $data[$key] ?? ($optional ? '' : null);
        if (!is_string($value) || !$optional && trim($value) === '') {
            throw new InvalidManifest(sprintf(
                'Plugin "%s": "%s" must be a %s.',
                $name,
                $key,
                $optional ? 'string' : 'non-empty string',
            ));
        }

        return $value;
    }

    /**
     * The entry class sits directly in the namespace of the plugin, so that the file it is loaded
     * from is always <plugin directory>/<class>.php and never a class of the core or another plugin.
     *
     * @throws InvalidManifest
     */
    private static function entry(mixed $entry, string $name): string
    {
        $prefix = 'phpMyFAQ\\Plugin\\' . $name . '\\';
        if (
            !is_string($entry)
            || !str_starts_with($entry, $prefix)
            || preg_match(self::CLASS_NAME_PATTERN, substr($entry, strlen($prefix))) !== 1
        ) {
            throw new InvalidManifest(sprintf(
                'Plugin "%s": "entry" must be a class directly in the namespace "%s".',
                $name,
                rtrim($prefix, characters: '\\'),
            ));
        }

        return $entry;
    }

    /**
     * @return array<string, string>
     * @throws InvalidManifest
     */
    private static function requires(mixed $requires, string $name): array
    {
        if (!is_array($requires) || $requires !== [] && array_is_list($requires)) {
            throw new InvalidManifest(sprintf(
                'Plugin "%s": "requires" must map plugin names to version constraints.',
                $name,
            ));
        }

        $checked = [];
        /** @var mixed $constraint */
        foreach ($requires as $requiredName => $constraint) {
            if (
                !is_string($requiredName)
                || preg_match(self::NAME_PATTERN, $requiredName) !== 1
                || $requiredName === $name
                || !is_string($constraint)
            ) {
                throw new InvalidManifest(sprintf(
                    'Plugin "%s": "requires" must map the names of other plugins to version constraints.',
                    $name,
                ));
            }

            self::constraint($constraint, 'requires', $name);
            $checked[$requiredName] = $constraint;
        }

        return $checked;
    }

    /**
     * @return list<PluginCapability>
     * @throws InvalidManifest
     */
    private static function capabilities(mixed $capabilities, string $name): array
    {
        if (!is_array($capabilities) || !array_is_list($capabilities)) {
            throw new InvalidManifest(sprintf('Plugin "%s": "capabilities" must be a list.', $name));
        }

        $checked = [];
        /** @var mixed $value */
        foreach ($capabilities as $value) {
            $capability = is_string($value) ? PluginCapability::tryFrom($value) : null;
            if ($capability === null || in_array($capability, $checked, strict: true)) {
                throw new InvalidManifest(sprintf(
                    'Plugin "%s": "capabilities" must list each of its capabilities once; known are: %s.',
                    $name,
                    implode(', ', array_map(
                        static fn(PluginCapability $known): string => $known->value,
                        PluginCapability::cases(),
                    )),
                ));
            }

            $checked[] = $capability;
        }

        return $checked;
    }

    /**
     * @return array<string, string>
     * @throws InvalidManifest
     */
    private static function files(mixed $files, string $name): array
    {
        if (!is_array($files) || $files !== [] && array_is_list($files)) {
            throw new InvalidManifest(sprintf('Plugin "%s": "files" must map relative paths to hashes.', $name));
        }

        $checked = [];
        /** @var mixed $hash */
        foreach ($files as $path => $hash) {
            if (!is_string($path) || !self::isPathInsidePlugin($path)) {
                throw new InvalidManifest(sprintf(
                    'Plugin "%s": "files" may only name files inside the plugin directory, with forward slashes; "%s" is refused.',
                    $name,
                    is_string($path) ? $path : (string) $path,
                ));
            }

            if (!is_string($hash) || preg_match(self::HASH_PATTERN, $hash) !== 1) {
                throw new InvalidManifest(sprintf(
                    'Plugin "%s": the hash of "%s" in "files" must be "sha256:" followed by 64 lower-case hex digits.',
                    $name,
                    $path,
                ));
            }

            $checked[$path] = $hash;
        }

        return $checked;
    }

    private static function isPathInsidePlugin(string $path): bool
    {
        if ($path === '' || $path === self::FILE_NAME || str_contains($path, '\\') || str_contains($path, "\0")) {
            return false;
        }

        if (str_starts_with($path, '/') || str_contains($path, ':')) {
            return false;
        }

        return array_all(
            explode('/', $path),
            static fn(string $segment): bool => $segment !== '' && $segment !== '.' && $segment !== '..',
        );
    }

    /**
     * @throws InvalidManifest
     */
    private static function constraint(string $expression, string $key, string $name): VersionConstraint
    {
        try {
            return VersionConstraint::fromString($expression);
        } catch (InvalidArgumentException $invalidArgumentException) {
            throw new InvalidManifest(sprintf(
                'Plugin "%s": "%s" holds an invalid version constraint. %s',
                $name,
                $key,
                $invalidArgumentException->getMessage(),
            ));
        }
    }
}
