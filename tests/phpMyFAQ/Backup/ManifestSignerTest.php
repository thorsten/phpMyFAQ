<?php

declare(strict_types=1);

namespace phpMyFAQ\Backup;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ManifestSigner::class)]
#[UsesClass(SigningKey::class)]
#[UsesClass(BackupManifest::class)]
#[UsesClass(BackupException::class)]
#[UsesClass(BackupId::class)]
#[UsesClass(BackupPart::class)]
#[UsesClass(DatabaseFamily::class)]
final class ManifestSignerTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    private function signer(): ManifestSigner
    {
        $file = sys_get_temp_dir() . '/pmf-key-' . bin2hex(random_bytes(4)) . '.key';
        $this->files[] = $file;

        return new ManifestSigner(new SigningKey($file));
    }

    public function testASignedManifestVerifies(): void
    {
        $signer = $this->signer();

        $signed = $signer->sign(BackupManifestTest::manifest());

        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $signed->signature);
        $this->assertTrue($signer->verify($signed));
        $this->assertTrue($signer->hasKey());
    }

    public function testAChangedManifestDoesNotVerify(): void
    {
        $signer = $this->signer();
        $signed = $signer->sign(BackupManifestTest::manifest());

        $changed = BackupManifest::fromJson(str_replace(str_repeat('a', 64), str_repeat('b', 64), $signed->toJson()));

        $this->assertFalse($signer->verify($changed));
        $this->assertFalse($signer->verify($signed->withSignature('')));
    }

    public function testAnotherKeyDoesNotVerify(): void
    {
        $signed = $this->signer()->sign(BackupManifestTest::manifest());
        $other = $this->signer();
        $other->sign(BackupManifestTest::manifest());

        $this->assertFalse($other->verify($signed));
    }

    public function testVerifyingWithoutAKeyFails(): void
    {
        $signed = $this->signer()->sign(BackupManifestTest::manifest());
        $withoutKey = $this->signer();

        $this->assertFalse($withoutKey->hasKey());
        $this->expectException(BackupException::class);
        $withoutKey->verify($signed);
    }
}
