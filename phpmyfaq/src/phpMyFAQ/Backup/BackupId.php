<?php

/**
 * Identifier of a backup set: UTC timestamp plus random suffix.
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
 * @since     2026-12-08
 */

declare(strict_types=1);

namespace phpMyFAQ\Backup;

use DateTimeImmutable;
use DateTimeZone;
use Stringable;

final readonly class BackupId implements Stringable
{
    private const string PATTERN = '/^\d{8}-\d{6}-[a-f0-9]{8}\z/';

    private const string TIME_FORMAT = 'Ymd-His';

    private function __construct(
        public string $value,
    ) {
    }

    public static function generate(DateTimeImmutable $now): self
    {
        return new self(sprintf(
            '%s-%s',
            $now->setTimezone(new DateTimeZone('UTC'))->format(self::TIME_FORMAT),
            bin2hex(random_bytes(4)),
        ));
    }

    public static function fromString(string $value): self
    {
        if (preg_match(self::PATTERN, $value) !== 1 || self::parseTime($value) === null) {
            throw BackupException::invalidId($value);
        }

        return new self($value);
    }

    public function createdAt(): DateTimeImmutable
    {
        return self::parseTime($this->value) ?? throw BackupException::invalidId($this->value);
    }

    public function __toString(): string
    {
        return $this->value;
    }

    private static function parseTime(string $value): ?DateTimeImmutable
    {
        $text = substr($value, offset: 0, length: 15);
        $time = DateTimeImmutable::createFromFormat('!' . self::TIME_FORMAT, $text, new DateTimeZone('UTC'));

        // createFromFormat rolls "20261340" over into the next year instead of failing.
        return $time !== false && $time->format(self::TIME_FORMAT) === $text ? $time : null;
    }
}
