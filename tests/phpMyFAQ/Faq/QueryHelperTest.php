<?php

namespace phpMyFAQ\Faq;

use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Language;
use phpMyFAQ\Translation;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;

#[AllowMockObjectsWithoutExpectations]
class QueryHelperTest extends TestCase
{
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

        $configuration = Configuration::getConfigurationInstance();
        $language = new Language($configuration, $this->createStub(Session::class));
        $language->setLanguageWithDetection('language_en.php');

        $configuration->setLanguage($language);
    }

    public function testQueryPermissionWithoutGroupSupport(): void
    {
        $user = 42;
        $groups = [1, 2, 3];
        $queryHelper = new QueryHelper($user, $groups);

        $expectedQuery = 'AND ( fdu.user_id = 42 OR fdu.user_id = -1 )';
        $this->assertEquals($expectedQuery, $queryHelper->queryPermission());
    }

    public function testQueryPermissionWithGroupSupport(): void
    {
        $user = 42;
        $groups = [1, 2, 3];
        $queryHelper = new QueryHelper($user, $groups);

        $expectedQuery = 'AND fdg.group_id IN (1, 2, 3) AND ( fdu.user_id = -1 OR fdu.user_id = 42 )';
        $this->assertEquals($expectedQuery, $queryHelper->queryPermission(true));
    }

    /**
     * A FAQ restricted to a single user keeps the group row "all" (-1), which every requester matches. The
     * group clause must therefore never be able to satisfy the filter on its own.
     */
    public function testQueryPermissionWithGroupSupportRequiresUserAndGroupDimension(): void
    {
        $loggedIn = (new QueryHelper(42, [-1]))->queryPermission(true);
        $guest = (new QueryHelper(-1, [-1]))->queryPermission(true);

        $this->assertStringNotContainsString('OR fdg.group_id', $loggedIn);
        $this->assertStringContainsString('fdg.group_id IN (-1) AND', $loggedIn);
        $this->assertStringContainsString('fdg.group_id IN (-1) AND fdu.user_id = -1', $guest);
    }

    public function testQueryPermissionWithNegativeUserAndGroupSupport(): void
    {
        $user = -1;
        $groups = [1, 2, 3];
        $queryHelper = new QueryHelper($user, $groups);

        $expectedQuery = 'AND fdg.group_id IN (1, 2, 3) AND fdu.user_id = -1';
        $this->assertEquals($expectedQuery, $queryHelper->queryPermission(true));
    }

    public function testQueryPermissionWithNegativeUserAndNoGroupSupport(): void
    {
        $user = -1;
        $groups = [1, 2, 3];
        $queryHelper = new QueryHelper($user, $groups);

        $expectedQuery = 'AND fdu.user_id = -1';
        $this->assertEquals($expectedQuery, $queryHelper->queryPermission());
    }

    public function testGetQuery(): void
    {
        $user = -1;
        $groups = [1, 2, 3];
        $queryHelper = new QueryHelper($user, $groups);

        // Define the input values
        $queryType = 'export_pdf';
        $categoryId = 1;
        $bDownwards = true;
        $lang = 'en';
        $date = '2022-01-01';
        $faqId = 0;

        // Call the method under test
        $result = $queryHelper->getQuery(
            $queryType,
            $categoryId,
            $bDownwards,
            $lang,
            $date,
            $faqId,
            unrestricted: true,
        );

        // Define the expected SQL query string
        $expectedQuery =
            '
            SELECT
                fd.id AS id,
                fd.solution_id AS solution_id,
                fd.revision_id AS revision_id,
                fd.lang AS lang,
                fcr.category_id AS category_id,
                fd.active AS active,
                fd.sticky AS sticky,
                fd.keywords AS keywords,
                fd.thema AS thema,
                fd.content AS content,
                fd.author AS author,
                fd.email AS email,
                fd.comment AS comment,
                fd.updated AS updated,
                fd.notes AS notes,
                fv.visits AS visits,
                fv.last_visit AS last_visit
            FROM
                '
            . Database::getTablePrefix()
            . 'faqdata fd,
                '
            . Database::getTablePrefix()
            . 'faqvisits fv,
                '
            . Database::getTablePrefix()
            . "faqcategoryrelations fcr
            WHERE
                fd.id = fcr.record_id
            AND
                fd.lang = fcr.record_lang
            AND fd.id = fv.id
            AND
                fd.lang = fv.lang AND (fcr.category_id = 1) AND fd.lang = 'en' AND fd.active = 'yes'
ORDER BY fcr.category_id, fd.id";

        // Perform the assertion
        $this->assertSame($expectedQuery, $result);
    }

    public function testGetQueryRestrictsExportToReadableFaqsByDefault(): void
    {
        $queryHelper = new QueryHelper(-1, [-1]);
        $prefix = Database::getTablePrefix();

        foreach (['faq_export_json', 'faq_export_pdf', 'faq_default'] as $queryType) {
            $result = $queryHelper->getQuery($queryType, 0, true, 'en', '');

            $this->assertMatchesRegularExpression(
                "/fd\\.active = 'yes' AND fd\\.date_start <= '\\d{14}' AND fd\\.date_end >= '\\d{14}' AND EXISTS/",
                $result,
            );
            $this->assertStringContainsString(
                'AND EXISTS (SELECT 1 FROM '
                . $prefix
                . 'faqdata_user fdu WHERE fdu.record_id = fd.id AND fdu.user_id IN (-1))'
                . ' AND EXISTS (SELECT 1 FROM '
                . $prefix
                . 'faqcategory_user fcu WHERE fcu.category_id = fcr.category_id AND fcu.user_id IN (-1))'
                . "\nORDER BY",
                $result,
            );
            $this->assertStringNotContainsString('faqdata_group', $result);
        }
    }

    public function testGetQueryOnlyLiftsPublicationWindowForUnrestrictedRequesters(): void
    {
        $queryHelper = new QueryHelper(42, [-1]);

        $unrestricted = $queryHelper->getQuery('faq_export_pdf', 0, true, 'en', '', unrestricted: true);

        $this->assertStringContainsString("fd.active = 'yes'", $unrestricted);
        $this->assertStringNotContainsString('date_start', $unrestricted);
        $this->assertStringNotContainsString('EXISTS', $unrestricted);
    }

    public function testGetQueryWithGroupSupportRequiresUserAndGroupDimension(): void
    {
        $queryHelper = new QueryHelper(42, [3, 5]);
        $prefix = Database::getTablePrefix();

        $result = $queryHelper->getQuery('faq_export_json', 0, true, 'en', '', hasGroupSupport: true);

        $this->assertStringContainsString(
            'AND EXISTS (SELECT 1 FROM '
            . $prefix
            . 'faqdata_user fdu WHERE fdu.record_id = fd.id AND fdu.user_id IN (-1, 42))'
            . ' AND EXISTS (SELECT 1 FROM '
            . $prefix
            . 'faqcategory_user fcu WHERE fcu.category_id = fcr.category_id AND fcu.user_id IN (-1, 42))'
            . ' AND EXISTS (SELECT 1 FROM '
            . $prefix
            . 'faqdata_group fdg WHERE fdg.record_id = fd.id AND fdg.group_id IN (3, 5))'
            . ' AND EXISTS (SELECT 1 FROM '
            . $prefix
            . 'faqcategory_group fcg WHERE fcg.category_id = fcr.category_id AND fcg.group_id IN (3, 5))',
            $result,
        );
    }

    public function testQueryPermissionExistsNormalizesGroupIds(): void
    {
        $queryHelper = new QueryHelper(-1, ['1) OR 1=1 -- ', '2']);

        $clause = $queryHelper->queryPermissionExists(true);

        $this->assertStringContainsString('fdg.group_id IN (1, 2)', $clause);
        $this->assertStringNotContainsString('OR 1=1', $clause);
    }

    public function testQueryPermissionNormalizesGroupIds(): void
    {
        $queryHelper = new QueryHelper(-1, ['1) OR 1=1 -- ', '2']);

        $this->assertSame('AND fdg.group_id IN (1, 2) AND fdu.user_id = -1', $queryHelper->queryPermission(true));
    }
}
