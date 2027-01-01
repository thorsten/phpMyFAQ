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
 * @copyright 2026-2027 phpMyFAQ Team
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

    /** Length of faqplugins.version. */
    public const int VERSION_MAX_LENGTH = 32;

    /**
     * Longest version constraint ("phpmyfaq" and each "requires"). IncompatibilityReason stores
     * "Requires phpMyFAQ <range>; this installation runs <version>." in faqplugins.deactivation_reason
     * (255 bytes): 44 bytes of text + 128 for the range leave 83 bytes for the phpMyFAQ version, far
     * more than a version such as "4.3.0-dev" or one as long as VERSION_MAX_LENGTH (32) needs, so the
     * version at the end, which the update report matches, is never cut off. Constraints are ASCII.
     */
    public const int RANGE_MAX_LENGTH = 128;

    /** A real plugin.json is a few hundred bytes; anything above this is not read. */
    public const int MAX_FILE_BYTES = 262_144;

    private const string VERSION_PATTERN = '/^(?:0|[1-9]\d{0,8})\.(?:0|[1-9]\d{0,8})\.(?:0|[1-9]\d{0,8})(?:-[0-9A-Za-z.-]+)?$/D';

    private const string HASH_PATTERN = '/^sha256:[0-9a-f]{64}$/D';

    /**
     * Sub-namespaces of phpMyFAQ\Plugin that hold core classes; no plugin may take them as its name.
     * Add every core sub-directory of phpmyfaq/src/phpMyFAQ/Plugin/ here.
     *
     * "Phpmyfaq" would give the plugin the console namespace "phpmyfaq:" of the core commands;
     * "Help", "List" and "Completion" are the names of Symfony Console built-in commands, which a
     * plugin command "<slug>:..." must not resemble. "Core" and "Unknown" give slugs that are the
     * origin names the domain event log uses for the core and for a listener of unknown origin.
     * Service ids, route names, translation keys
     * and settings of a plugin all live under "plugin.<slug>.", so no other slug can collide with
     * a core identifier; nothing more is reserved on that account.
     */
    private const array RESERVED_NAMES = ['Testing', 'Phpmyfaq', 'Help', 'List', 'Completion', 'Core', 'Unknown'];

    private const string CLASS_NAME_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/D';

    /**
     * @param array<string, string> $requires plugin name => version constraint
     * @param list<PluginCapability> $capabilities
     * @param array<string, string> $files relative path => 'sha256:<hex>'
     * @param string|null $parsedBytes the bytes of plugin.json this manifest was decoded from; null
     *     when it was built from an array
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
        private ?string $parsedBytes = null,
    ) {
    }

    /**
     * @throws InvalidManifest
     */
    public static function fromFile(string $manifestFile): self
    {
        if (basename($manifestFile) !== self::FILE_NAME) {
            throw new InvalidManifest(sprintf(
                'Plugin manifest "%s" must be named "%s".',
                $manifestFile,
                self::FILE_NAME,
            ));
        }

        if (!is_file($manifestFile)) {
            throw new InvalidManifest(sprintf(
                'Plugin manifest "%s" not found (or not a regular file).',
                $manifestFile,
            ));
        }

        $size = filesize($manifestFile);
        if ($size === false || $size > self::MAX_FILE_BYTES) {
            throw new InvalidManifest(sprintf(
                'Plugin manifest "%s" is too large: it may hold at most %d bytes.',
                $manifestFile,
                self::MAX_FILE_BYTES,
            ));
        }

        $contents = self::read($manifestFile, self::MAX_FILE_BYTES + 1);
        if ($contents === null) {
            throw new InvalidManifest(sprintf('Plugin manifest "%s" cannot be read.', $manifestFile));
        }

        // the file may have grown since filesize()
        if (strlen($contents) > self::MAX_FILE_BYTES) {
            throw new InvalidManifest(sprintf(
                'Plugin manifest "%s" is too large: it may hold at most %d bytes.',
                $manifestFile,
                self::MAX_FILE_BYTES,
            ));
        }

        try {
            /** @var mixed $data */
            $data = json_decode($contents, associative: true, depth: 16, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            throw new InvalidManifest(
                sprintf('Plugin manifest "%s" is not valid JSON: %s', $manifestFile, $jsonException->getMessage()),
                previous: $jsonException,
            );
        }

        if (!is_array($data) || array_is_list($data)) {
            throw new InvalidManifest(sprintf('Plugin manifest "%s" must be a JSON object.', $manifestFile));
        }

        /** @var array<string, mixed> $data */
        return self::build($data, dirname($manifestFile), $contents);
    }

    /**
     * A manifest built from an array has no parsed bytes: hash() reads plugin.json from its directory.
     *
     * @param array<string, mixed> $data
     * @throws InvalidManifest
     */
    public static function fromArray(array $data, string $directory): self
    {
        return self::build($data, $directory, parsedBytes: null);
    }

    /**
     * @param array<string, mixed> $data
     * @throws InvalidManifest
     */
    private static function build(array $data, string $directory, ?string $parsedBytes): self
    {
        $directory = rtrim($directory, characters: '/' . DIRECTORY_SEPARATOR);
        $name = self::name($data['name'] ?? null);
        if (basename($directory) !== $name) {
            throw new InvalidManifest(sprintf(
                'Plugin "%s" must live in a directory of the same name, not in "%s".',
                $name,
                basename($directory),
            ));
        }

        $supportedVersions = self::constraint(self::text($data, 'phpmyfaq', $name), 'phpmyfaq', $name);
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
            phpMyFaqRange: $supportedVersions->expression,
            entry: self::entry($data['entry'] ?? null, $name),
            directory: $directory,
            requires: self::requires($data['requires'] ?? [], $name),
            capabilities: self::capabilities($data['capabilities'] ?? [], $name),
            files: self::files($data['files'] ?? [], $name),
            supportedVersions: $supportedVersions,
            parsedBytes: $parsedBytes,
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
     * SHA-256 over plugin.json, a NUL byte and the entry file. plugin.json counts with the bytes
     * this manifest was decoded from, so a plugin.json swapped after fromFile() cannot vouch for
     * other "files"; a manifest built by fromArray() reads plugin.json now. The entry file is read
     * now. A missing file counts as empty, so the hash of a removed plugin never equals the stored one.
     */
    public function hash(): string
    {
        return hash(
            'sha256',
            ($this->parsedBytes ?? self::contentsOf($this->directory . '/' . self::FILE_NAME)) . "\0"
                . self::contentsOf($this->entryFile()),
        );
    }

    /**
     * The same value as hash(), or null when plugin.json or the entry file cannot be read now: a
     * caller can tell a file that is unavailable for a moment from one that changed.
     */
    public function hashOfReadableFiles(): ?string
    {
        $manifestBytes = $this->parsedBytes ?? self::read($this->directory . '/' . self::FILE_NAME);
        $entryBytes = self::read($this->entryFile());
        if ($manifestBytes === null || $entryBytes === null) {
            return null;
        }

        return hash('sha256', $manifestBytes . "\0" . $entryBytes);
    }

    private static function contentsOf(string $file): string
    {
        return self::read($file) ?? '';
    }

    /**
     * Core\Error::errorHandler turns every warning into an ErrorException, so a read that may fail
     * runs under a handler that swallows the warning; the caller gets null instead.
     */
    private static function read(string $file, ?int $length = null): ?string
    {
        if (!is_file($file) || !is_readable($file)) {
            return null;
        }

        set_error_handler(static fn(): bool => true);

        try {
            $contents = file_get_contents($file, use_include_path: false, context: null, offset: 0, length: $length);
        } finally {
            restore_error_handler();
        }

        return $contents === false ? null : $contents;
    }

    /**
     * A manifest is only ever built by fromArray(), so a serialized one cannot be trusted.
     *
     * @param array<mixed> $data
     * @throws InvalidManifest
     */
    public function __unserialize(array $data): never
    {
        throw new InvalidManifest('A plugin manifest cannot be unserialized; read it from its plugin.json.');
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

        // PHP compares namespaces case-insensitively
        if (array_any(self::RESERVED_NAMES, static fn(string $reserved): bool => strcasecmp($reserved, $name) === 0)) {
            throw new InvalidManifest(sprintf(
                'The plugin name "%s" is reserved for classes of phpMyFAQ itself; choose another name.',
                $name,
            ));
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

        if (strlen($version) > self::VERSION_MAX_LENGTH) {
            throw new InvalidManifest(sprintf(
                'Plugin "%s": "version" has %d characters; the plugin registry stores at most %d.',
                $name,
                strlen($version),
                self::VERSION_MAX_LENGTH,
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

            $checked[$requiredName] = self::constraint($constraint, 'requires', $name)->expression;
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
        /** @var array<string, string> $lowerCased lower-cased path => path as listed */
        $lowerCased = [];
        /** @var mixed $hash */
        foreach ($files as $path => $hash) {
            if (!is_string($path) || !self::isPathInsidePlugin($path)) {
                $printable = is_string($path) && preg_match('/[\x00-\x1F\x7F]/', $path) !== 1;
                throw new InvalidManifest(sprintf(
                    'Plugin "%s": "files" may only name files inside the plugin directory, with forward slashes, no control characters and not %s; %s is refused.',
                    $name,
                    self::FILE_NAME,
                    $printable
                        ? sprintf('"%s"', $path)
                        : 'a name that is not printable (a control character, or a number)',
                ));
            }

            if (!is_string($hash) || preg_match(self::HASH_PATTERN, $hash) !== 1) {
                throw new InvalidManifest(sprintf(
                    'Plugin "%s": the hash of "%s" in "files" must be "sha256:" followed by 64 lower-case hex digits.',
                    $name,
                    $path,
                ));
            }

            // On a case-insensitive file system both name one file, whose hash cannot be both
            $sameFile = $lowerCased[strtolower($path)] ?? null;
            if ($sameFile !== null) {
                throw new InvalidManifest(sprintf(
                    'Plugin "%s": "files" lists "%s" and "%s", which differ only in case. List each file once.',
                    $name,
                    $sameFile,
                    $path,
                ));
            }

            $lowerCased[strtolower($path)] = $path;
            $checked[$path] = $hash;
        }

        return $checked;
    }

    private static function isPathInsidePlugin(string $path): bool
    {
        if (
            $path === ''
            || strcasecmp($path, self::FILE_NAME) === 0
            || preg_match('/[\x00-\x1F\x7F\\\\]/', $path) === 1
        ) {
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
        if (strlen($expression) > self::RANGE_MAX_LENGTH) {
            throw new InvalidManifest(sprintf(
                'Plugin "%s": "%s" has %d characters; a version constraint may have at most %d.',
                $name,
                $key,
                strlen($expression),
                self::RANGE_MAX_LENGTH,
            ));
        }

        try {
            return VersionConstraint::fromString($expression);
        } catch (InvalidArgumentException $invalidArgumentException) {
            throw new InvalidManifest(
                sprintf(
                    'Plugin "%s": "%s" holds an invalid version constraint. %s',
                    $name,
                    $key,
                    $invalidArgumentException->getMessage(),
                ),
                previous: $invalidArgumentException,
            );
        }
    }
}
