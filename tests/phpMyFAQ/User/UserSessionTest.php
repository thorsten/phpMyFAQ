<?php

namespace phpMyFAQ\User;

use phpMyFAQ\Configuration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[CoversClass(UserSession::class)]
class UserSessionTest extends TestCase
{
    public function testSetCookieDelegatesToInjectedCookieSetter(): void
    {
        $calls = [];
        $session = $this->createUserSession($calls);

        $session->setCookie(UserSession::COOKIE_NAME_REMEMBER_ME, 'token', 3600, false);

        $this->assertCount(1, $calls);
        $this->assertSame(UserSession::COOKIE_NAME_REMEMBER_ME, $calls[0][0]);
        $this->assertSame('token', $calls[0][1]);
        $this->assertSame(2000 + 3600, $calls[0][2]['expires']);
        $this->assertSame('/admin', $calls[0][2]['path']);
        $this->assertSame('faq.example.org', $calls[0][2]['domain']);
        $this->assertTrue($calls[0][2]['secure']);
        $this->assertTrue($calls[0][2]['httponly']);
        $this->assertSame('', $calls[0][2]['samesite']);
    }

    public function testSetCookieIsStrictByDefault(): void
    {
        $calls = [];
        $session = $this->createUserSession($calls);

        $session->setCookie(UserSession::COOKIE_NAME_REMEMBER_ME, null);

        $this->assertSame('', $calls[0][1]);
        $this->assertSame('strict', $calls[0][2]['samesite']);
    }

    /**
     * Visitors are counted per day and never tracked, so nothing may hand out a visitor session ID.
     */
    public function testThereIsNoVisitorSessionCookie(): void
    {
        $this->assertFalse(defined(UserSession::class . '::COOKIE_NAME_SESSION_ID'));
        $this->assertFalse(method_exists(UserSession::class, 'userTracking'));
    }

    /**
     * @param list<array{string, string, array<string, mixed>}> $calls
     */
    private function createUserSession(array &$calls): UserSession
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDefaultUrl')->willReturn('https://faq.example.org');

        $request = Request::create(
            '/admin/index.php',
            'GET',
            [],
            [],
            [],
            ['REQUEST_TIME' => 2000, 'HTTPS' => 'on', 'SCRIPT_NAME' => '/admin/index.php'],
        );

        return new UserSession($configuration, $request, static function (
            string $name,
            string $value,
            array $options,
        ) use (&$calls): void {
            $calls[] = [$name, $value, $options];
        });
    }
}
