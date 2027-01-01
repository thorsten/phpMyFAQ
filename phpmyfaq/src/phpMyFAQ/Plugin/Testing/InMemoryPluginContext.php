<?php

/**
 * A plugin context that keeps the settings in memory, for tests without a database.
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

namespace phpMyFAQ\Plugin\Testing;

use InvalidArgumentException;
use phpMyFAQ\Plugin\PluginContext;
use phpMyFAQ\Plugin\PluginSettings;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Refuses a setting key the real context refuses, with the same InvalidArgumentException, and trims
 * saved values as the real one does, so a test cannot pass with a key or value that fails in production.
 */
final class InMemoryPluginContext implements PluginContext
{
    private readonly LoggerInterface $logger;

    /** @param array<string, string> $settings key without the plugin prefix => value */
    public function __construct(
        private array $settings = [],
        private readonly string $directory = '',
        ?LoggerInterface $logger = null,
    ) {
        foreach (array_keys($this->settings) as $key) {
            self::assertValidKey($key);
        }

        $this->logger = $logger ?? new NullLogger();
    }

    public function setting(string $key): ?string
    {
        self::assertValidKey($key);

        return $this->settings[$key] ?? null;
    }

    public function saveSetting(string $key, string $value): void
    {
        self::assertValidKey($key);
        $this->settings[$key] = trim($value);
    }

    public function logger(): LoggerInterface
    {
        return $this->logger;
    }

    public function directory(): string
    {
        return $this->directory;
    }

    /** @return array<string, string> */
    public function settings(): array
    {
        return $this->settings;
    }

    private static function assertValidKey(int|string $key): void
    {
        if (is_string($key) && preg_match(PluginSettings::KEY_PATTERN, $key) === 1) {
            return;
        }

        throw new InvalidArgumentException(sprintf(
            'The setting key "%s" is invalid: a key starts with a letter and consists of up to 64 letters, digits, ".", "_" and "-".',
            $key,
        ));
    }
}
