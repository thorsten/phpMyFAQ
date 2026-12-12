<?php

declare(strict_types=1);

namespace phpMyFAQ\Security\Delegation;

use phpMyFAQ\Configuration;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[CoversClass(RightsDelegation::class)]
#[UsesNamespace('phpMyFAQ')]
final class RightsDelegationTest extends TestCase
{
    use TestDatabaseTrait;

    private Configuration $configuration;

    private MediumPermission $store;

    private int $add;

    private int $edit;

    protected function setUp(): void
    {
        $this->configuration = $this->createTestConfiguration();
        $this->configuration->set('security.permLevel', 'medium');

        $language = new Language($this->configuration, new Session(new MockArraySessionStorage()));
        $language->setLanguageFromConfiguration('en');
        $this->configuration->setLanguage($language);

        $this->store = new MediumPermission($this->configuration);
        $this->add = $this->store->getRightId(PermissionType::FAQ_ADD->value);
        $this->edit = $this->store->getRightId(PermissionType::FAQ_EDIT->value);
    }

    private function account(int $userId, string $status = 'active', bool $isSuperAdmin = false): User
    {
        $db = $this->configuration->getDb();
        self::assertNotFalse($db->query(sprintf(
            "INSERT INTO faquser (
                user_id, login, session_id, session_timestamp, ip, account_status, last_login, auth_source, member_since,
                remember_me, success, is_superadmin, login_attempts, refresh_token, access_token, code_verifier, jwt, webauthnkeys
            ) VALUES (
                %d, 'user%d', '', 0, '', '%s', '20230101120000', 'local', '20230101120000',
                '', 1, %d, 0, NULL, NULL, NULL, NULL, NULL
            )",
            $userId,
            $userId,
            $status,
            $isSuperAdmin ? 1 : 0,
        )));
        self::assertNotFalse($db->query(sprintf(
            "INSERT INTO faquserdata (user_id, last_modified, display_name, email, is_visible, twofactor_enabled, secret)
             VALUES (%d, '20260101010101', 'User %d', 'user%d@example.org', 1, 0, '')",
            $userId,
            $userId,
            $userId,
        )));

        $user = new User($this->configuration);
        self::assertTrue($user->getUserById($userId, allowBlockedUsers: true));

        return $user;
    }

    /**
     * An acting non-superadmin who holds the given rights, each restricted to the given languages ([] = all).
     *
     * @param array<int, array<string>> $languagesByRight
     */
    private function delegatorHolding(int $userId, array $languagesByRight): Delegator
    {
        $this->account($userId);
        foreach ($languagesByRight as $rightId => $languages) {
            $this->store->grantUserRight($userId, $rightId);
            if ($languages !== []) {
                $this->store->setUserLanguageRestrictions($userId, $rightId, $languages);
            }
        }

        return Delegator::acting($userId, false, new MediumPermission($this->configuration));
    }

    private function superAdmin(): Delegator
    {
        return Delegator::acting(1, true, new MediumPermission($this->configuration));
    }

    private function delegation(): RightsDelegation
    {
        return new RightsDelegation();
    }

    public function testASuperAdminReplacesUserRights(): void
    {
        $target = $this->account(50);

        $outcome = $this->delegation()->replaceUserRights($this->superAdmin(), $target, [$this->add, $this->edit]);

        self::assertTrue($outcome->isDone());
        self::assertEqualsCanonicalizing([$this->add, $this->edit], $this->store->getUserRights(50));
    }

    public function testARightThatIsNotHeldIsNotHandedOutAndNothingIsWritten(): void
    {
        $target = $this->account(50);
        $this->store->grantUserRight(50, $this->add);
        $delegator = $this->delegatorHolding(60, [$this->add => []]);

        $outcome = $this->delegation()->replaceUserRights($delegator, $target, [$this->add, $this->edit]);

        self::assertSame(Refusal::RightNotHeld, $outcome->verdict()->refusal());
        self::assertSame([$this->add], $this->store->getUserRights(50));
    }

    /** Advisory 2026-11-16: an empty list must not strip a target the acting user does not cover. */
    public function testAnEmptyListDoesNotStripATargetHoldingARightTheDelegatorLacks(): void
    {
        $target = $this->account(50);
        $this->store->grantUserRight(50, $this->edit);
        $delegator = $this->delegatorHolding(60, [$this->add => []]);

        $outcome = $this->delegation()->replaceUserRights($delegator, $target, []);

        self::assertSame(Refusal::TargetRightsNotHeld, $outcome->verdict()->refusal());
        self::assertSame([$this->edit], $this->store->getUserRights(50));
    }

    /** Advisory 2026-10-03: a right the save keeps keeps its language restriction. */
    public function testAKeptRightKeepsItsLanguageRestriction(): void
    {
        $target = $this->account(50);
        $this->store->grantUserRight(50, $this->add);
        $this->store->setUserLanguageRestrictions(50, $this->add, ['fr']);

        $outcome = $this->delegation()->replaceUserRights($this->superAdmin(), $target, [$this->add, $this->edit]);

        self::assertTrue($outcome->isDone());
        self::assertSame(['fr'], $this->store->getUserLanguageRestrictions(50, $this->add));
        self::assertSame([], $this->store->getUserLanguageRestrictions(50, $this->edit));
    }

    public function testANewRightIsHandedOutInTheDelegatorsLanguagesOnly(): void
    {
        $target = $this->account(50);
        $delegator = $this->delegatorHolding(60, [$this->add => ['de']]);

        $outcome = $this->delegation()->replaceUserRights($delegator, $target, [$this->add]);

        self::assertTrue($outcome->isDone());
        self::assertSame(['de'], $this->store->getUserLanguageRestrictions(50, $this->add));
    }

    public function testARightIsNotTakenAwayFromATargetHoldingItInAWiderScope(): void
    {
        $target = $this->account(50);
        $this->store->grantUserRight(50, $this->add);
        $delegator = $this->delegatorHolding(60, [$this->add => ['de']]);

        $outcome = $this->delegation()->replaceUserRights($delegator, $target, []);

        self::assertSame(Refusal::ChangeExceedsScope, $outcome->verdict()->refusal());
        self::assertSame([$this->add], $this->store->getUserRights(50));
    }

    public function testAPrivilegedTargetIsNotTouched(): void
    {
        $target = $this->account(50, 'protected');
        $delegator = $this->delegatorHolding(60, [$this->add => []]);

        self::assertSame(
            Refusal::TargetPrivileged,
            $this->delegation()->replaceUserRights($delegator, $target, [$this->add])->verdict()->refusal(),
        );
        self::assertSame([], $this->store->getUserRights(50));
    }

    public function testRestrictingARightTheTargetDoesNotHoldIsAHandOut(): void
    {
        $target = $this->account(50);
        $delegator = $this->delegatorHolding(60, [$this->add => ['de']]);

        self::assertTrue($this->delegation()->restrictUserRight($delegator, $target, $this->add, ['de'])->isDone());
        self::assertSame(
            Refusal::HandOutExceedsScope,
            $this->delegation()->restrictUserRight($delegator, $target, $this->add, [])->verdict()->refusal(),
        );
        self::assertSame(['de'], $this->store->getUserLanguageRestrictions(50, $this->add));
    }

    public function testRestrictingAHeldRightIsJudgedByWhatChanges(): void
    {
        $target = $this->account(50);
        $this->store->grantUserRight(50, $this->add);
        $this->store->setUserLanguageRestrictions(50, $this->add, ['de', 'fr']);
        $delegator = $this->delegatorHolding(60, [$this->add => ['de', 'en']]);

        self::assertTrue($this->delegation()->restrictUserRight($delegator, $target, $this->add, ['en', 'fr'])->isDone());
        self::assertSame(
            Refusal::ChangeExceedsScope,
            $this->delegation()->restrictUserRight($delegator, $target, $this->add, ['en'])->verdict()->refusal(),
        );
        self::assertEqualsCanonicalizing(['en', 'fr'], $this->store->getUserLanguageRestrictions(50, $this->add));
    }

    public function testOnlyAHolderMayHandOutUserRights(): void
    {
        $delegator = $this->delegatorHolding(60, [$this->add => []]);

        self::assertTrue($this->delegation()->mayHandOutUserRights($delegator, [$this->add])->isAllowed());
        self::assertSame(
            Refusal::RightNotHeld,
            $this->delegation()->mayHandOutUserRights($delegator, [$this->add, $this->edit])->refusal(),
        );
        self::assertTrue($this->delegation()->mayHandOutUserRights($this->superAdmin(), [$this->edit])->isAllowed());
    }

    public function testARestrictedHolderMayNotHandOutAUserRightUnrestricted(): void
    {
        $delegator = $this->delegatorHolding(60, [$this->add => ['de']]);

        self::assertTrue($this->delegation()->mayHandOutUserRight($delegator, $this->add, ['de'])->isAllowed());
        self::assertSame(
            Refusal::HandOutExceedsScope,
            $this->delegation()->mayHandOutUserRight($delegator, $this->add, [])->refusal(),
        );
    }
}
