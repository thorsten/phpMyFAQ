<?php

namespace phpMyFAQ\Faq;

use phpMyFAQ\Database;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CategoryReadGate::class)]
#[UsesClass(Database::class)]
final class CategoryReadGateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Database::setTablePrefix('');
    }

    public function testAnonymousRequesterIsOnlyAdmittedByGrantsForEverybody(): void
    {
        $condition = new CategoryReadGate(-1, [-1])->toCondition();

        $this->assertStringContainsString('pcg.group_id IN (-1)', $condition);
        $this->assertStringContainsString('pcu.user_id IN (-1)', $condition);
    }

    public function testKnownRequesterIsAdmittedByOwnGrantsToo(): void
    {
        $condition = new CategoryReadGate(42, [-1, 10])->toCondition();

        $this->assertStringContainsString('pcg.group_id IN (-1, 10)', $condition);
        $this->assertStringContainsString('pcu.user_id IN (-1, 42)', $condition);
    }

    public function testGroupIdsAreNormalizedToIntegers(): void
    {
        $condition = new CategoryReadGate(-1, ['-1) OR 1=1 -- ', '2'])->toCondition();

        $this->assertStringContainsString('pcg.group_id IN (-1, 2)', $condition);
        $this->assertStringNotContainsString('OR 1=1', $condition);
    }

    public function testRequesterWithoutGroupsIsTreatedAsEverybody(): void
    {
        $this->assertStringContainsString('pcg.group_id IN (-1)', new CategoryReadGate(-1, [])->toCondition());
    }

    public function testFragmentIsTheConditionAppendedWithAndForTheGivenAlias(): void
    {
        $gate = new CategoryReadGate(-1, [-1]);

        $this->assertSame(' AND ' . $gate->toCondition('d'), $gate->toSqlFragment('d'));
        $this->assertStringContainsString('pcr.record_id = d.id AND pcr.record_lang = d.lang', $gate->toCondition('d'));
    }

    public function testWriteFragmentRefusesAFaqWithASingleCategoryThatDoesNotAdmitTheRequester(): void
    {
        $fragment = new CategoryReadGate(42, [-1, 10])->toWriteSqlFragment('d');

        $this->assertStringStartsWith(
            ' AND NOT EXISTS (SELECT 1 FROM faqcategoryrelations pcr WHERE pcr.record_id = d.id'
            . ' AND pcr.record_lang = d.lang AND NOT (',
            $fragment,
        );
        $this->assertStringContainsString('pcg.category_id = pcr.category_id', $fragment);
        $this->assertStringContainsString('pcg.group_id IN (-1, 10)', $fragment);
        $this->assertStringContainsString('pcu.user_id IN (-1, 42)', $fragment);
    }

    public function testCategoryFragmentChecksTheGivenCategoryColumn(): void
    {
        $fragment = new CategoryReadGate(42, [-1])->toCategorySqlFragment('fc.id');

        $this->assertStringStartsWith(' AND ', $fragment);
        $this->assertStringContainsString('pcg.category_id = fc.id', $fragment);
        $this->assertStringContainsString('pcu.category_id = fc.id', $fragment);
        $this->assertStringNotContainsString('faqcategoryrelations', $fragment);
    }
}
