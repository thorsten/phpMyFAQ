<?php

declare(strict_types=1);

namespace phpMyFAQ\Security\ObjectAccess;

use phpMyFAQ\Attachment\AttachmentFactory;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Language;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\HttpFoundation\Session\Session;

#[CoversClass(StoredObjectPlacements::class)]
#[UsesNamespace('phpMyFAQ')]
final class StoredObjectPlacementsTest extends TestCase
{
    use TestDatabaseTrait;

    private Configuration $configuration;

    private mixed $previousStorageType = null;

    private mixed $previousDatabaseDriver = null;

    private mixed $previousDatabaseType = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configuration = $this->createTestConfiguration();
        $language = new Language($this->configuration, $this->createStub(Session::class));
        $language->setLanguageFromConfiguration('en');
        $this->configuration->setLanguage($language);

        $database = new ReflectionClass(Database::class);
        $this->previousDatabaseDriver = $database->getProperty('databaseDriver')->getValue();
        $dbType = $database->getProperty('dbType');
        $this->previousDatabaseType = $dbType->isInitialized() ? $dbType->getValue() : null;
        $database->getProperty('databaseDriver')->setValue(null, $this->configuration->getDb());
        $database->getProperty('dbType')->setValue(null, 'sqlite3');

        $storage = new ReflectionClass(AttachmentFactory::class)->getProperty('storageType');
        $this->previousStorageType = $storage->getValue();
        $storage->setValue(null, 0);
    }

    protected function tearDown(): void
    {
        new ReflectionClass(AttachmentFactory::class)
            ->getProperty('storageType')
            ->setValue(null, $this->previousStorageType);

        $database = new ReflectionClass(Database::class);
        $database->getProperty('databaseDriver')->setValue(null, $this->previousDatabaseDriver);
        $database->getProperty('dbType')->setValue(null, $this->previousDatabaseType);

        parent::tearDown();
    }

    public function testAnFaqIsPlacedInEveryLanguageWithTheCategoriesOfAllTranslations(): void
    {
        $this->seedFaq(faqId: 5, language: 'en', categoryId: 1);
        $this->seedFaq(faqId: 5, language: 'de', categoryId: 2);

        $placements = new StoredObjectPlacements($this->configuration)->placementsOf(new StoredFaq(5));

        self::assertCount(2, $placements);
        $byLanguage = [];
        foreach ($placements as $placement) {
            $categoryIds = $placement->categoryIds;
            sort($categoryIds);
            $byLanguage[$placement->language] = $categoryIds;
        }

        self::assertSame(['de' => [1, 2], 'en' => [1, 2]], [
            'de' => $byLanguage['de'],
            'en' => $byLanguage['en'],
        ]);
    }

    public function testAnFaqThatDoesNotExistHasNoPlacement(): void
    {
        $resolver = new StoredObjectPlacements($this->configuration);

        self::assertSame([], $resolver->placementsOf(new StoredFaq(999999)));
        self::assertSame([], $resolver->placementsOf(new StoredFaq(0)));
    }

    public function testATranslationIsPlacedInItsOwnCategories(): void
    {
        $this->seedFaq(faqId: 5, language: 'en', categoryId: 1);
        $this->seedFaq(faqId: 5, language: 'de', categoryId: 2);

        $placements = new StoredObjectPlacements($this->configuration)->placementsOf(new StoredFaqInLanguage(5, 'de'));

        self::assertCount(1, $placements);
        self::assertSame([2], $placements[0]->categoryIds);
        self::assertSame('de', $placements[0]->language);
    }

    public function testATranslationThatDoesNotExistIsUncategorizedContentInThatLanguage(): void
    {
        $placements = new StoredObjectPlacements($this->configuration)->placementsOf(new StoredFaqInLanguage(
            999999,
            'en',
        ));

        self::assertCount(1, $placements);
        self::assertSame([], $placements[0]->categoryIds);
        self::assertSame('en', $placements[0]->language);
    }

    public function testAMissingAttachmentResolvesToAnUncategorizedPlacementWithoutLanguage(): void
    {
        $placements = new StoredObjectPlacements($this->configuration)->placementsOf(new StoredAttachment(999999));

        self::assertCount(1, $placements);
        self::assertSame([], $placements[0]->categoryIds);
        self::assertSame('', $placements[0]->language);
    }

    public function testAnAttachmentIsPlacedWhereItsFaqIs(): void
    {
        $this->seedFaq(faqId: 5, language: 'en', categoryId: 3);
        $this->seedAttachment(attachmentId: 11, faqId: 5, language: 'en');

        $placements = new StoredObjectPlacements($this->configuration)->placementsOf(new StoredAttachment(11));

        self::assertCount(1, $placements);
        self::assertSame([3], $placements[0]->categoryIds);
        self::assertSame('en', $placements[0]->language);
    }

    private function seedFaq(int $faqId, string $language, int $categoryId): void
    {
        $db = $this->configuration->getDb();
        $db->query(sprintf(
            "INSERT INTO faqdata (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content, author, email, comment, updated, date_start, date_end)
             VALUES (%d, '%s', %d, 0, 'draft', 0, '', 'Seeded', 'Answer', 'Admin', 'admin@example.com', 'y', '20260301120000', '00000000000000', '99991231235959')",
            $faqId,
            $language,
            $faqId + 1000 + crc32($language) % 1000,
        ));
        $db->query(sprintf(
            "INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang) VALUES (%d, '%s', %d, '%s')",
            $categoryId,
            $language,
            $faqId,
            $language,
        ));
    }

    private function seedAttachment(int $attachmentId, int $faqId, string $language): void
    {
        $this->configuration->getDb()->query(sprintf(
            "INSERT INTO faqattachment (id, record_id, record_lang, real_hash, virtual_hash, password_hash, filename, filesize, encrypted, mime_type) VALUES (%d, %d, '%s', 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', NULL, 'fixture.txt', 123, 0, 'text/plain')",
            $attachmentId,
            $faqId,
            $language,
        ));
    }
}
