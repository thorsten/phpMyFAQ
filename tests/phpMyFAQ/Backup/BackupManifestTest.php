<?php

declare(strict_types=1);

namespace phpMyFAQ\Backup;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(BackupManifest::class)]
#[UsesClass(BackupException::class)]
#[UsesClass(BackupId::class)]
#[UsesClass(BackupPart::class)]
#[UsesClass(DatabaseFamily::class)]
final class BackupManifestTest extends TestCase
{
    public static function manifest(): BackupManifest
    {
        return new BackupManifest(
            BackupId::fromString('20261208-133005-0a1b2c3d'),
            new DateTimeImmutable('2026-12-08T13:30:05+00:00'),
            '4.3.0-dev',
            '4.3.0-dev',
            DatabaseFamily::Sqlite,
            'pmf_',
            ['pmf_faqconfig', 'pmf_faqdata'],
            42,
            false,
            [new BackupPart('database.sql.gz', 120, str_repeat('a', 64))],
        );
    }

    public function testJsonRoundTripKeepsEveryField(): void
    {
        $manifest = self::manifest()->withSignature('abc');

        $restored = BackupManifest::fromJson($manifest->toJson());

        $this->assertEquals($manifest, $restored);
        $this->assertSame(120, $restored->totalSize());
        $this->assertSame(42, $restored->statements);
        $this->assertSame(120, $restored->part('database.sql.gz')?->size);
        $this->assertNull($restored->part('files.zip'));
    }

    public function testCanonicalJsonIgnoresTheSignatureAndChangesWithEveryField(): void
    {
        $manifest = self::manifest();

        $this->assertSame($manifest->canonicalJson(), $manifest->withSignature('abc')->canonicalJson());
        $this->assertStringNotContainsString('signature', $manifest->canonicalJson());

        $other = BackupManifest::fromJson(str_replace('pmf_faqdata', 'pmf_faquser', $manifest->toJson()));
        $this->assertNotSame($manifest->canonicalJson(), $other->canonicalJson());
    }

    #[DataProvider('brokenManifests')]
    public function testBrokenJsonIsRejected(string $json): void
    {
        $this->expectException(BackupException::class);
        BackupManifest::fromJson($json);
    }

    /** @return iterable<string, array{string}> */
    public static function brokenManifests(): iterable
    {
        $valid = json_decode(self::manifest()->toJson(), associative: true, flags: JSON_THROW_ON_ERROR);

        yield 'not json' => ['{'];
        yield 'a list' => ['[1,2]'];
        yield 'unknown format' => [json_encode(['formatVersion' => 2] + $valid)];
        yield 'missing tables' => [json_encode(array_diff_key($valid, ['tables' => true]))];
        yield 'table is not a name' => [json_encode(['tables' => ['faqdata; DROP TABLE x']] + $valid)];
        yield 'part without checksum' => [json_encode(['parts' => [['name' => 'a', 'size' => 1]]] + $valid)];
        yield 'bad database type' => [json_encode(['databaseType' => 'oracle'] + $valid)];
        yield 'bad date' => [json_encode(['createdAt' => 'yesterday'] + $valid)];
        yield 'date with a null byte' => [json_encode(['createdAt' => "2026-12-08T13:30:05+00:00\0"] + $valid)];
        yield 'missing statement count' => [json_encode(array_diff_key($valid, ['statements' => true]))];
        yield 'statement count is not a number' => [json_encode(['statements' => '42'] + $valid)];
        yield 'missing escape dialect' => [json_encode(array_diff_key($valid, ['backslashEscapes' => true]))];
        yield 'escape dialect is not a boolean' => [json_encode(['backslashEscapes' => 'false'] + $valid)];
        yield 'backslash escapes outside MySQL' => [json_encode(['backslashEscapes' => true] + $valid)];
        yield 'negative statement count' => [json_encode(['statements' => -1] + $valid)];
    }

    public function testADuplicatePartNameIsRejected(): void
    {
        $part = new BackupPart('database.sql.gz', 1, str_repeat('a', 64));

        $this->expectException(BackupException::class);
        new BackupManifest(
            BackupId::fromString('20261208-133005-0a1b2c3d'),
            new DateTimeImmutable('2026-12-08T13:30:05+00:00'),
            '4.3.0',
            '4.3.0',
            DatabaseFamily::Sqlite,
            '',
            [],
            0,
            false,
            [$part, $part],
        );
    }
}
