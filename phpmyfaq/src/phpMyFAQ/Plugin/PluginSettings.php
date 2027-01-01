<?php

/**
 * Reads and writes the settings of plugins in the configuration table.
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
use phpMyFAQ\Configuration;
use Throwable;

/**
 * The settings of plugins. They live in the configuration table under "plugin.<slug>.<key>", so
 * the settings of one plugin can be told apart from the core's and from another plugin's. The
 * lifecycle manager removes everything below that prefix when the plugin is uninstalled.
 *
 * Slug and key are validated here, whatever the caller checked before: no call can reach a key
 * outside "plugin.<slug>.". A call with an invalid slug or key reads nothing, writes nothing and
 * returns null or false; a failed database write is logged and returned as false, never thrown.
 * Values are trimmed on the way in, as DatabasePluginContext does for the same key.
 */
final readonly class PluginSettings
{
    public const string KEY_PATTERN = '/^[A-Za-z][A-Za-z0-9_.-]{0,63}$/D';

    /** A slug is the lower kebab case of a plugin name; it contains no ".", which ends the slug. */
    private const string SLUG_PATTERN = '/^[a-z][a-z0-9-]{0,127}$/D';

    public function __construct(
        private Configuration $configuration,
    ) {
    }

    /**
     * @throws InvalidArgumentException when the slug or the key is not valid
     */
    public static function storageKey(string $slug, string $key): string
    {
        if (preg_match(self::SLUG_PATTERN, $slug) !== 1 || preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'The plugin slug "%s" or the setting key "%s" is invalid: a slug is lower kebab case, a key starts with a letter and consists of up to 64 letters, digits, ".", "_" and "-".',
                $slug,
                $key,
            ));
        }

        return 'plugin.' . $slug . '.' . $key;
    }

    /**
     * The stored value, or null when the setting was never written or the slug or key is invalid.
     * Configuration::get() turns 'true' and 'false' into booleans; a plugin always gets the stored
     * string.
     */
    public function get(string $slug, string $key): ?string
    {
        $storageKey = $this->validKey($slug, $key);
        if ($storageKey === null) {
            return null;
        }

        try {
            /** @var mixed $value */
            $value = $this->configuration->get($storageKey);
        } catch (Throwable $throwable) {
            $this->logFailure('read', $storageKey, $throwable);

            return null;
        }

        return match (true) {
            $value === null => null,
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => null,
        };
    }

    /**
     * Creates or changes a setting. Configuration::set() on a key that does not exist matches no
     * row but still fills the in-memory copy, so a missing key is inserted instead.
     */
    public function save(string $slug, string $key, string $value): bool
    {
        $storageKey = $this->validKey($slug, $key);
        if ($storageKey === null) {
            return false;
        }

        // The store trims on write, but set() keeps the untrimmed value in memory
        $value = trim($value);

        try {
            return $this->configuration->get($storageKey) === null
                ? $this->configuration->add($storageKey, $value)
                : $this->configuration->set($storageKey, $value);
        } catch (Throwable $throwable) {
            $this->logFailure('write', $storageKey, $throwable);

            return false;
        }
    }

    /**
     * Writes the default of every registered setting that has no value yet. A value that exists,
     * also an empty one, is kept, so the step is safe to repeat. Without transactions a failure
     * leaves the defaults written so far: the next run writes the rest.
     *
     * @return bool false when at least one default could not be written
     */
    public function installDefaults(PluginRegistrations $registrations): bool
    {
        $slug = $registrations->manifest->slug();
        $written = true;

        foreach ($registrations->settings as $setting) {
            $written = $this->installDefault($slug, $setting) && $written;
        }

        return $written;
    }

    private function installDefault(string $slug, PluginSetting $setting): bool
    {
        $storageKey = $this->validKey($slug, $setting->key);
        if ($storageKey === null) {
            return false;
        }

        try {
            return (
                $this->configuration->get($storageKey) !== null
                || $this->configuration->add($storageKey, trim($setting->default))
            );
        } catch (Throwable $throwable) {
            $this->logFailure('write', $storageKey, $throwable);

            return false;
        }
    }

    private function validKey(string $slug, string $key): ?string
    {
        try {
            return self::storageKey($slug, $key);
        } catch (InvalidArgumentException $exception) {
            $this->configuration->getLogger()->warning('A plugin setting was refused.', [
                'exception' => $exception,
            ]);

            return null;
        }
    }

    private function logFailure(string $action, string $storageKey, Throwable $throwable): void
    {
        $this->configuration->getLogger()->error('A plugin setting could not be ' . $action . '.', [
            'key' => $storageKey,
            'exception' => $throwable,
        ]);
    }
}
