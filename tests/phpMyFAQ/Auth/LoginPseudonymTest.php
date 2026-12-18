<?php

declare(strict_types=1);

namespace phpMyFAQ\Auth;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database\PdoSqlite;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\TestCase;

final class LoginPseudonymTest extends TestCase
{
    use TestDatabaseTrait;

    private const string SECRET_KEY = 'security.loginPseudonymSecret';

    private Configuration $configuration;

    protected function setUp(): void
    {
        $this->configuration = new Configuration($this->connectToTestDatabaseCopy(new PdoSqlite()));
    }

    public function testPseudonymHidesTheLogin(): void
    {
        $pseudonym = new LoginPseudonym($this->configuration)->of('alice@example.org');

        $this->assertMatchesRegularExpression('/^hmac:[0-9a-f]{12}$/', $pseudonym);
        $this->assertStringNotContainsString('alice', $pseudonym);
    }

    public function testEmptyLoginHasNoPseudonym(): void
    {
        $this->assertSame('<empty>', new LoginPseudonym($this->configuration)->of("  \n"));
    }

    /**
     * Regression test: installations set up before 4.2 carry md5(main.referenceURL) as
     * security.salt. A pseudonym keyed with it could be matched against candidate logins by
     * anyone who knows the public URL.
     */
    public function testPseudonymIsNotKeyedWithTheSalt(): void
    {
        $configuration = $this->createConfigurationWithoutSecret();
        $salt = md5($configuration->getDefaultUrl());
        $configuration->set('security.salt', $salt);

        $pseudonym = new LoginPseudonym(new Configuration($configuration->getDb()))->of('alice');

        foreach ([$salt, ''] as $guessableKey) {
            $guess = 'hmac:' . substr(hash_hmac('sha256', 'alice', $guessableKey), offset: 0, length: 12);
            $this->assertNotSame($guess, $pseudonym);
        }
    }

    public function testPseudonymStaysStableAcrossRequests(): void
    {
        $first = new LoginPseudonym($this->configuration)->of('alice');
        $second = new LoginPseudonym(new Configuration($this->configuration->getDb()))->of(' alice ');

        $this->assertSame($first, $second);
    }

    public function testPseudonymDiffersBetweenLogins(): void
    {
        $loginPseudonym = new LoginPseudonym($this->configuration);

        $this->assertNotSame($loginPseudonym->of('alice'), $loginPseudonym->of('bob'));
    }

    /**
     * Installations upgraded from a release without the secret have none yet. The first
     * request creates one, and every later request has to reuse it.
     */
    public function testSecretIsCreatedOnceForUpgradedInstallations(): void
    {
        $configuration = $this->createConfigurationWithoutSecret();

        $first = new LoginPseudonym($configuration)->of('alice');

        $secret = new Configuration($configuration->getDb())->get(self::SECRET_KEY);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $secret);

        $second = new LoginPseudonym(new Configuration($configuration->getDb()))->of('alice');

        $this->assertSame($first, $second);
        $this->assertSame($secret, new Configuration($configuration->getDb())->get(self::SECRET_KEY));
    }

    private function createConfigurationWithoutSecret(): Configuration
    {
        $dbHandle = $this->connectToTestDatabaseCopy(new PdoSqlite());
        new Configuration($dbHandle)->delete(self::SECRET_KEY);

        return new Configuration($dbHandle);
    }
}
