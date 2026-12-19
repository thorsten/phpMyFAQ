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
}
