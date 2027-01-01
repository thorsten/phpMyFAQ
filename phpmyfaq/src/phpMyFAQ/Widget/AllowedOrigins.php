<?php

/**
 * The origins that may embed the widget.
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
 * @since     2026-12-17
 */

declare(strict_types=1);

namespace phpMyFAQ\Widget;

use InvalidArgumentException;

final readonly class AllowedOrigins
{
    /** @param list<WidgetOrigin> $origins */
    private function __construct(
        private array $origins,
    ) {
    }

    /**
     * Reads the stored configuration value, one origin per line. A line that is not an origin
     * is skipped: a damaged value must narrow the list, never take the endpoints down.
     */
    public static function fromStoredValue(string $lines): self
    {
        $origins = [];
        foreach (self::lines($lines) as $line) {
            try {
                $origins[] = WidgetOrigin::fromString($line);
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        return new self($origins);
    }

    /**
     * The first line that is not an origin, or null when every line is one.
     */
    public static function firstInvalidLine(string $lines): ?string
    {
        foreach (self::lines($lines) as $line) {
            try {
                WidgetOrigin::fromString($line);
            } catch (InvalidArgumentException) {
                return $line;
            }
        }

        return null;
    }

    public function contains(WidgetOrigin $origin): bool
    {
        return array_any($this->origins, static fn(WidgetOrigin $allowed): bool => $allowed->equals($origin));
    }

    /** @return list<string> */
    private static function lines(string $lines): array
    {
        $split = preg_split('/\R/', $lines);
        if ($split === false) {
            return [];
        }

        return array_values(array_filter(array_map(trim(...), $split), static fn(string $line): bool => $line !== ''));
    }
}
