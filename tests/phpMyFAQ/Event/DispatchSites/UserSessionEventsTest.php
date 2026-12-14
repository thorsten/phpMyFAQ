<?php

declare(strict_types=1);

namespace phpMyFAQ\Event\DispatchSites;

use phpMyFAQ\Event\User\UserLoggedIn;
use phpMyFAQ\Event\User\UserLoggedOut;
use phpMyFAQ\Event\User\UserLoginFailed;
use phpMyFAQ\Strings;
use phpMyFAQ\User\CurrentUser;
use phpMyFAQ\User\UserEvents;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use Throwable;

#[CoversClass(CurrentUser::class)]
#[CoversClass(UserEvents::class)]
#[UsesNamespace('phpMyFAQ')]
final class UserSessionEventsTest extends DispatchSiteTestCase
{
    private CurrentUser $currentUser;

    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        parent::setUp();

        Strings::init();
        $this->configuration->set('security.loginWithEmailAddress', false);
        $this->currentUser = new CurrentUser($this->configuration);
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }

        parent::tearDown();
    }

    private function failLogin(string $login): void
    {
        $loggedIn = false;

        try {
            $loggedIn = $this->currentUser->login($login, 'definitely-wrong-password');
        } catch (Throwable) {
            // login() reports a wrong password with an exception
        }

        $this->assertFalse($loggedIn, 'A login with a wrong password must not succeed.');
    }

    public function testASuccessfulLoginDispatchesUserLoggedIn(): void
    {
        $this->assertTrue($this->currentUser->login('admin', 'password'));

        $events = $this->events->of(UserLoggedIn::class);
        $this->assertCount(1, $events);
        $this->assertSame($this->currentUser->getUserId(), $events[0]->userId);
        $this->assertSame('admin', $events[0]->login);
        $this->assertSame([], $this->events->of(UserLoginFailed::class));
    }

    public function testAWrongPasswordDispatchesUserLoginFailed(): void
    {
        $this->failLogin('admin');

        $events = $this->events->of(UserLoginFailed::class);
        $this->assertCount(1, $events);
        $this->assertGreaterThan(0, $events[0]->userId);
        $this->assertSame('admin', $events[0]->login);
        $this->assertFalse($events[0]->secondFactor);
        $this->assertSame([], $this->events->of(UserLoggedIn::class));
    }

    public function testALoginThatDoesNotExistDispatchesNothing(): void
    {
        $this->failLogin('nobody-with-this-login');

        $this->assertSame([], $this->events->all());
    }

    public function testAFailedTokenStepDispatchesUserLoginFailedForTheSecondFactor(): void
    {
        $this->currentUser->getUserByLogin('admin');

        $this->assertTrue($this->currentUser->twoFactorFailure());

        $events = $this->events->of(UserLoginFailed::class);
        $this->assertCount(1, $events);
        $this->assertSame('admin', $events[0]->login);
        $this->assertTrue($events[0]->secondFactor);
    }

    public function testACompletedTokenStepDispatchesUserLoggedIn(): void
    {
        $this->currentUser->getUserByLogin('admin');

        $this->assertTrue($this->currentUser->twoFactorSuccess());

        $this->assertCount(1, $this->events->of(UserLoggedIn::class));
    }

    public function testStepUpVerificationIsNoLogin(): void
    {
        $this->currentUser->getUserByLogin('admin');

        $this->assertTrue($this->currentUser->stepUpSuccess());
        $this->assertTrue($this->currentUser->stepUpFailure());

        $this->assertSame([], $this->events->all());
    }

    public function testABlockedAccountWithTheCorrectPasswordDispatchesNoLogin(): void
    {
        $this->currentUser->getUserByLogin('admin');
        $this->assertTrue($this->currentUser->setStatus('blocked'));

        $this->currentUser->login('admin', 'password');

        $this->assertSame([], $this->events->of(UserLoggedIn::class));
    }

    public function testALoginStateThatCouldNotBeStoredDispatchesNothing(): void
    {
        $this->currentUser->getUserByLogin('admin');
        $this->breakColumn('faquser', 'success');

        $this->assertFalse($this->currentUser->setSuccess(true));

        $this->assertSame([], $this->events->all());
    }

    public function testAFailedAttemptThatCouldNotBeCountedDispatchesNothing(): void
    {
        $this->currentUser->getUserByLogin('admin');
        $this->breakColumn('faquser', 'login_attempts');

        $this->assertFalse($this->currentUser->twoFactorFailure());

        $this->assertSame([], $this->events->all());
    }

    public function testLoggingOutDispatchesUserLoggedOut(): void
    {
        $this->currentUser->login('admin', 'password');
        $userId = $this->currentUser->getUserId();

        $this->assertTrue($this->currentUser->deleteFromSession());

        $events = $this->events->of(UserLoggedOut::class);
        $this->assertCount(1, $events);
        $this->assertSame($userId, $events[0]->userId);
        $this->assertSame('admin', $events[0]->login);
    }

    public function testEndingTheSessionOfAGuestDispatchesNothing(): void
    {
        $this->currentUser->deleteFromSession();

        $this->assertSame([], $this->events->all());
    }

    public function testALogoutThatCouldNotBeStoredDispatchesNothing(): void
    {
        $this->currentUser->getUserByLogin('admin');
        $this->breakColumn('faquser', 'session_id');

        $this->assertFalse($this->currentUser->deleteFromSession());

        $this->assertSame([], $this->events->all());
    }
}
