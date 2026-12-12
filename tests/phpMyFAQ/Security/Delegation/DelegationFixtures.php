<?php

declare(strict_types=1);

namespace phpMyFAQ\Security\Delegation;

use phpMyFAQ\Configuration;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\User;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

trait DelegationFixtures
{
    use TestDatabaseTrait;

    protected Configuration $configuration;

    protected MediumPermission $store;

    protected int $add;

    protected int $edit;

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

    protected function account(int $userId, string $status = 'active', bool $isSuperAdmin = false): User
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
    protected function delegatorHolding(int $userId, array $languagesByRight): Delegator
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

    protected function superAdmin(): Delegator
    {
        return Delegator::acting(1, true, new MediumPermission($this->configuration));
    }

    /** A group holding the given rights; languages per right ([] = all). */
    protected function group(array $languagesByRight): int
    {
        $groupId = $this->store->addGroup(['name' => 'Group ' . uniqid(), 'description' => '', 'auto_join' => 0]);
        foreach ($languagesByRight as $rightId => $languages) {
            $this->store->grantGroupRight($groupId, $rightId);
            if ($languages !== []) {
                $this->store->setLanguageRestrictions($groupId, $rightId, $languages);
            }
        }

        return $groupId;
    }
}
