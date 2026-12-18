<?php

declare(strict_types=1);

namespace phpMyFAQ\Security\Delegation;

use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Permission\RightGrant;
use phpMyFAQ\Permission\RightScope;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(DelegationRule::class)]
#[CoversClass(DelegationVerdict::class)]
#[CoversClass(GrantHandOut::class)]
#[UsesNamespace('phpMyFAQ')]
final class DelegationRuleTest extends TestCase
{
    private const int RIGHT = 7;

    private DelegationRule $rule;

    protected function setUp(): void
    {
        $this->rule = new DelegationRule();
    }

    /**
     * @param array<int, RightScope> $scopes scope per held right id
     */
    private function delegator(array $scopes, bool $isSuperAdmin = false): Delegator
    {
        $permission = $this->createStub(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(static fn(int $userId, mixed $right): bool => array_key_exists((int) $right, $scopes));
        $permission
            ->method('getScopeForRight')
            ->willReturnCallback(
                static fn(int $userId, mixed $right): RightScope => $scopes[(int) $right] ?? RightScope::none(),
            );

        return Delegator::acting(5, $isSuperAdmin, $permission);
    }

    private function germanOnly(): Delegator
    {
        return $this->delegator([self::RIGHT => RightScope::ofGrants(new RightGrant(null, ['de']))]);
    }

    /** Holds "German" through one grant and "category 1" through another. */
    private function separatelyGranted(): Delegator
    {
        return $this->delegator([
            self::RIGHT => RightScope::ofGrants(new RightGrant(null, ['de']), new RightGrant([1], null)),
        ]);
    }

    public function testHandingOutWithinTheOwnScopeIsAllowed(): void
    {
        self::assertTrue(
            $this->rule->mayHandOut($this->germanOnly(), self::RIGHT, new RightGrant(null, ['de']))->isAllowed(),
        );
    }

    public function testHandingOutAnUnrestrictedGrantFromARestrictedScopeIsRefused(): void
    {
        $verdict = $this->rule->mayHandOut($this->germanOnly(), self::RIGHT, new RightGrant());

        self::assertFalse($verdict->isAllowed());
        self::assertSame(Refusal::HandOutExceedsScope, $verdict->refusal());
        self::assertSame(self::RIGHT, $verdict->rightId());
    }

    public function testHandingOutARightThatIsNotHeldIsRefused(): void
    {
        self::assertSame(
            Refusal::HandOutExceedsScope,
            $this->rule->mayHandOut($this->delegator([]), self::RIGHT, new RightGrant(null, ['de']))->refusal(),
        );
    }

    public function testASuperAdminHandsOutAnything(): void
    {
        self::assertTrue(
            $this->rule->mayHandOut($this->delegator([], true), self::RIGHT, new RightGrant())->isAllowed(),
        );
    }

    public function testSeparateGrantsDoNotMergeIntoOneHandOut(): void
    {
        $verdict = $this->rule->mayHandOut($this->separatelyGranted(), self::RIGHT, new RightGrant([2], ['en']));

        self::assertSame(Refusal::HandOutExceedsScope, $verdict->refusal());
    }

    public function testAChangeWithinTheOwnScopeIsAllowed(): void
    {
        $delegator = $this->delegator([self::RIGHT => RightScope::ofGrants(new RightGrant(null, ['de', 'en']))]);

        self::assertTrue(
            $this->rule
                ->mayChange(
                    $delegator,
                    self::RIGHT,
                    new RightGrant(null, ['de', 'fr']),
                    new RightGrant(null, ['en', 'fr']),
                )
                ->isAllowed(),
        );
    }

    public function testAChangeThatTouchesALanguageOutsideTheOwnScopeIsRefused(): void
    {
        $verdict = $this->rule->mayChange(
            $this->germanOnly(),
            self::RIGHT,
            new RightGrant(null, ['de', 'fr']),
            new RightGrant(null, ['de']),
        );

        self::assertSame(Refusal::ChangeExceedsScope, $verdict->refusal());
    }

    public function testTakingAwayNeedsTheScopeTheGrantIsHeldIn(): void
    {
        self::assertTrue(
            $this->rule->mayTakeAway($this->germanOnly(), self::RIGHT, new RightGrant(null, ['de']))->isAllowed(),
        );
        self::assertSame(
            Refusal::ChangeExceedsScope,
            $this->rule->mayTakeAway($this->germanOnly(), self::RIGHT, new RightGrant())->refusal(),
        );
        self::assertSame(
            Refusal::ChangeExceedsScope,
            $this->rule->mayTakeAway($this->delegator([]), self::RIGHT, new RightGrant(null, ['de']))->refusal(),
        );
    }

    public function testHoldsAllNamesTheFirstRightThatIsMissing(): void
    {
        $delegator = $this->delegator([1 => RightScope::unrestricted(), 2 => RightScope::unrestricted()]);

        self::assertTrue($this->rule->holdsAll($delegator, [1, 2], Refusal::RightNotHeld)->isAllowed());
        self::assertTrue($this->rule->holdsAll($delegator, [], Refusal::RightNotHeld)->isAllowed());

        $verdict = $this->rule->holdsAll($delegator, [1, 3, 4], Refusal::TargetRightsNotHeld);
        self::assertSame(Refusal::TargetRightsNotHeld, $verdict->refusal());
        self::assertSame(3, $verdict->rightId());
    }

    public function testCoversAllComparesTheScopeOfEveryRight(): void
    {
        $delegator = $this->germanOnly();

        self::assertTrue(
            $this->rule
                ->coversAll($delegator, [self::RIGHT => RightScope::ofGrants(new RightGrant(null, ['de']))])
                ->isAllowed(),
        );
        self::assertSame(
            Refusal::TargetRightsNotHeld,
            $this->rule->coversAll($delegator, [self::RIGHT => RightScope::unrestricted()])->refusal(),
        );
        self::assertSame(
            Refusal::TargetRightsNotHeld,
            $this->rule->coversAll($delegator, [8 => RightScope::ofGrants(new RightGrant(null, ['de']))])->refusal(),
        );
        self::assertTrue($this->rule->coversAll($delegator, [])->isAllowed());
    }

    public function testARightThatIsNotHeldCannotBeHandedOutAsOneGrant(): void
    {
        self::assertSame(
            Refusal::RightNotHeld,
            $this->rule->handOutAsOneGrant($this->delegator([]), self::RIGHT)->verdict()->refusal(),
        );
    }

    public function testSeparateGrantsCannotBeHandedOutAsOneGrant(): void
    {
        $handOut = $this->rule->handOutAsOneGrant($this->separatelyGranted(), self::RIGHT);

        self::assertFalse($handOut->isAllowed());
        self::assertSame(Refusal::SeparateGrants, $handOut->verdict()->refusal());
        self::assertSame(self::RIGHT, $handOut->verdict()->rightId());
    }

    public function testTheGrantHandedOutAsOneGrantIsTheOwnScope(): void
    {
        $handOut = $this->rule->handOutAsOneGrant($this->germanOnly(), self::RIGHT);

        self::assertTrue($handOut->isAllowed());
        self::assertNull($handOut->grant()->categoryIds);
        self::assertSame(['de'], $handOut->grant()->languages);
        self::assertTrue($this->rule->handOutAsOneGrant($this->delegator([], true), self::RIGHT)->grant()->isUnrestricted());
    }

    public function testAHandOutAsOneGrantReadsTheScopeOnce(): void
    {
        $permission = $this->createMock(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(true);
        $permission
            ->expects($this->once())
            ->method('getScopeForRight')
            ->willReturnOnConsecutiveCalls(
                RightScope::ofGrants(new RightGrant(null, ['de'])),
                RightScope::ofGrants(new RightGrant(null, ['de']), new RightGrant([1], null)),
            );

        $handOut = $this->rule->handOutAsOneGrant(Delegator::acting(5, false, $permission), self::RIGHT);

        self::assertSame(['de'], $handOut->grant()->languages);
    }

    public function testARightHeldInAnEmptyScopeIsNotHandedOutAsAnUnrestrictedGrant(): void
    {
        $permission = $this->createStub(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(true);
        $permission->method('getScopeForRight')->willReturn(RightScope::none());

        $handOut = $this->rule->handOutAsOneGrant(Delegator::acting(5, false, $permission), self::RIGHT);

        self::assertFalse($handOut->isAllowed());
        self::assertSame(Refusal::RightNotHeld, $handOut->verdict()->refusal());
    }

    public function testStoredLanguagesAreNarrowedToTheOwnScope(): void
    {
        self::assertSame(['de', 'en'], $this->rule->narrowLanguages(['de', 'en'], null));
        self::assertSame([], $this->rule->narrowLanguages([], null));
        self::assertSame(['de'], $this->rule->narrowLanguages(['de', 'en'], ['de']));
        self::assertSame(['de'], $this->rule->narrowLanguages([], ['de']));
        self::assertSame(['de'], $this->rule->narrowLanguages(['fr'], ['de']));
    }

    public function testANonSuperAdminNeverTouchesAPrivilegedAccount(): void
    {
        $delegator = $this->germanOnly();

        self::assertTrue($this->rule->mayTouchAccount($delegator, false, 'active')->isAllowed());
        self::assertTrue($this->rule->mayTouchAccount($delegator, false, 'blocked')->isAllowed());
        self::assertSame(
            Refusal::TargetPrivileged,
            $this->rule->mayTouchAccount($delegator, true, 'active')->refusal(),
        );
        self::assertSame(
            Refusal::TargetPrivileged,
            $this->rule->mayTouchAccount($delegator, false, 'protected')->refusal(),
        );
        self::assertTrue($this->rule->mayTouchAccount($this->delegator([], true), true, 'protected')->isAllowed());
    }

    public function testOnlyASuperAdminAssignsTheProtectedStatus(): void
    {
        self::assertTrue($this->rule->mayAssignStatus($this->germanOnly(), 'active')->isAllowed());
        self::assertTrue($this->rule->mayAssignStatus($this->germanOnly(), 'blocked')->isAllowed());
        self::assertSame(
            Refusal::StatusReserved,
            $this->rule->mayAssignStatus($this->germanOnly(), 'protected')->refusal(),
        );
        self::assertSame(
            Refusal::StatusReserved,
            $this->rule->mayAssignStatus($this->germanOnly(), 'PROTECTED')->refusal(),
        );
        self::assertTrue($this->rule->mayAssignStatus($this->delegator([], true), 'protected')->isAllowed());
    }

    public function testAnAllowedVerdictHasNoRefusal(): void
    {
        $this->expectException(\LogicException::class);

        DelegationVerdict::allowed()->refusal();
    }

    public function testARefusedHandOutHasNoGrant(): void
    {
        $this->expectException(\LogicException::class);

        $this->rule->handOutAsOneGrant($this->separatelyGranted(), self::RIGHT)->grant();
    }

    public function testNarrowingToAnEmptyOwnScopeFailsClosed(): void
    {
        try {
            $this->rule->narrowLanguages(['de'], []);
            self::fail('Expected a LogicException.');
        } catch (\LogicException) {
            $this->expectException(\LogicException::class);
            $this->rule->narrowLanguages([], []);
        }
    }

    public function testAProtectedStatusIsRecognisedWhateverItsCase(): void
    {
        self::assertSame(
            Refusal::TargetPrivileged,
            $this->rule->mayTouchAccount($this->germanOnly(), false, 'PROTECTED')->refusal(),
        );
    }

    public function testAChangeByANonHolderIsRefusedAndASuperAdminMayChange(): void
    {
        $held = new RightGrant(null, ['de']);
        $submitted = new RightGrant(null, ['en']);

        self::assertSame(
            Refusal::ChangeExceedsScope,
            $this->rule->mayChange($this->delegator([]), self::RIGHT, $held, $submitted)->refusal(),
        );
        self::assertTrue($this->rule->mayChange($this->delegator([], true), self::RIGHT, $held, $submitted)->isAllowed());
    }

    public function testASuperAdminMayTakeAwayAndHoldsAll(): void
    {
        $superAdmin = $this->delegator([], true);

        self::assertTrue($this->rule->mayTakeAway($superAdmin, self::RIGHT, new RightGrant())->isAllowed());
        self::assertTrue($this->rule->holdsAll($superAdmin, [1, 2], Refusal::RightNotHeld)->isAllowed());
    }
}
