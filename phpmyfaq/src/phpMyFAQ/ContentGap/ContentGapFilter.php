<?php

/**
 * Validated filter for the content gap analytics.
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
 * @since     2026-12-07
 */

declare(strict_types=1);

namespace phpMyFAQ\ContentGap;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Which part of the content gap data a caller wants to see. An instance is always valid:
 * every rule is checked in the constructor.
 */
final readonly class ContentGapFilter
{
    public const string LANGUAGE_PATTERN = '/^[a-z]{2,3}([_-][a-z0-9]{2,4})?$/i';

    public const int DEFAULT_LIMIT = 50;

    public const int MAX_LIMIT = 500;

    /** Lower case: languages are stored lower case and PostgreSQL and SQLite compare case-sensitively */
    public ?string $language;

    public function __construct(
        ?string $language = null,
        public ?int $categoryId = null,
        public ?DateTimeImmutable $from = null,
        public ?DateTimeImmutable $to = null,
        public int $limit = self::DEFAULT_LIMIT,
    ) {
        if ($language !== null && preg_match(self::LANGUAGE_PATTERN, $language) !== 1) {
            throw new InvalidArgumentException(
                'Invalid "language" filter: expected a language code such as "en" or "pt_br".',
            );
        }

        $this->language = $language === null ? null : strtolower($language);

        if ($categoryId !== null && $categoryId < 1) {
            throw new InvalidArgumentException('Invalid "category" filter: expected a positive category id.');
        }

        if ($from !== null && $to !== null && $from > $to) {
            throw new InvalidArgumentException('Invalid "from" filter: the start date is after the "to" date.');
        }

        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException(sprintf(
                'Invalid "limit" filter: expected a number from 1 to %d.',
                self::MAX_LIMIT,
            ));
        }
    }

    /**
     * Builds the filter from request parameters: "language", "category", "from" and "to"
     * (Y-m-d, "to" includes the whole day) and "limit". Empty strings count as absent.
     *
     * @param array<array-key, mixed> $query
     * @throws InvalidArgumentException naming the parameter that is wrong
     */
    public static function fromQuery(array $query): self
    {
        $language = self::stringOrNull($query, 'language');
        $category = self::stringOrNull($query, 'category');
        $limit = self::stringOrNull($query, 'limit');

        return new self(
            language: $language,
            categoryId: $category === null ? null : self::toInteger($category, 'category'),
            from: self::toDate($query, 'from', '00:00:00'),
            to: self::toDate($query, 'to', '23:59:59'),
            limit: $limit === null ? self::DEFAULT_LIMIT : self::toInteger($limit, 'limit'),
        );
    }

    /**
     * @param array<array-key, mixed> $query
     */
    private static function stringOrNull(array $query, string $key): ?string
    {
        if (!array_key_exists($key, $query) || $query[$key] === null || $query[$key] === '') {
            return null;
        }

        if (!is_scalar($query[$key])) {
            throw new InvalidArgumentException(sprintf('Invalid "%s" filter: expected a single value.', $key));
        }

        return trim((string) $query[$key]);
    }

    private static function toInteger(string $value, string $key): int
    {
        if (preg_match('/^\d{1,9}$/', $value) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid "%s" filter: expected a whole number.', $key));
        }

        return (int) $value;
    }

    /**
     * @param array<array-key, mixed> $query
     */
    private static function toDate(array $query, string $key, string $time): ?DateTimeImmutable
    {
        $value = self::stringOrNull($query, $key);
        if ($value === null) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException(sprintf(
                'Invalid "%s" filter: expected a date in the form YYYY-MM-DD.',
                $key,
            ));
        }

        return $date->modify($time);
    }
}
