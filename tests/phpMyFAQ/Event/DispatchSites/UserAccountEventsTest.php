<?php

declare(strict_types=1);

namespace phpMyFAQ\Event\DispatchSites;

use phpMyFAQ\Auth\AuthException;
use phpMyFAQ\Event\User\UserDeleted;
use phpMyFAQ\Event\User\UserRegistered;
use phpMyFAQ\Event\User\UserUpdated;
use phpMyFAQ\Strings;
use phpMyFAQ\User;
use phpMyFAQ\User\UserData;
use phpMyFAQ\User\UserEvents;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;

#[CoversClass(User::class)]
#[CoversClass(UserData::class)]
#[CoversClass(UserEvents::class)]
#[UsesNamespace('phpMyFAQ')]
final class UserAccountEventsTest extends DispatchSiteTestCase
{
    private const string LOGIN = 'event_user';

    private const string PASSWORD = 'Secret-Passw0rd!';

    protected function setUp(): void
    {
        parent::setUp();

        Strings::init();
    }

    public function testCreatingAnAccountDispatchesUserRegistered(): void
    {
        $user = new User($this->configuration);

        $this->assertTrue($user->createUser(self::LOGIN, self::PASSWORD));

        $events = $this->events->of(UserRegistered::class);
        $this->assertCount(1, $events);
        $this->assertGreaterThan(0, $events[0]->userId);
        $this->assertSame($user->getUserId(), $events[0]->userId);
        $this->assertSame(self::LOGIN, $events[0]->login);
    }

    public function testAnAccountThatCouldNotBeStoredDispatchesNoUserRegistered(): void
    {
        $user = new User($this->configuration);
        // The INSERT into faquser fails, the later statements of createUser() still run.
        $this->breakColumn('faquser', 'member_since');

        $this->assertFalse($user->createUser(self::LOGIN, self::PASSWORD));
        $this->assertSame([], $this->events->of(UserRegistered::class));
    }

    public function testACreateThatFailsHalfwayDispatchesNothing(): void
    {
        $user = new User($this->configuration);
        // The rows in faquser and faquserdata are written, the login row in faquserlogin cannot be.
        $this->breakColumn('faquserlogin', 'pass');

        try {
            $user->createUser(self::LOGIN, self::PASSWORD);
            $this->fail('createUser() must refuse an account whose login row cannot be written.');
        } catch (AuthException $exception) {
            $this->assertStringContainsString('pass', $exception->getMessage());
        }

        $this->assertSame([], $this->events->of(UserRegistered::class));
    }

    public function testSavingTheProfileDataDispatchesUserUpdated(): void
    {
        $user = new User($this->configuration);
        $user->createUser(self::LOGIN, self::PASSWORD);
        $userData = new UserData($this->configuration);
        $userData->load($user->getUserId());

        $this->assertTrue($userData->set('display_name', 'Event User'));

        $events = $this->events->of(UserUpdated::class);
        $this->assertNotSame([], $events);
        $this->assertSame($user->getUserId(), $events[array_key_last($events)]->userId);
    }

    public function testProfileDataThatCouldNotBeSavedDispatchesNothing(): void
    {
        $userData = new UserData($this->configuration);
        $userData->load(1);
        $this->dropTable('faquserdata');

        $this->assertFalse($userData->set('display_name', 'Event User'));

        $this->assertSame([], $this->events->all());
    }

    public function testDeletingAnAccountDispatchesUserDeleted(): void
    {
        $user = new User($this->configuration);
        $user->createUser(self::LOGIN, self::PASSWORD);
        $userId = $user->getUserId();

        $this->assertTrue($user->deleteUser());

        $events = $this->events->of(UserDeleted::class);
        $this->assertCount(1, $events);
        $this->assertSame($userId, $events[0]->userId);
        $this->assertSame(self::LOGIN, $events[0]->login);
    }

    public function testADeleteThatFailsHalfwayDispatchesNothing(): void
    {
        $user = new User($this->configuration);
        $user->createUser(self::LOGIN, self::PASSWORD);
        // The row in faquser is deleted, the one in faquserdata cannot be.
        $this->dropTable('faquserdata');

        $this->assertFalse($user->deleteUser());

        $this->assertSame([], $this->events->of(UserDeleted::class));
    }

    public function testTheAnonymousUserIsNotAnnouncedAsUpdated(): void
    {
        new UserEvents($this->configuration)->updated(true, -1);
        new UserEvents($this->configuration)->updated(true, 0);

        $this->assertSame([], $this->events->all());
    }
}
