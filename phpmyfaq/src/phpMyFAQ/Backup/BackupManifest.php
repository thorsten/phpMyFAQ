<?php

/**
 * The manifest of a backup set: what it contains and how to verify it.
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
use JsonException;

final readonly class BackupManifest
{
    public const int FORMAT_VERSION = 1;

    /**
     * @param list<string> $tables table names with the table prefix, in dump order
     * @param int $statements number of INSERT statements in the database dump; a restore that reads another number is refused
     * @param bool $backslashEscapes whether a backslash in a string literal of the dump is an escape character
     * @param list<BackupPart> $parts
     */
    /* @mago-expect lint:excessive-parameter-list - mirrors the fields of manifest.json as one immutable value */
    public function __construct(
        public BackupId $id,
        public DateTimeImmutable $createdAt,
        public string $phpMyFaqVersion,
        public string $schemaVersion,
        public DatabaseFamily $databaseFamily,
        public string $tablePrefix,
        public array $tables,
        public int $statements,
        public bool $backslashEscapes,
        public array $parts,
        public string $signature = '',
    ) {
        if (preg_match('/^\w*\z/', $tablePrefix) !== 1) {
            throw BackupException::invalidManifest('the table prefix is not a valid name.');
        }

        foreach ($tables as $table) {
            if (preg_match('/^\w+\z/', $table) !== 1) {
                throw BackupException::invalidManifest(sprintf('"%s" is not a table name.', $table));
            }
        }

        if ($statements < 0) {
            throw BackupException::invalidManifest('the statement count is negative.');
        }

        if ($backslashEscapes && $databaseFamily !== DatabaseFamily::Mysql) {
            throw BackupException::invalidManifest('only a MySQL or MariaDB dump can use backslash escapes.');
        }

        $names = array_map(static fn(BackupPart $part): string => $part->name, $parts);
        if (count($names) !== count(array_unique($names))) {
            throw BackupException::invalidManifest('a part is listed twice.');
        }
    }

    public static function fromJson(string $json): self
    {
        try {
            /** @var mixed $data */
            $data = json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw BackupException::invalidManifest($exception->getMessage());
        }

        if (!is_array($data) || ($data['formatVersion'] ?? null) !== self::FORMAT_VERSION) {
            throw BackupException::invalidManifest('unknown format version.');
        }

        $created = self::string($data, 'createdAt');
        // A null byte in the text makes createFromFormat throw a ValueError instead of returning false.
        $createdAt = str_contains($created, "\0") ? false : DateTimeImmutable::createFromFormat(DATE_ATOM, $created);
        if ($createdAt === false) {
            throw BackupException::invalidManifest('createdAt is not an ISO 8601 date.');
        }

        $family = DatabaseFamily::tryFrom(self::string(
            $data,
            'databaseType',
        )) ?? throw BackupException::invalidManifest('unknown database type.');

        $parts = [];
        /** @var mixed $part */
        foreach (self::list($data, 'parts') as $part) {
            if (!is_array($part) || !is_int($part['size'] ?? null)) {
                throw BackupException::invalidManifest('a part has no size.');
            }

            $parts[] = new BackupPart(self::string($part, 'name'), $part['size'], self::string($part, 'sha256'));
        }

        $tables = [];
        /** @var mixed $table */
        foreach (self::list($data, 'tables') as $table) {
            if (!is_string($table)) {
                throw BackupException::invalidManifest('a table name is not a string.');
            }

            $tables[] = $table;
        }

        return new self(
            BackupId::fromString(self::string($data, 'id')),
            $createdAt,
            self::string($data, 'phpMyFaqVersion'),
            self::string($data, 'schemaVersion'),
            $family,
            self::string($data, 'tablePrefix'),
            $tables,
            self::int($data, 'statements'),
            self::bool($data, 'backslashEscapes'),
            $parts,
            self::string($data, 'signature'),
        );
    }

    public function toJson(): string
    {
        return json_encode(
            $this->fields() + ['signature' => $this->signature],
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        );
    }

    /**
     * The signed representation: every field except the signature, in a fixed order.
     */
    public function canonicalJson(): string
    {
        return json_encode($this->fields(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    public function withSignature(string $signature): self
    {
        return new self(
            $this->id,
            $this->createdAt,
            $this->phpMyFaqVersion,
            $this->schemaVersion,
            $this->databaseFamily,
            $this->tablePrefix,
            $this->tables,
            $this->statements,
            $this->backslashEscapes,
            $this->parts,
            $signature,
        );
    }

    public function part(string $name): ?BackupPart
    {
        return array_find($this->parts, static fn(BackupPart $part): bool => $part->name === $name);
    }

    public function totalSize(): int
    {
        return array_sum(array_map(static fn(BackupPart $part): int => $part->size, $this->parts));
    }

    /**
     * @return array<string, mixed>
     */
    private function fields(): array
    {
        return [
            'formatVersion' => self::FORMAT_VERSION,
            'id' => $this->id->value,
            'createdAt' => $this->createdAt->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
            'phpMyFaqVersion' => $this->phpMyFaqVersion,
            'schemaVersion' => $this->schemaVersion,
            'databaseType' => $this->databaseFamily->value,
            'tablePrefix' => $this->tablePrefix,
            'tables' => $this->tables,
            'statements' => $this->statements,
            'backslashEscapes' => $this->backslashEscapes,
            'parts' => array_map(static fn(BackupPart $part): array => [
                'name' => $part->name,
                'size' => $part->size,
                'sha256' => $part->sha256,
            ], $this->parts),
        ];
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function string(array $data, string $key): string
    {
        /** @var mixed $value */
        $value = $data[$key] ?? null;
        if (!is_string($value)) {
            throw BackupException::invalidManifest(sprintf('"%s" is missing or not a string.', $key));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function int(array $data, string $key): int
    {
        /** @var mixed $value */
        $value = $data[$key] ?? null;
        if (!is_int($value)) {
            throw BackupException::invalidManifest(sprintf('"%s" is missing or not a whole number.', $key));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function bool(array $data, string $key): bool
    {
        /** @var mixed $value */
        $value = $data[$key] ?? null;
        if (!is_bool($value)) {
            throw BackupException::invalidManifest(sprintf('"%s" is missing or not true or false.', $key));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $data
     * @return list<mixed>
     */
    private static function list(array $data, string $key): array
    {
        /** @var mixed $value */
        $value = $data[$key] ?? null;
        if (!is_array($value) || !array_is_list($value)) {
            throw BackupException::invalidManifest(sprintf('"%s" is missing or not a list.', $key));
        }

        return $value;
    }
}
