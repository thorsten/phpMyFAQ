<?php

/**
 * A version constraint of a plugin manifest.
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

/**
 * One or more comparisons that all have to hold, separated by blanks: ">=4.3 <5.0".
 * Supported per comparison: >=, >, <=, <, =, a bare version (exact), ^ and ~.
 * Only the numeric part of a version counts: "4.3.0-dev" is compared as "4.3.0".
 */
final readonly class VersionConstraint
{
    // trim() and \s would also swallow a NUL byte or a vertical tab, so blanks are named explicitly
    private const string COMPARISON = '/^(>=|<=|>|<|=|\^|~)?(\d{1,9}(?:\.\d{1,9}){0,2})$/D';

    /**
     * @param list<array{string, string}> $comparisons operator and three-segment version
     */
    private function __construct(
        private array $comparisons,
        public string $expression,
    ) {
    }

    public static function fromString(string $expression): self
    {
        $parts = preg_split('/[ \t\r\n]+/', trim($expression, characters: " \t\r\n"), -1, PREG_SPLIT_NO_EMPTY);
        if ($parts === false || $parts === []) {
            throw new InvalidArgumentException('A version constraint must not be empty.');
        }

        $comparisons = [];
        foreach ($parts as $part) {
            $matches = [];
            if (preg_match(self::COMPARISON, $part, $matches) !== 1) {
                throw new InvalidArgumentException(sprintf(
                    'Cannot read the version constraint "%s": "%s" is not a comparison such as ">=4.3", "<5.0" or "^1.2".',
                    $expression,
                    $part,
                ));
            }

            $comparisons = [...$comparisons, ...self::expand($matches[1], $matches[2])];
        }

        return new self($comparisons, implode(' ', $parts));
    }

    public function isSatisfiedBy(string $version): bool
    {
        $matches = [];
        if (preg_match('/^\d{1,9}(?:\.\d{1,9}){0,2}/', $version, $matches) !== 1) {
            return false;
        }

        $numericVersion = self::pad($matches[0]);

        return array_all($this->comparisons, static fn(array $comparison): bool => self::holds(
            version_compare($numericVersion, $comparison[1]),
            $comparison[0],
        ));
    }

    private static function holds(int $order, string $operator): bool
    {
        return match ($operator) {
            '>=' => $order >= 0,
            '>' => $order > 0,
            '<=' => $order <= 0,
            '<' => $order < 0,
            default => $order === 0,
        };
    }

    /**
     * @return list<array{string, string}>
     */
    private static function expand(string $operator, string $version): array
    {
        $padded = self::pad($version);
        [$major, $minor] = array_map(intval(...), explode('.', $padded));

        return match ($operator) {
            '^' => [['>=', $padded], ['<', $major > 0 ? ($major + 1) . '.0.0' : '0.' . ($minor + 1) . '.0']],
            '~' => [['>=', $padded], ['<', $major . '.' . ($minor + 1) . '.0']],
            '', '=' => [['==', $padded]],
            default => [[$operator, $padded]],
        };
    }

    private static function pad(string $version): string
    {
        return implode('.', array_slice([...explode('.', $version), '0', '0'], offset: 0, length: 3));
    }
}
