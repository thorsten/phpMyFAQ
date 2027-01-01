<?php

/**
 * The time a domain event occurred.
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

namespace phpMyFAQ\Event;

use BackedEnum;
use DateTimeImmutable;

/**
 * The using class assigns $this->occurredAt in its constructor.
 */
trait RecordsOccurrence
{
    private readonly DateTimeImmutable $occurredAt;

    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }

    /**
     * @param array<string, mixed> $payload
     * @throws InvalidEventPayload
     */
    private static function occurredAtFrom(array $payload): DateTimeImmutable
    {
        $value = self::stringFrom($payload, 'occurredAt');
        $occurredAt = DateTimeImmutable::createFromFormat(DATE_ATOM, $value);

        return $occurredAt instanceof DateTimeImmutable
            ? $occurredAt
            : throw InvalidEventPayload::unknownValue(self::eventName(), 'occurredAt', $value);
    }

    /**
     * @param array<string, mixed> $payload
     * @throws InvalidEventPayload
     */
    private static function intFrom(array $payload, string $key): int
    {
        self::requireKey($payload, $key);

        return is_int($payload[$key])
            ? $payload[$key]
            : throw InvalidEventPayload::wrongType(self::eventName(), $key, 'int');
    }

    /**
     * @param array<string, mixed> $payload
     * @throws InvalidEventPayload
     */
    private static function intOrNullFrom(array $payload, string $key): ?int
    {
        self::requireKey($payload, $key);

        return match (true) {
            $payload[$key] === null => null,
            is_int($payload[$key]) => $payload[$key],
            default => throw InvalidEventPayload::wrongType(self::eventName(), $key, 'int or null'),
        };
    }

    /**
     * @param array<string, mixed> $payload
     * @throws InvalidEventPayload
     */
    private static function stringFrom(array $payload, string $key): string
    {
        self::requireKey($payload, $key);

        return is_string($payload[$key])
            ? $payload[$key]
            : throw InvalidEventPayload::wrongType(self::eventName(), $key, 'string');
    }

    /**
     * @param array<string, mixed> $payload
     * @throws InvalidEventPayload
     */
    private static function boolFrom(array $payload, string $key): bool
    {
        self::requireKey($payload, $key);

        return is_bool($payload[$key])
            ? $payload[$key]
            : throw InvalidEventPayload::wrongType(self::eventName(), $key, 'bool');
    }

    /**
     * @template T of BackedEnum
     * @param array<string, mixed> $payload
     * @param list<T> $cases the cases of the enum, e.g. FaqStatus::cases()
     * @return T
     * @throws InvalidEventPayload
     */
    private static function enumFrom(array $payload, string $key, array $cases): BackedEnum
    {
        $value = self::stringFrom($payload, $key);

        foreach ($cases as $case) {
            if ($case->value === $value) {
                return $case;
            }
        }

        throw InvalidEventPayload::unknownValue(self::eventName(), $key, $value);
    }

    /**
     * @param array<string, mixed> $payload
     * @throws InvalidEventPayload
     */
    private static function requireKey(array $payload, string $key): void
    {
        if (!array_key_exists($key, $payload)) {
            throw InvalidEventPayload::missing(self::eventName(), $key);
        }
    }

    private static function eventName(): string
    {
        return (string) constant(static::class . '::NAME');
    }
}
