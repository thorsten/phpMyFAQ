<?php

/**
 * Writes the warnings of the plugin console loading to the terminal as well as to the log.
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

use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Stringable;

/**
 * bin/console has no one reading the application log: a plugin command that was refused must
 * be seen where the command was typed.
 */
final class ConsoleWarningLogger extends AbstractLogger
{
    private const array LOUD_LEVELS = [
        LogLevel::WARNING,
        LogLevel::ERROR,
        LogLevel::CRITICAL,
        LogLevel::ALERT,
        LogLevel::EMERGENCY,
    ];

    /**
     * @param resource $stream
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        private $stream,
    ) {
    }

    /**
     * @param mixed $level
     * @param array<array-key, mixed> $context
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        if (in_array($level, self::LOUD_LEVELS, strict: true)) {
            fwrite($this->stream, 'Warning: ' . self::printable((string) $message) . PHP_EOL);
        }

        $this->logger->log($level, $message, $context);
    }

    /**
     * A message can carry plugin-supplied text: no control character, so no escape sequence, reaches the terminal.
     */
    private static function printable(string $message): string
    {
        return (string) preg_replace('/[^\x20-\x7e]/', replacement: '?', subject: $message);
    }
}
