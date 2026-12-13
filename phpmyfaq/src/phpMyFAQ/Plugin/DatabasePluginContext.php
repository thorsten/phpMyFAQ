<?php

/**
 * The plugin context backed by the phpMyFAQ configuration table.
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
use phpMyFAQ\Configuration;
use Psr\Log\LoggerInterface;

final readonly class DatabasePluginContext implements PluginContext
{
    private const string KEY_PATTERN = '/^[A-Za-z][A-Za-z0-9_.-]{0,63}$/D';

    public function __construct(
        private Configuration $configuration,
        private PluginManifest $manifest,
        private LoggerInterface $logger,
    ) {
    }

    public function setting(string $key): ?string
    {
        /** @var mixed $value */
        $value = $this->configuration->get($this->storedKey($key));

        return match (true) {
            $value === null => null,
            // Configuration::get() turns the stored strings 'true' and 'false' into booleans
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => null,
        };
    }

    public function saveSetting(string $key, string $value): void
    {
        $storedKey = $this->storedKey($key);
        // The configuration store trims values; trim here so a read in this request matches a later reload.
        $value = trim($value);
        $saved = $this->configuration->get($storedKey) === null
            ? $this->configuration->add($storedKey, $value)
            : $this->configuration->set($storedKey, $value);

        if (!$saved) {
            throw new PluginException(sprintf(
                'The setting "%s" of plugin "%s" could not be saved to the configuration table.',
                $key,
                $this->manifest->name,
            ));
        }
    }

    public function logger(): LoggerInterface
    {
        return $this->logger;
    }

    public function directory(): string
    {
        return $this->manifest->directory;
    }

    private function storedKey(string $key): string
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'Plugin "%s" uses the invalid setting key "%s": a key starts with a letter and consists of up to 64 letters, digits, ".", "_" and "-".',
                $this->manifest->name,
                $key,
            ));
        }

        return 'plugin.' . $this->manifest->slug() . '.' . $key;
    }
}
