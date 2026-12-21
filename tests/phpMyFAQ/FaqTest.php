<?php

namespace phpMyFAQ;

use DateTime;
use phpMyFAQ\Attachment\AttachmentException;
use phpMyFAQ\Attachment\Filesystem\File\FileException;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Entity\FaqEntity;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;

#[AllowMockObjectsWithoutExpectations]
class FaqTest extends TestCase
{
    /** @var Configuration */
    private Configuration $configuration;

    /** @var Faq */
    private Faq $faq;

    /** @var array<int, array{id: int, lang: string}> */
    private array $createdFaqs = [];

    /**
     * @throws Exception
     * @throws \PHPUnit\Framework\MockObject\Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();

        $dbHandle = new Sqlite3();
        $dbHandle->connect(PMF_TEST_DIR . '/test.db', '', '');
        $this->configuration = new Configuration($dbHandle);
        $this->configuration->set('main.currentVersion', System::getVersion());
        $this->configuration->set('security.permLevel', 'basic');

        $language = new Language($this->configuration, $this->createStub(Session::class));
        Language::$language = 'en';
        $this->configuration->setLanguage($language);

        $this->faq = new Faq($this->configuration);

        // The default category of the fixtures is open to all users and groups
        $dbHandle->query('INSERT INTO faqcategory_user (category_id, user_id) VALUES (1, -1)');
        $dbHandle->query('INSERT INTO faqcategory_group (category_id, group_id) VALUES (1, -1)');
    }

    /**
     * @throws AttachmentException
     * @throws FileException
     */
    protected function tearDown(): void
    {
        parent::tearDown();

        foreach ($this->createdFaqs as $createdFaq) {
            if ($this->faq->hasTranslation($createdFaq['id'], $createdFaq['lang'])) {
                $this->faq->delete($createdFaq['id'], $createdFaq['lang']);
            }
        }

        $this->createdFaqs = [];

        $db = $this->configuration->getDb();
        $db->query('DELETE FROM faqcategory_user WHERE category_id = 1 AND user_id = -1');
        $db->query('DELETE FROM faqcategory_group WHERE category_id = 1 AND group_id = -1');
    }

    public function testSetGroups(): void
    {
        $this->assertInstanceOf(Faq::class, $this->faq->setGroups([-1]));
    }

    public function testSetUser(): void
    {
        $this->assertInstanceOf(Faq::class, $this->faq->setUser(-1));
    }

    public function testHasTitleAHash(): void
    {
        $this->assertTrue($this->faq->hasTitleAHash('H#llo World!'));
        $this->assertFalse($this->faq->hasTitleAHash('Hallo World!'));
    }

    public function testCreate(): void
    {
        $faqEntity = $this->getFaqEntity();

        // Call the method being tested
        $result = $this->createTrackedFaq($faqEntity);

        // Assert that the method returns an integer
        $this->assertIsInt($result->getId());
        $this->assertGreaterThan(0, $result->getId());
    }

    public function testGetNextSolutionId(): void
    {
        $this->assertIsInt($this->faq->getNextSolutionId());
        $this->assertGreaterThan(0, $this->faq->getNextSolutionId());

        $this->createTrackedFaq($this->getFaqEntity());

        $this->assertGreaterThan(1, $this->faq->getNextSolutionId());
    }

    public function testUpdate(): void
    {
        $faqEntity = $this->getFaqEntity();

        $faqEntity = $this->createTrackedFaq($faqEntity);

        $faqEntity->setId($faqEntity->getId());

        $faqEntity->setRevisionId(1);
        $faqEntity->setQuestion('Updated question');
        $faqEntity->setAnswer('Updated answer');

        $result = $this->faq->update($faqEntity);

        $this->assertInstanceOf(FaqEntity::class, $result);
    }

    /**
     * @throws AttachmentException
     * @throws FileException
     */
    public function testDeleteRecord(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());

        $result = $this->faq->delete($faqEntity->getId(), $faqEntity->getLanguage());

        $this->assertTrue($result);
    }

    public function testDeleteReturnsFalseForMissingTranslation(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());

        $this->assertFalse($this->faq->delete($faqEntity->getId(), 'de'));
        $this->assertTrue($this->faq->hasTranslation($faqEntity->getId(), 'en'));
    }

    /**
     * @throws AttachmentException
     * @throws FileException
     */
    public function testDeleteOneTranslationKeepsSharedDataOfOtherTranslation(): void
    {
        $english = $this->createTrackedFaq($this->getFaqEntity());
        $faqId = $english->getId();

        $german = $this->getFaqEntity();
        $german->setId($faqId)->setLanguage('de')->setQuestion('Frage');
        $this->faq->create($german);

        $this->grantPublicAccess($english);
        $this->grantGroupAccess($english, -1);
        $db = $this->configuration->getDb();
        $db->query(sprintf('INSERT INTO faqdata_tags (record_id, tagging_id) VALUES (%d, 99999)', $faqId));
        $db->query(sprintf(
            "INSERT INTO faqvoting (id, artikel, vote, usr, datum, ip) VALUES (%d, %d, 5, 1, '%s', '127.0.0.1')",
            $db->nextId('faqvoting', 'id'),
            $faqId,
            date('YmdHis'),
        ));

        $this->assertTrue($this->faq->delete($faqId, 'en'));

        $this->assertFalse($this->faq->hasTranslation($faqId, 'en'));
        $this->assertTrue($this->faq->hasTranslation($faqId, 'de'));
        $this->assertSame(1, $this->countRows('faqdata_user', 'record_id', $faqId));
        $this->assertSame(1, $this->countRows('faqdata_group', 'record_id', $faqId));
        $this->assertSame(1, $this->countRows('faqdata_tags', 'record_id', $faqId));
        $this->assertSame(1, $this->countRows('faqvoting', 'artikel', $faqId));

        $this->assertTrue($this->faq->delete($faqId, 'de'));

        $this->assertFalse($this->faq->hasTranslation($faqId, 'de'));
        $this->assertSame(0, $this->countRows('faqdata_user', 'record_id', $faqId));
        $this->assertSame(0, $this->countRows('faqdata_group', 'record_id', $faqId));
        $this->assertSame(0, $this->countRows('faqdata_tags', 'record_id', $faqId));
        $this->assertSame(0, $this->countRows('faqvoting', 'artikel', $faqId));
    }

    public function testGetSolutionIdFromId(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());

        $this->assertIsInt($this->faq->getSolutionIdFromId($faqEntity->getId(), $faqEntity->getLanguage()));
        $this->assertGreaterThan(0, $this->faq->getSolutionIdFromId($faqEntity->getId(), $faqEntity->getLanguage()));
    }

    public function testGetSolutionIdByFaqIdReturnsStoredSolutionId(): void
    {
        $english = $this->createTrackedFaq($this->getFaqEntity());

        $this->assertSame($english->getSolutionId(), $this->faq->getSolutionIdByFaqId($english->getId()));
    }

    public function testGetSolutionIdByFaqIdIgnoresLanguage(): void
    {
        $english = $this->createTrackedFaq($this->getFaqEntity());

        $german = $this->getFaqEntity();
        $german->setId($english->getId())->setLanguage('de')->setSolutionId($english->getSolutionId());
        $this->createTrackedFaq($german);

        $this->assertSame($english->getSolutionId(), $this->faq->getSolutionIdByFaqId($english->getId()));
    }

    public function testGetSolutionIdByFaqIdReturnsNullForUnknownFaq(): void
    {
        $this->assertNull($this->faq->getSolutionIdByFaqId(999999999));
    }

    public function testHasTranslation(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());

        $this->assertTrue($this->faq->hasTranslation($faqEntity->getId(), $faqEntity->getLanguage()));
        $this->assertFalse($this->faq->hasTranslation($faqEntity->getId(), 'de'));
    }

    public function testIsActive(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());

        $this->assertTrue($this->faq->isActive($faqEntity->getId(), $faqEntity->getLanguage()));
    }

    public function testGetRecordBySolutionIdReturnsVisiblePublicFaq(): void
    {
        $faqEntity = $this->createFaqWithSolutionId(42);
        $this->grantPublicAccess($faqEntity);

        $record = $this->faq->getIdFromSolutionId(42);
        $this->assertNotEmpty($record);
        $this->assertIsArray($record);
        $this->assertGreaterThan(0, (int) $record['id']);
        $this->assertEquals($faqEntity->getId(), (int) $record['id']);
        $this->assertSame(1, (int) $record['category_id']);

        $this->faq->getFaqBySolutionId(42);
        $this->assertArrayHasKey('solution_id', $this->faq->faqRecord);
        $this->assertEquals(42, (int) $this->faq->faqRecord['solution_id']);
    }

    public function testGetRecordBySolutionIdDoesNotReturnFaqRestrictedToAnotherUser(): void
    {
        $faqEntity = $this->createFaqWithSolutionId(84);
        $this->grantUserAccess($faqEntity, 1);

        $this->assertSame([], $this->faq->getIdFromSolutionId(84));

        $this->faq->getFaqBySolutionId(84);

        $this->assertSame([], $this->faq->faqRecord);
    }

    public function testGetRecordBySolutionIdReturnsFaqForAuthorizedUser(): void
    {
        $faqEntity = $this->createFaqWithSolutionId(126);
        $this->grantUserAccess($faqEntity, 23);

        $this->faq->setUser(23);

        $record = $this->faq->getIdFromSolutionId(126);

        $this->assertNotEmpty($record);
        $this->assertSame($faqEntity->getId(), (int) $record['id']);
        $this->assertSame(1, (int) $record['category_id']);

        $this->faq->getFaqBySolutionId(126);

        $this->assertSame(126, (int) $this->faq->faqRecord['solution_id']);
        $this->assertSame($faqEntity->getQuestion(), strip_tags((string) $this->faq->faqRecord['title']));
    }

    public function testGetRecordBySolutionIdReturnsFaqForAuthorizedGroup(): void
    {
        $this->configuration->set('security.permLevel', 'medium');
        $groupConfiguration = new Configuration($this->configuration->getDb());
        $groupConfiguration->set('security.permLevel', 'medium');
        $groupConfiguration->setLanguage($this->configuration->getLanguage());
        $faq = new Faq($groupConfiguration);

        $faqEntity = $this->createFaqWithSolutionId(168, $faq);
        // Open to all users, restricted to group 7: both dimensions have to match.
        $this->grantPublicAccess($faqEntity);
        $this->grantGroupAccess($faqEntity, 7);

        $this->assertSame([], $faq->getIdFromSolutionId(168));

        // Every requester is a member of group -1, see MediumPermissionRepository::getUserGroups()
        $faq->setGroups([-1, 7]);

        $record = $faq->getIdFromSolutionId(168);

        $this->assertNotEmpty($record);
        $this->assertSame($faqEntity->getId(), (int) $record['id']);
        $this->assertSame(1, (int) $record['category_id']);

        $faq->getFaqBySolutionId(168);

        $this->assertSame(168, (int) $faq->faqRecord['solution_id']);
    }

    public function testIsFaqAccessibleForUserReturnsTrueForVisiblePublicFaq(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantPublicAccess($faqEntity);

        $this->assertTrue($this->faq->isFaqAccessibleForUser($faqEntity->getId()));
    }

    public function testIsFaqAccessibleForUserReturnsFalseForFaqRestrictedToAnotherUser(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantUserAccess($faqEntity, 1);

        // Anonymous requester (user -1) must not see a FAQ restricted to user 1.
        $this->assertFalse($this->faq->isFaqAccessibleForUser($faqEntity->getId()));
    }

    public function testIsFaqAccessibleForUserReturnsTrueForAuthorizedUser(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantUserAccess($faqEntity, 23);

        $this->faq->setUser(23);

        $this->assertTrue($this->faq->isFaqAccessibleForUser($faqEntity->getId()));
    }

    public function testIsFaqAccessibleForUserReturnsFalseForInactiveFaq(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setActive(false);
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantPublicAccess($faqEntity);

        $this->assertFalse($this->faq->isFaqAccessibleForUser($faqEntity->getId()));
    }

    /**
     * Security regression: an attachment of a draft FAQ must not be downloadable even though
     * the requester holds "dlattachment" and the record ACL is public (-1). The download
     * endpoint gates on this check with the attachment's own record language.
     */
    public function testIsFaqAccessibleForUserReturnsFalseForDraftFaqWithPublicAcl(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setActive(false);
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantPublicAccess($faqEntity);

        $this->faq->setUser(23);

        $this->assertFalse($this->faq->isFaqAccessibleForUser($faqEntity->getId(), 'en'));
    }

    public function testIsFaqAccessibleForUserReturnsFalseForNotYetPublishedFaq(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantPublicAccess($faqEntity);
        $this->setPublicationWindow($faqEntity, '99990101000000', '99991231235959');

        $this->assertFalse($this->faq->isFaqAccessibleForUser($faqEntity->getId(), 'en'));
    }

    public function testIsFaqAccessibleForUserReturnsFalseForExpiredFaq(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantPublicAccess($faqEntity);
        $this->setPublicationWindow($faqEntity, '00000000000000', '20200101000000');

        $this->assertFalse($this->faq->isFaqAccessibleForUser($faqEntity->getId(), 'en'));
    }

    public function testIsFaqAccessibleForUserUsesGivenRecordLanguage(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantPublicAccess($faqEntity);

        // The record only exists in "en"; checking it under its own language must succeed
        // regardless of the requester's UI language, while a language without a translation
        // must not be reported as accessible.
        $this->assertTrue($this->faq->isFaqAccessibleForUser($faqEntity->getId(), 'en'));
        $this->assertFalse($this->faq->isFaqAccessibleForUser($faqEntity->getId(), 'de'));
    }

    public function testIsFaqAccessibleForUserFallsBackToCurrentLanguageForEmptyLanguage(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantPublicAccess($faqEntity);

        $this->assertTrue($this->faq->isFaqAccessibleForUser($faqEntity->getId(), ''));
    }

    public function testIsFaqEditableForUserReturnsTrueForPublicFaq(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantPublicAccess($faqEntity);

        $this->faq->setUser(23);

        $this->assertTrue($this->faq->isFaqEditableForUser($faqEntity->getId(), 'en'));
    }

    /**
     * Security regression: an editor holding the global "edit FAQ" right must not be able
     * to modify a record that is restricted to another user (BOLA on PUT /faq/update).
     */
    public function testIsFaqEditableForUserReturnsFalseForFaqRestrictedToAnotherUser(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantUserAccess($faqEntity, 1);

        $this->faq->setUser(23);

        $this->assertFalse($this->faq->isFaqEditableForUser($faqEntity->getId(), 'en'));
    }

    public function testIsFaqEditableForUserReturnsTrueForAuthorizedUser(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantUserAccess($faqEntity, 23);

        $this->faq->setUser(23);

        $this->assertTrue($this->faq->isFaqEditableForUser($faqEntity->getId(), 'en'));
    }

    public function testIsFaqEditableForUserReturnsTrueForInactiveFaqOfAuthorizedUser(): void
    {
        // Unlike the public read path, editors must be able to work on unpublished records.
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setActive(false);
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantUserAccess($faqEntity, 23);

        $this->faq->setUser(23);

        $this->assertTrue($this->faq->isFaqEditableForUser($faqEntity->getId(), 'en'));
    }

    public function testIsFaqEditableForUserReturnsFalseForOtherLanguage(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantPublicAccess($faqEntity);

        $this->assertFalse($this->faq->isFaqEditableForUser($faqEntity->getId(), 'de'));
    }

    public function testIsFaqEditableForUserReturnsFalseForNonExistingFaq(): void
    {
        $this->faq->setUser(23);

        $this->assertFalse($this->faq->isFaqEditableForUser(987654321, 'en'));
    }

    public function testIsFaqEditableForUserRespectsGroupPermissions(): void
    {
        $this->configuration->set('security.permLevel', 'medium');
        $groupConfiguration = new Configuration($this->configuration->getDb());
        $groupConfiguration->set('security.permLevel', 'medium');
        $groupConfiguration->setLanguage($this->configuration->getLanguage());
        $faq = new Faq($groupConfiguration);

        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity, $faq)->getId());
        // Open to all users, restricted to group 7: both dimensions have to match.
        $this->grantPublicAccess($faqEntity);
        $this->grantGroupAccess($faqEntity, 7);

        $faq->setUser(23);
        $faq->setGroups([5]);
        $this->assertFalse($faq->isFaqEditableForUser($faqEntity->getId(), 'en'));

        $faq->setGroups([7]);
        $this->assertTrue($faq->isFaqEditableForUser($faqEntity->getId(), 'en'));
    }

    /**
     * Security regression: the category permissions separate the content management responsibilities.
     * An editor without access to the category of a FAQ must not be able to modify or delete it, even
     * if the FAQ itself is open to everybody (BOLA on the admin FAQ API).
     */
    public function testIsFaqEditableForUserRespectsGroupRestrictedCategory(): void
    {
        $faqEntity = $this->createFaqInCategories([9911]);
        $this->restrictCategory(9911, userId: -1, groupId: 7);

        try {
            $this->assertFalse(
                $this->createMediumFaq(23, [-1, 5])->isFaqEditableForUser($faqEntity->getId(), 'en'),
                'non-member',
            );
            $this->assertTrue(
                $this->createMediumFaq(23, [-1, 7])->isFaqEditableForUser($faqEntity->getId(), 'en'),
                'member',
            );
        } finally {
            $this->cleanUpCategoryFixture([9911], $faqEntity);
        }
    }

    public function testIsFaqEditableForUserRespectsUserRestrictedCategory(): void
    {
        $faqEntity = $this->createFaqInCategories([9911]);
        $this->restrictCategory(9911, userId: 42, groupId: -1);

        try {
            $this->assertFalse(
                $this->createMediumFaq(23, [-1])->isFaqEditableForUser($faqEntity->getId(), 'en'),
                'other user',
            );
            $this->assertTrue(
                $this->createMediumFaq(42, [-1])->isFaqEditableForUser($faqEntity->getId(), 'en'),
                'permitted user',
            );
        } finally {
            $this->cleanUpCategoryFixture([9911], $faqEntity);
        }
    }

    /**
     * Other than reading, modifying a FAQ requires access to every category it is listed in: a FAQ
     * shared between a restricted and a public category must not be writable through the public one.
     */
    public function testIsFaqEditableForUserRequiresAccessToAllCategories(): void
    {
        $faqEntity = $this->createFaqInCategories([9911, 9912]);
        $this->restrictCategory(9911, userId: -1, groupId: 7);
        $this->restrictCategory(9912, userId: -1, groupId: -1);

        try {
            $this->assertFalse(
                $this->createMediumFaq(23, [-1, 5])->isFaqEditableForUser($faqEntity->getId(), 'en'),
                'non-member',
            );
            $this->assertTrue(
                $this->createMediumFaq(23, [-1, 7])->isFaqEditableForUser($faqEntity->getId(), 'en'),
                'member',
            );
        } finally {
            $this->cleanUpCategoryFixture([9911, 9912], $faqEntity);
        }
    }

    public function testIsFaqEditableForUserIgnoresPublicationStateWithCategories(): void
    {
        $faqEntity = $this->createFaqInCategories([9911]);
        $this->restrictCategory(9911, userId: -1, groupId: 7);
        $this->configuration
            ->getDb()
            ->query(sprintf("UPDATE faqdata SET active = 'no' WHERE id = %d", $faqEntity->getId()));

        try {
            $this->assertTrue($this->createMediumFaq(23, [-1, 7])->isFaqEditableForUser($faqEntity->getId(), 'en'));
        } finally {
            $this->cleanUpCategoryFixture([9911], $faqEntity);
        }
    }

    public function testAreCategoriesWritableForUser(): void
    {
        $db = $this->configuration->getDb();
        foreach ([9921, 9922] as $categoryId) {
            $db->query(sprintf(
                'INSERT INTO faqcategories (id, lang, parent_id, name, description, user_id, group_id, active, show_home)'
                . " VALUES (%d, 'en', 0, 'Category %d', '', 1, -1, 1, 0)",
                $categoryId,
                $categoryId,
            ));
        }
        $this->restrictCategory(9921, userId: -1, groupId: -1);
        $this->restrictCategory(9922, userId: -1, groupId: 7);

        try {
            $nonMember = $this->createMediumFaq(23, [-1, 5]);
            $member = $this->createMediumFaq(23, [-1, 7]);

            $this->assertTrue($nonMember->areCategoriesWritableForUser([]), 'nothing to check');
            $this->assertTrue($nonMember->areCategoriesWritableForUser([9921]), 'public category');
            $this->assertTrue($nonMember->areCategoriesWritableForUser([9921, '9921']), 'duplicates');
            $this->assertFalse($nonMember->areCategoriesWritableForUser([9922]), 'restricted category');
            $this->assertFalse($nonMember->areCategoriesWritableForUser([9921, 9922]), 'mixed categories');
            $this->assertFalse($nonMember->areCategoriesWritableForUser([987654]), 'non-existing category');
            $this->assertTrue($member->areCategoriesWritableForUser([9921, 9922]), 'member');
        } finally {
            $db->query('DELETE FROM faqcategories WHERE id IN (9921, 9922)');
            $db->query('DELETE FROM faqcategory_user WHERE category_id IN (9921, 9922)');
            $db->query('DELETE FROM faqcategory_group WHERE category_id IN (9921, 9922)');
            $this->configuration->set('security.permLevel', 'basic');
        }
    }

    public function testGetAllAvailableFaqsByCategoryIdSanitizesLanguageAndSorting(): void
    {
        Language::$language = "en' OR 1=1 -- ";

        $result = $this->faq->getAllAvailableFaqsByCategoryId(
            1,
            'id DESC; DROP TABLE faqdata; --',
            'DESC; DROP TABLE faqdata; --',
        );

        $this->assertSame([], $result);
        $this->assertStringContainsString("en'' or 1=1 -- ", $this->configuration->getDb()->log());
        $this->assertStringContainsString('ORDER BY', $this->configuration->getDb()->log());
        $this->assertStringContainsString('fd.id ASC', $this->configuration->getDb()->log());
        $this->assertStringNotContainsString('DROP TABLE', $this->configuration->getDb()->log());
    }

    public function testGetFaqsByIdsNormalizesIdLists(): void
    {
        Language::$language = 'en';

        $result = $this->faq->getFaqsByIds(['1) OR 1=1 -- ', '2']);

        $this->assertSame([], $result);
        $this->assertStringContainsString('fd.id IN (1, 2)', $this->configuration->getDb()->log());
        $this->assertStringNotContainsString('OR 1=1', $this->configuration->getDb()->log());
    }

    public function testIsFaqRecordVisibleReturnsTrueForActivePublicFaq(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantPublicAccess($faqEntity);

        $this->faq->getFaq($faqEntity->getId());

        $this->assertTrue($this->faq->isFaqRecordVisible());
    }

    public function testIsFaqRecordVisibleReturnsFalseForInactiveFaq(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setActive(false);
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantPublicAccess($faqEntity);

        $this->faq->getFaq($faqEntity->getId());

        // getFaq() still loads the metadata of an inactive FAQ and only masks the answer, so the
        // visibility check is the only thing keeping the title out of a public response.
        $this->assertSame($faqEntity->getQuestion(), strip_tags((string) $this->faq->faqRecord['title']));
        $this->assertFalse($this->faq->isFaqRecordVisible());
    }

    public function testIsFaqRecordVisibleReturnsFalseForNotYetPublishedFaq(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantPublicAccess($faqEntity);
        $this->setPublicationWindow($faqEntity, '99990101000000', '99991231235959');

        $this->faq->getFaq($faqEntity->getId());

        $this->assertFalse($this->faq->isFaqRecordVisible());
    }

    public function testIsFaqRecordVisibleReturnsFalseForExpiredFaq(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantPublicAccess($faqEntity);
        $this->setPublicationWindow($faqEntity, '00000000000000', '20200101000000');

        $this->faq->getFaq($faqEntity->getId());

        $this->assertFalse($this->faq->isFaqRecordVisible());
    }

    public function testIsFaqRecordVisibleReturnsFalseForFaqRestrictedToAnotherUser(): void
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->grantUserAccess($faqEntity, 23);

        $this->faq->getFaq($faqEntity->getId());

        $this->assertFalse($this->faq->isFaqRecordVisible());
    }

    public function testIsFaqRecordVisibleReturnsFalseForNonExistingFaq(): void
    {
        $this->faq->getFaq(999_999);

        $this->assertSame(42, (int) $this->faq->faqRecord['solution_id']);
        $this->assertFalse($this->faq->isFaqRecordVisible());
    }

    public function testGetAllFaqsOnlyPublishedHidesScheduledAndExpiredFaqs(): void
    {
        $visible = $this->createPublicFaqWithWindow('00000000000000', '99991231235959');
        $scheduled = $this->createPublicFaqWithWindow('99990101000000', '99991231235959');
        $expired = $this->createPublicFaqWithWindow('00000000000000', '20200101000000');

        $this->faq->getAllFaqs(FAQ_SORTING_TYPE_FAQID, ['fd.lang' => 'en'], 'ASC', onlyPublished: true);
        $ids = array_map(intval(...), array_column($this->faq->faqRecords, 'id'));

        $this->assertContains($visible->getId(), $ids);
        $this->assertNotContains($scheduled->getId(), $ids);
        $this->assertNotContains($expired->getId(), $ids);
    }

    public function testGetAllFaqsOnlyPublishedWorksWithEmptyCondition(): void
    {
        $visible = $this->createPublicFaqWithWindow('00000000000000', '99991231235959');
        $scheduled = $this->createPublicFaqWithWindow('99990101000000', '99991231235959');

        $this->faq->getAllFaqs(FAQ_SORTING_TYPE_FAQID, [], 'ASC', onlyPublished: true);
        $ids = array_map(intval(...), array_column($this->faq->faqRecords, 'id'));

        $this->assertContains($visible->getId(), $ids);
        $this->assertNotContains($scheduled->getId(), $ids);
    }

    public function testGetAllFaqsMasksAnswerOfNotYetPublishedFaq(): void
    {
        $scheduled = $this->createPublicFaqWithWindow('99990101000000', '99991231235959');

        $this->faq->getAllFaqs(FAQ_SORTING_TYPE_FAQID, ['fd.lang' => 'en']);

        $records = array_values(array_filter(
            $this->faq->faqRecords,
            static fn(array $record): bool => (int) $record['id'] === $scheduled->getId(),
        ));

        $this->assertCount(1, $records);
        $this->assertSame(Translation::get(key: 'err_inactiveArticle'), $records[0]['content']);
    }

    public function testGetStickyFaqsDataHidesScheduledAndExpiredFaqs(): void
    {
        $this->configuration->set('main.referenceURL', 'https://example.com/');

        $visible = $this->createPublicFaqWithWindow('00000000000000', '99991231235959');
        $scheduled = $this->createPublicFaqWithWindow('99990101000000', '99991231235959');
        $expired = $this->createPublicFaqWithWindow('00000000000000', '20200101000000');

        $db = $this->configuration->getDb();
        foreach ([$visible, $scheduled, $expired] as $faqEntity) {
            $db->query(sprintf('DELETE FROM faqvisits WHERE id = %d', $faqEntity->getId()));
            $db->query(sprintf(
                "INSERT INTO faqvisits (id, lang, visits, last_visit) VALUES (%d, 'en', 1, %d)",
                $faqEntity->getId(),
                time(),
            ));
        }

        $ids = array_map(intval(...), array_column($this->faq->getStickyFaqsData(), 'id'));

        foreach ([$visible, $scheduled, $expired] as $faqEntity) {
            $db->query(sprintf('DELETE FROM faqvisits WHERE id = %d', $faqEntity->getId()));
        }

        $this->assertContains($visible->getId(), $ids);
        $this->assertNotContains($scheduled->getId(), $ids);
        $this->assertNotContains($expired->getId(), $ids);
    }

    public function testGetForExportOnlyReturnsFaqsTheRequesterMayRead(): void
    {
        $db = $this->configuration->getDb();
        $db->query('INSERT INTO faqcategory_user (category_id, user_id) VALUES (9901, -1)');
        $db->query('INSERT INTO faqcategory_user (category_id, user_id) VALUES (9902, 42)');

        $public = $this->createFaqForExport(categoryId: 9901, userId: -1);
        $userRestricted = $this->createFaqForExport(categoryId: 9901, userId: 42);
        $categoryRestricted = $this->createFaqForExport(categoryId: 9902, userId: -1);

        $export = fn(Faq $faq): array => array_map(
            intval(...),
            array_column($faq->get(queryType: 'faq_export_json', categoryId: 0, downwards: true, lang: 'en'), 'id'),
        );

        $unbound = $export(new Faq($this->configuration));
        $otherUser = $export((new Faq($this->configuration))->setUser(7));
        $owner = $export((new Faq($this->configuration))->setUser(42));
        $unrestricted = $export(
            (new Faq($this->configuration))
                ->setUser(7)
                ->setUnrestrictedRead(true),
        );

        foreach ([$public, $userRestricted, $categoryRestricted] as $faqEntity) {
            $db->query(sprintf('DELETE FROM faqvisits WHERE id = %d', $faqEntity->getId()));
            $db->query(sprintf('DELETE FROM faqdata_user WHERE record_id = %d', $faqEntity->getId()));
            $db->query(sprintf('DELETE FROM faqcategoryrelations WHERE record_id = %d', $faqEntity->getId()));
        }

        $db->query('DELETE FROM faqcategory_user WHERE category_id IN (9901, 9902)');

        foreach ([$unbound, $otherUser] as $ids) {
            $this->assertContains($public->getId(), $ids);
            $this->assertNotContains($userRestricted->getId(), $ids);
            $this->assertNotContains($categoryRestricted->getId(), $ids);
        }

        foreach ([$owner, $unrestricted] as $ids) {
            $this->assertContains($public->getId(), $ids);
            $this->assertContains($userRestricted->getId(), $ids);
            $this->assertContains($categoryRestricted->getId(), $ids);
        }
    }

    public function testGetForExportHidesScheduledAndExpiredFaqs(): void
    {
        $db = $this->configuration->getDb();
        $db->query('INSERT INTO faqcategory_user (category_id, user_id) VALUES (9901, -1)');

        $visible = $this->createFaqForExport(categoryId: 9901, userId: -1);
        $scheduled = $this->createFaqForExport(categoryId: 9901, userId: -1);
        $expired = $this->createFaqForExport(categoryId: 9901, userId: -1);
        $this->setPublicationWindow($visible, '00000000000000', '99991231235959');
        $this->setPublicationWindow($scheduled, '99990101000000', '99991231235959');
        $this->setPublicationWindow($expired, '00000000000000', '20200101000000');

        $export = fn(Faq $faq, string $queryType): array => array_map(
            intval(...),
            array_column($faq->get(queryType: $queryType, categoryId: 0, downwards: true, lang: 'en'), 'id'),
        );

        $restricted = [
            $export((new Faq($this->configuration))->setUser(7), 'faq_export_json'),
            $export((new Faq($this->configuration))->setUser(7), 'faq_export_pdf'),
        ];
        $unrestricted = $export(
            (new Faq($this->configuration))
                ->setUser(7)
                ->setUnrestrictedRead(true),
            'faq_export_json',
        );

        foreach ([$visible, $scheduled, $expired] as $faqEntity) {
            $db->query(sprintf('DELETE FROM faqvisits WHERE id = %d', $faqEntity->getId()));
            $db->query(sprintf('DELETE FROM faqdata_user WHERE record_id = %d', $faqEntity->getId()));
            $db->query(sprintf('DELETE FROM faqcategoryrelations WHERE record_id = %d', $faqEntity->getId()));
        }

        $db->query('DELETE FROM faqcategory_user WHERE category_id = 9901');

        foreach ($restricted as $ids) {
            $this->assertContains($visible->getId(), $ids);
            $this->assertNotContains($scheduled->getId(), $ids);
            $this->assertNotContains($expired->getId(), $ids);
        }

        $this->assertContains($visible->getId(), $unrestricted);
        $this->assertContains($scheduled->getId(), $unrestricted);
        $this->assertContains($expired->getId(), $unrestricted);
    }

    /**
     * The permissions of the category override the permissions of the FAQ itself: a FAQ that is open to
     * everybody must not be readable through any record read path if its only category is restricted.
     */
    public function testRecordReadPathsHideFaqOfGroupRestrictedCategory(): void
    {
        $faqEntity = $this->createFaqInCategories([9911]);
        $this->restrictCategory(9911, userId: -1, groupId: 7);
        $faqId = $faqEntity->getId();

        try {
            $requesters = [
                'anonymous' => [-1, [-1], false],
                'non-member' => [23, [-1, 5], false],
                'member' => [23, [-1, 7], true],
            ];

            foreach ($requesters as $name => [$userId, $groups, $expected]) {
                $this->assertSame($expected, $this->readPaths($userId, $groups, $faqId, 9911), $name);
            }
        } finally {
            $this->cleanUpCategoryFixture([9911], $faqEntity);
        }
    }

    public function testRecordReadPathsHideFaqOfUserRestrictedCategory(): void
    {
        $faqEntity = $this->createFaqInCategories([9911]);
        $this->restrictCategory(9911, userId: 42, groupId: -1);
        $faqId = $faqEntity->getId();

        try {
            $this->assertFalse($this->readPaths(-1, [-1], $faqId, 9911), 'anonymous');
            $this->assertFalse($this->readPaths(23, [-1], $faqId, 9911), 'other user');
            $this->assertTrue($this->readPaths(42, [-1], $faqId, 9911), 'permitted user');
        } finally {
            $this->cleanUpCategoryFixture([9911], $faqEntity);
        }
    }

    /**
     * A FAQ listed in a restricted and in a public category stays readable through the public one, but
     * must not be returned in the context of the restricted category.
     */
    public function testFaqInRestrictedAndPublicCategoryIsOnlyReadableThroughPublicCategory(): void
    {
        $faqEntity = $this->createFaqInCategories([9911, 9912]);
        $this->restrictCategory(9911, userId: -1, groupId: 7);
        $this->restrictCategory(9912, userId: -1, groupId: -1);
        $faqId = $faqEntity->getId();

        try {
            $faq = $this->createMediumFaq(-1, [-1]);

            $faq->getFaq($faqId);
            $this->assertTrue($faq->isFaqRecordVisible());
            $this->assertTrue($faq->isFaqAccessibleForUser($faqId, 'en'));
            $this->assertNotSame([], $faq->getFaqByIdAndCategoryId($faqId, 9912));
            $this->assertSame([], $faq->getFaqByIdAndCategoryId($faqId, 9911));
            $this->assertSame([], $faq->getAllAvailableFaqsByCategoryId(9911));

            $faq->getAllFaqs(FAQ_SORTING_TYPE_CATID_FAQID, ['fd.id' => (string) $faqId], onlyPublished: true);
            $this->assertSame([9912], array_map(intval(...), array_column($faq->faqRecords, 'category_id')));
        } finally {
            $this->cleanUpCategoryFixture([9911, 9912], $faqEntity);
        }
    }

    /**
     * Runs every record read path and returns whether the FAQ was readable. Fails if the paths disagree.
     *
     * @param int[] $groups
     */
    private function readPaths(int $userId, array $groups, int $faqId, int $categoryId): bool
    {
        $faq = $this->createMediumFaq($userId, $groups);
        $ids = static fn(array $records): array => array_map(intval(...), array_column($records, 'id'));

        $faq->getFaq($faqId);
        $results = ['getFaq' => $faq->isFaqRecordVisible()];

        $faq->faqRecord = [];
        $faq->getFaqBySolutionId(990011);
        $results['getFaqBySolutionId'] = $faq->isFaqRecordVisible();

        $results['getIdFromSolutionId'] = $faq->getIdFromSolutionId(990011) !== [];
        $results['isFaqAccessibleForUser'] = $faq->isFaqAccessibleForUser($faqId, 'en');
        $results['getFaqByIdAndCategoryId'] = $faq->getFaqByIdAndCategoryId($faqId, $categoryId) !== [];
        $results['getFaqsByIds'] = in_array($faqId, array_column($faq->getFaqsByIds([$faqId]), 'record_id'), true);
        $results['getAllAvailableFaqsByCategoryId'] = in_array(
            $faqId,
            array_map(intval(...), array_column($faq->getAllAvailableFaqsByCategoryId($categoryId), 'record_id')),
            true,
        );
        $results['renderFaqsByCategoryId'] = str_contains($faq->renderFaqsByCategoryId($categoryId), '<ul');
        $results['renderFaqsByFaqIds'] = $faq->renderFaqsByFaqIds([$faqId]) !== [];
        $results['getStickyFaqsData'] = in_array($faqId, $ids($faq->getStickyFaqsData()), true);

        $faq->getAllFaqs(
            FAQ_SORTING_TYPE_CATID_FAQID,
            ['lang' => 'en', 'fcr.category_id' => 'IS NOT NULL'],
            onlyPublished: true,
        );
        $results['getAllFaqs'] = in_array($faqId, $ids($faq->faqRecords), true);

        $distinct = array_unique($results);
        $this->assertCount(1, $distinct, 'Read paths disagree: ' . json_encode($results));

        return reset($distinct);
    }

    /**
     * @param int[] $groups
     */
    private function createMediumFaq(int $userId, array $groups): Faq
    {
        $this->configuration->set('security.permLevel', 'medium');
        $this->configuration->set('main.referenceURL', 'https://example.com/');
        $configuration = new Configuration($this->configuration->getDb());
        $configuration->set('security.permLevel', 'medium');
        $configuration->setLanguage($this->configuration->getLanguage());

        return (new Faq($configuration))
            ->setUser($userId)
            ->setGroups($groups);
    }

    /**
     * Creates an active sticky FAQ that is open to all users and groups and lists it in the given categories.
     *
     * @param int[] $categoryIds
     */
    private function createFaqInCategories(array $categoryIds): FaqEntity
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setSolutionId(990011);
        $faqEntity = $this->createTrackedFaq($faqEntity);
        $this->grantPublicAccess($faqEntity);
        $this->grantGroupAccess($faqEntity, -1);

        foreach ($categoryIds as $categoryId) {
            $this->addCategoryRelation($faqEntity, $categoryId);
        }

        $db = $this->configuration->getDb();
        $db->query(sprintf('DELETE FROM faqvisits WHERE id = %d', $faqEntity->getId()));
        $db->query(sprintf(
            "INSERT INTO faqvisits (id, lang, visits, last_visit) VALUES (%d, 'en', 1, %d)",
            $faqEntity->getId(),
            time(),
        ));

        return $faqEntity;
    }

    private function restrictCategory(int $categoryId, int $userId, int $groupId): void
    {
        $db = $this->configuration->getDb();
        $db->query(sprintf(
            'INSERT INTO faqcategory_user (category_id, user_id) VALUES (%d, %d)',
            $categoryId,
            $userId,
        ));
        $db->query(sprintf(
            'INSERT INTO faqcategory_group (category_id, group_id) VALUES (%d, %d)',
            $categoryId,
            $groupId,
        ));
    }

    /**
     * @param int[] $categoryIds
     */
    private function cleanUpCategoryFixture(array $categoryIds, FaqEntity $faqEntity): void
    {
        $db = $this->configuration->getDb();
        $categoryList = implode(', ', $categoryIds);
        $db->query(sprintf('DELETE FROM faqcategory_user WHERE category_id IN (%s)', $categoryList));
        $db->query(sprintf('DELETE FROM faqcategory_group WHERE category_id IN (%s)', $categoryList));
        $db->query(sprintf('DELETE FROM faqcategoryrelations WHERE category_id IN (%s)', $categoryList));
        $db->query(sprintf('DELETE FROM faqvisits WHERE id = %d', $faqEntity->getId()));
        $db->query(sprintf('DELETE FROM faqdata_user WHERE record_id = %d', $faqEntity->getId()));
        $db->query(sprintf('DELETE FROM faqdata_group WHERE record_id = %d', $faqEntity->getId()));
        $this->configuration->set('security.permLevel', 'basic');
    }

    private function createFaqForExport(int $categoryId, int $userId): FaqEntity
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->addCategoryRelation($faqEntity, $categoryId);
        $this->grantUserAccess($faqEntity, $userId);

        $db = $this->configuration->getDb();
        $db->query(sprintf('DELETE FROM faqvisits WHERE id = %d', $faqEntity->getId()));
        $db->query(sprintf(
            "INSERT INTO faqvisits (id, lang, visits, last_visit) VALUES (%d, 'en', 1, %d)",
            $faqEntity->getId(),
            time(),
        ));

        return $faqEntity;
    }

    private function createPublicFaqWithWindow(string $dateStart, string $dateEnd): FaqEntity
    {
        $faqEntity = $this->getFaqEntity();
        $faqEntity->setId($this->createTrackedFaq($faqEntity)->getId());
        $this->addCategoryRelation($faqEntity);
        $this->grantPublicAccess($faqEntity);
        $this->setPublicationWindow($faqEntity, $dateStart, $dateEnd);

        return $faqEntity;
    }

    private function setPublicationWindow(FaqEntity $faqEntity, string $dateStart, string $dateEnd): void
    {
        $this->configuration
            ->getDb()
            ->query(sprintf(
                "UPDATE faqdata SET date_start = '%s', date_end = '%s' WHERE id = %d",
                $dateStart,
                $dateEnd,
                $faqEntity->getId(),
            ));
    }

    private function getFaqEntity(): FaqEntity
    {
        $faqEntity = new FaqEntity();
        $faqEntity
            ->setRevisionId(0)
            ->setLanguage('en')
            ->setActive(true)
            ->setSticky(true)
            ->setKeywords('Keywords')
            ->setQuestion('Question')
            ->setAnswer('Answer')
            ->setAuthor('Author')
            ->setEmail('foo@bar.baz')
            ->setComment(true)
            ->setNotes('')
            ->setUpdatedDate(new DateTime());

        return $faqEntity;
    }

    private function createFaqWithSolutionId(int $solutionId, ?Faq $faq = null): FaqEntity
    {
        $faq ??= $this->faq;

        $faqEntity = $this->getFaqEntity();
        $faqEntity->setSolutionId($solutionId);
        $faqEntity = $this->createTrackedFaq($faqEntity, $faq);
        $this->addCategoryRelation($faqEntity);

        return $faqEntity;
    }

    private function createTrackedFaq(FaqEntity $faqEntity, ?Faq $faq = null): FaqEntity
    {
        $faq ??= $this->faq;

        $createdFaq = $faq->create($faqEntity);
        $this->trackFaqForCleanup($createdFaq);

        return $createdFaq;
    }

    private function trackFaqForCleanup(FaqEntity $faqEntity): void
    {
        if (is_null($faqEntity->getId())) {
            return;
        }

        $this->createdFaqs[$faqEntity->getId() . ':' . $faqEntity->getLanguage()] = [
            'id' => $faqEntity->getId(),
            'lang' => $faqEntity->getLanguage(),
        ];
    }

    private function addCategoryRelation(FaqEntity $faqEntity, int $categoryId = 1): void
    {
        $this->configuration
            ->getDb()
            ->query(sprintf(
                "INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang) VALUES (%d, '%s', %d, '%s')",
                $categoryId,
                $this->configuration->getDb()->escape($faqEntity->getLanguage()),
                $faqEntity->getId(),
                $this->configuration->getDb()->escape($faqEntity->getLanguage()),
            ));
    }

    private function countRows(string $table, string $column, int $value): int
    {
        $db = $this->configuration->getDb();
        $result = $db->query(sprintf('SELECT %s FROM %s WHERE %s = %d', $column, $table, $column, $value));

        return $db->numRows($result);
    }

    private function grantPublicAccess(FaqEntity $faqEntity): void
    {
        $this->grantUserAccess($faqEntity, -1);
    }

    private function grantUserAccess(FaqEntity $faqEntity, int $userId): void
    {
        $this->configuration
            ->getDb()
            ->query(sprintf(
                'INSERT INTO faqdata_user (record_id, user_id) VALUES (%d, %d)',
                $faqEntity->getId(),
                $userId,
            ));
    }

    private function grantGroupAccess(FaqEntity $faqEntity, int $groupId): void
    {
        $this->configuration
            ->getDb()
            ->query(sprintf(
                'INSERT INTO faqdata_group (record_id, group_id) VALUES (%d, %d)',
                $faqEntity->getId(),
                $groupId,
            ));
    }
}
