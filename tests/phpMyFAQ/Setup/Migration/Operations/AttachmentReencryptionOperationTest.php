<?php

declare(strict_types=1);

namespace phpMyFAQ\Setup\Migration\Operations;

use phpMyFAQ\Attachment\AttachmentFactory;
use phpMyFAQ\Attachment\File;
use phpMyFAQ\Attachment\Filesystem\File\EncryptedFile;
use phpMyFAQ\Attachment\LegacyEncryptedFileTrait;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(AttachmentReencryptionOperation::class)]
#[UsesNamespace('phpMyFAQ')]
final class AttachmentReencryptionOperationTest extends TestCase
{
    use LegacyEncryptedFileTrait;
    use TestDatabaseTrait;

    private const string KEY_32 = '0123456789abcdef0123456789abcdef';

    private Configuration $configuration;

    private string $sourceFile;

    /** @var array<string, mixed> */
    private array $previousFactoryState = [];

    private mixed $previousDatabaseDriver = null;

    private mixed $previousDatabaseType = null;

    /** @var list<string> */
    private array $encryptedDirectories = [];

    protected function setUp(): void
    {
        $this->configuration = $this->createTestConfiguration();

        $this->previousDatabaseDriver = new ReflectionProperty(Database::class, 'databaseDriver')->getValue();
        $this->previousDatabaseType = new ReflectionProperty(Database::class, 'dbType')->getValue();
        new ReflectionProperty(Database::class, 'databaseDriver')->setValue(null, $this->configuration->getDb());
        new ReflectionProperty(Database::class, 'dbType')->setValue(null, 'sqlite3');

        foreach (['defaultKey', 'storageType', 'encryptionEnabled'] as $name) {
            $this->previousFactoryState[$name] = new ReflectionProperty(AttachmentFactory::class, $name)->getValue();
        }

        $sourceFile = tempnam(sys_get_temp_dir(), 'pmf-attachment-src-');
        self::assertNotFalse($sourceFile);
        file_put_contents($sourceFile, 'attachment payload');
        $this->sourceFile = $sourceFile;
    }

    protected function tearDown(): void
    {
        foreach ($this->previousFactoryState as $name => $value) {
            new ReflectionProperty(AttachmentFactory::class, $name)->setValue(null, $value);
        }

        new ReflectionProperty(Database::class, 'databaseDriver')->setValue(null, $this->previousDatabaseDriver);
        new ReflectionProperty(Database::class, 'dbType')->setValue(null, $this->previousDatabaseType);

        new Filesystem()->remove([$this->sourceFile, ...$this->encryptedDirectories]);
    }

    /**
     * Stores an encrypted attachment and replaces its file with one in the format phpMyFAQ
     * 4.1.9 to 4.2.0-RC.3 wrote. Returns the path of that file.
     */
    private function storeAttachmentWithKeyDerivedIv(int $recordId, string $storedPlaintext): string
    {
        AttachmentFactory::init(self::KEY_32, true);

        $attachment = AttachmentFactory::create();
        $attachment->setRecordId($recordId);
        $attachment->setRecordLang('en');
        // A unique name gives a unique virtual hash, and so a directory no parallel test shares.
        $filename = 'secret-' . bin2hex(random_bytes(6)) . '.txt';
        $this->assertTrue($attachment->save($this->sourceFile, $filename));

        $filePath = (string) new ReflectionMethod(File::class, 'buildFilePath')->invoke($attachment);
        $this->encryptedDirectories[] = dirname($filePath, 3);
        file_put_contents($filePath, self::encryptWithKeyDerivedIv(self::KEY_32, $storedPlaintext));

        return $filePath;
    }

    public function testDescribesItself(): void
    {
        $operation = new AttachmentReencryptionOperation($this->configuration);

        $this->assertSame('attachment_reencryption', $operation->getType());
        $this->assertStringContainsString('random IV', $operation->getDescription());
        $this->assertSame(
            ['type' => 'attachment_reencryption', 'description' => $operation->getDescription()],
            $operation->toArray(),
        );
    }

    public function testReencryptsEveryAttachmentStoredWithTheKeyDerivedIv(): void
    {
        $first = $this->storeAttachmentWithKeyDerivedIv(1, 'attachment payload');
        $second = $this->storeAttachmentWithKeyDerivedIv(2, 'attachment payload');
        $this->configuration->set('records.defaultAttachmentEncKey', self::KEY_32);

        $this->assertTrue(new AttachmentReencryptionOperation($this->configuration)->execute());

        $this->assertFalse(EncryptedFile::isStoredWithKeyDerivedIv($first));
        $this->assertFalse(EncryptedFile::isStoredWithKeyDerivedIv($second));
        $this->assertNotSame(file_get_contents($first), file_get_contents($second));
    }

    public function testAnAttachmentThatCannotBeReencryptedDoesNotKeepTheOthersFromIt(): void
    {
        $broken = $this->storeAttachmentWithKeyDerivedIv(1, 'not what was uploaded');
        $intact = $this->storeAttachmentWithKeyDerivedIv(2, 'attachment payload');
        $this->configuration->set('records.defaultAttachmentEncKey', self::KEY_32);

        $this->assertTrue(new AttachmentReencryptionOperation($this->configuration)->execute());

        $this->assertTrue(EncryptedFile::isStoredWithKeyDerivedIv($broken));
        $this->assertFalse(EncryptedFile::isStoredWithKeyDerivedIv($intact));
    }

    public function testLeavesTheFilesAloneWithoutAUsableKey(): void
    {
        $filePath = $this->storeAttachmentWithKeyDerivedIv(1, 'attachment payload');
        $this->configuration->set('records.defaultAttachmentEncKey', '');

        $this->assertTrue(new AttachmentReencryptionOperation($this->configuration)->execute());

        $this->assertTrue(EncryptedFile::isStoredWithKeyDerivedIv($filePath));
    }

    public function testSucceedsWithoutEncryptedAttachments(): void
    {
        $this->configuration->set('records.defaultAttachmentEncKey', '');

        $this->assertTrue(new AttachmentReencryptionOperation($this->configuration)->execute());
    }
}
