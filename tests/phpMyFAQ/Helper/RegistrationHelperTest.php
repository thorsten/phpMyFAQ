<?php

namespace phpMyFAQ\Helper;

use Monolog\Logger;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Mail;
use phpMyFAQ\Mail\BuiltinTestState;
use phpMyFAQ\Strings;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\Translation;
use phpMyFAQ\User;
use phpMyFAQ\User\UserData;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

#[AllowMockObjectsWithoutExpectations]
class RegistrationHelperTest extends TestCase
{
    use TestDatabaseTrait;

    private RegistrationHelper $registrationHelper;
    private Configuration $configurationMock;
    private User $userMock;
    private UserData $userDataMock;
    private Mail $mailMock;

    protected function setUp(): void
    {
        $this->configurationMock = $this->createMock(Configuration::class);
        $this->userMock = $this->createStub(User::class);
        $this->userDataMock = $this->createStub(UserData::class);
        $this->mailMock = $this->createStub(Mail::class);

        $this->registrationHelper = new RegistrationHelper($this->configurationMock);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function collidingRegistrationProvider(): array
    {
        // [userName, email, faquserdata match value, faquser login match value]
        return [
            'e-mail already registered' => ['newlogin', 'taken@example.com', 'taken@example.com', ''],
            'login is an already registered e-mail' => [
                'taken@example.com',
                'new@example.com',
                'taken@example.com',
                '',
            ],
            'login name already registered' => ['takenlogin', 'new@example.com', '', 'takenlogin'],
        ];
    }

    /**
     * A registration that collides with an existing account must return the exact same payload as a
     * successful registration and must not create anything. This is the regression guard for the
     * account-enumeration report.
     */
    #[DataProvider('collidingRegistrationProvider')]
    public function testCreateUserWithCollidingIdentityReturnsUniformSuccess(
        string $userName,
        string $email,
        string $existingEmail,
        string $existingLogin,
    ): void {
        $this->setUpTranslations();

        $lastQuery = '';
        $lastParams = [];
        $database = $this->createMock(Sqlite3::class);
        $database->method('escape')->willReturnArgument(0);
        $database
            ->method('query')
            ->willReturnCallback(function (string $sql) use (&$lastQuery, &$lastParams): bool {
                $lastQuery = $sql;
                $lastParams = [];
                return true;
            });
        $database
            ->method('queryPrepared')
            ->willReturnCallback(function (string $sql, array $params) use (&$lastQuery, &$lastParams): bool {
                $lastQuery = $sql;
                $lastParams = $params;
                return true;
            });
        $database
            ->method('numRows')
            ->willReturnCallback(function () use (&$lastQuery, &$lastParams, $existingEmail, $existingLogin): int {
                $matchesEmail = str_contains($lastQuery, "email = '" . $existingEmail . "'")
                    || (str_contains($lastQuery, 'email = ?') && in_array($existingEmail, $lastParams, true));
                if ($existingEmail !== '' && $matchesEmail) {
                    return 1;
                }
                $matchesLogin = str_contains($lastQuery, "login = '" . $existingLogin . "'")
                    || (str_contains($lastQuery, 'login = ?') && in_array($existingLogin, $lastParams, true));
                if ($existingLogin !== '' && $matchesLogin) {
                    return 1;
                }
                return 0;
            });
        $database
            ->method('fetchArray')
            ->willReturn([
                'user_id' => 42,
                'login' => $existingLogin,
                'account_status' => 'active',
                'is_superadmin' => 0,
                'auth_source' => 'local',
            ]);
        $database->expects($this->never())->method('nextId');

        $this->configurationMock->method('getDb')->willReturn($database);
        $this->configurationMock
            ->method('get')
            ->willReturnCallback(fn(string $item): ?string => match ($item) {
                'security.permLevel' => 'basic',
                default => null,
            });
        $this->configurationMock->method('getLogger')->willReturn($this->createStub(Logger::class));

        $result = $this->registrationHelper->createUser($userName, 'Full Name', $email, false);

        $this->assertSame(
            [
                'registered' => true,
                'success' =>
                    trim((string) Translation::get(key: 'successMessage'))
                        . ' '
                        . trim((string) Translation::get(key: 'msgRegThankYou')),
            ],
            $result,
        );
        $this->assertArrayNotHasKey('error', $result);
    }

    /**
     * Runs in its own process, so the mail() double of BuiltinTest is in place before the
     * built-in mail agent resolves the function for the first time.
     */
    #[RunInSeparateProcess]
    public function testCreateUserDeclaresTheAdminNotificationAsHtml(): void
    {
        require_once PMF_TEST_DIR . '/phpMyFAQ/Mail/BuiltinTest.php';
        BuiltinTestState::reset();
        $this->setUpTranslations();

        $configuration = $this->createTestConfiguration();
        $configuration->getAll();
        $settings = new \ReflectionProperty(Configuration::class, 'config');
        $settings->setValue($configuration, [
            ...$settings->getValue($configuration),
            'main.administrationMail' => 'admin@example.com',
            'mail.remoteSMTP' => 'false',
            'mail.useQueue' => 'false',
            'spam.manualActivation' => 'true',
        ]);

        $result = new RegistrationHelper($configuration)->createUser(
            'html-mail-user',
            'Html Mail User',
            'html-mail-user@example.com',
            true,
        );

        $this->assertTrue($result['registered']);
        $this->assertCount(1, BuiltinTestState::$mailCalls);
        $mail = BuiltinTestState::$mailCalls[0];
        $this->assertStringContainsString('Content-Type: multipart/alternative;', (string) $mail['headers']);
        $this->assertStringContainsString(
            "A new user has been registered:\r\n\r\nName: Html Mail User\r\nLogin name: html-mail-user\r\n\r\n",
            $mail['body'],
        );
        $this->assertStringContainsString('<br><br>Name: Html Mail User<br>', $mail['body']);
    }

    private function setUpTranslations(): void
    {
        Strings::init();

        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();
    }

    public function testConstructor(): void
    {
        $helper = new RegistrationHelper($this->configurationMock);

        $this->assertInstanceOf(RegistrationHelper::class, $helper);
    }

    public function testInheritanceFromAbstractHelper(): void
    {
        // Assert
        $this->assertInstanceOf(AbstractHelper::class, $this->registrationHelper);
    }

    public function testIsDomainAllowedWithEmptyWhitelist(): void
    {
        $email = 'test@example.com';

        $this->configurationMock
            ->expects($this->once())
            ->method('get')
            ->with('security.domainWhiteListForRegistrations')
            ->willReturn('');

        $result = $this->registrationHelper->isDomainAllowed($email);

        $this->assertTrue($result);
    }

    public function testIsDomainAllowedWithAllowedDomain(): void
    {
        // Arrange
        $email = 'test@example.com';
        $whitelist = 'example.com,allowed.org';

        $this->configurationMock
            ->expects($this->once())
            ->method('get')
            ->with('security.domainWhiteListForRegistrations')
            ->willReturn($whitelist);

        $result = $this->registrationHelper->isDomainAllowed($email);

        $this->assertTrue($result);
    }

    public function testIsDomainAllowedWithNotAllowedDomain(): void
    {
        $email = 'test@notallowed.com';
        $whitelist = 'example.com,allowed.org';

        $this->configurationMock
            ->expects($this->once())
            ->method('get')
            ->with('security.domainWhiteListForRegistrations')
            ->willReturn($whitelist);

        $result = $this->registrationHelper->isDomainAllowed($email);

        $this->assertFalse($result);
    }

    public function testIsDomainAllowedWithMultipleDomainsInWhitelist(): void
    {
        $emails = [
            'user1@example.com' => true,
            'user2@allowed.org' => true,
            'user3@forbidden.net' => false,
            'user4@another.example.com' => false,
        ];

        $whitelist = 'example.com, allowed.org, trusted.edu';

        $this->configurationMock
            ->expects($this->atLeastOnce())
            ->method('get')
            ->with('security.domainWhiteListForRegistrations')
            ->willReturn($whitelist);

        foreach ($emails as $email => $expected) {
            $result = $this->registrationHelper->isDomainAllowed($email);

            $this->assertSame($expected, $result, "Failed for email: $email");
        }
    }

    public function testIsDomainAllowedWithWhitespaceInWhitelist(): void
    {
        $email = 'test@spaced.com';
        $whitelist = ' spaced.com , another.com '; // With extra spaces

        $this->configurationMock
            ->expects($this->once())
            ->method('get')
            ->with('security.domainWhiteListForRegistrations')
            ->willReturn($whitelist);

        $result = $this->registrationHelper->isDomainAllowed($email);

        $this->assertTrue($result);
    }

    public function testIsDomainAllowedWithNullWhitelist(): void
    {
        $email = 'test@example.com';

        $this->configurationMock
            ->expects($this->once())
            ->method('get')
            ->with('security.domainWhiteListForRegistrations')
            ->willReturn('');

        $result = $this->registrationHelper->isDomainAllowed($email);

        $this->assertTrue($result);
    }

    public function testIsDomainAllowedWithComplexEmail(): void
    {
        $email = 'user.name+tag@sub.example.com';
        $whitelist = 'sub.example.com';

        $this->configurationMock
            ->expects($this->once())
            ->method('get')
            ->with('security.domainWhiteListForRegistrations')
            ->willReturn($whitelist);

        $result = $this->registrationHelper->isDomainAllowed($email);

        $this->assertTrue($result);
    }

    public function testIsDomainAllowedCaseSensitive(): void
    {
        $email = 'test@Example.COM';
        $whitelist = 'example.com';

        $this->configurationMock
            ->expects($this->once())
            ->method('get')
            ->with('security.domainWhiteListForRegistrations')
            ->willReturn($whitelist);

        $result = $this->registrationHelper->isDomainAllowed($email);

        $this->assertFalse($result);
    }

    public function testAllPublicMethodsExist(): void
    {
        $expectedMethods = [
            '__construct',
            'createUser',
            'isDomainAllowed',
        ];

        foreach ($expectedMethods as $methodName) {
            $this->assertTrue(method_exists($this->registrationHelper, $methodName), "Method $methodName should exist");
        }
    }

    public function testMethodReturnTypes(): void
    {
        $this->configurationMock
            ->expects($this->once())
            ->method('get')
            ->with('security.domainWhiteListForRegistrations')
            ->willReturn('example.com');

        $result = $this->registrationHelper->isDomainAllowed('test@example.com');
        $this->assertIsBool($result);
    }

    public function testIsDomainAllowedEdgeCases(): void
    {
        $this->configurationMock
            ->expects($this->exactly(3))
            ->method('get')
            ->with('security.domainWhiteListForRegistrations')
            ->willReturn('example.com');

        $result1 = $this->registrationHelper->isDomainAllowed('invalid-email');
        $this->assertIsBool($result1);

        $result2 = $this->registrationHelper->isDomainAllowed('test@@example.com');
        $this->assertIsBool($result2);

        $result3 = $this->registrationHelper->isDomainAllowed('');
        $this->assertIsBool($result3);
    }

    public function testDomainExtractionFromEmail(): void
    {
        $testCases = [
            'simple@domain.com' => 'domain.com',
            'user.name@sub.domain.org' => 'sub.domain.org',
            'test+tag@example.co.uk' => 'example.co.uk',
        ];

        $this->configurationMock
            ->expects($this->exactly(3))
            ->method('get')
            ->with('security.domainWhiteListForRegistrations')
            ->willReturn('domain.com,sub.domain.org,example.co.uk');

        foreach ($testCases as $email => $expectedDomain) {
            $result = $this->registrationHelper->isDomainAllowed($email);
            $this->assertTrue($result, "Email $email should be allowed for domain $expectedDomain");
        }
    }

    public function testCreateUserMethodSignature(): void
    {
        $reflection = new ReflectionClass($this->registrationHelper);
        $method = $reflection->getMethod('createUser');

        $this->assertTrue($method->isPublic());
        $this->assertSame(4, $method->getNumberOfParameters());

        $parameters = $method->getParameters();
        $this->assertEquals('userName', $parameters[0]->getName());
        $this->assertEquals('fullName', $parameters[1]->getName());
        $this->assertEquals('email', $parameters[2]->getName());
        $this->assertEquals('isVisible', $parameters[3]->getName());

        $returnType = $method->getReturnType();
        $this->assertInstanceOf(\ReflectionType::class, $returnType);
        $this->assertEquals('array', $returnType->getName());
    }

    public function testConfigurationDependency(): void
    {
        $reflection = new ReflectionClass($this->registrationHelper);
        $property = $reflection->getProperty('configuration');
        $config = $property->getValue($this->registrationHelper);

        $this->assertSame($this->configurationMock, $config);
    }

    public function testIsDomainAllowedBoundaryConditions(): void
    {
        // Test single character domain
        $this->configurationMock
            ->expects($this->exactly(2))
            ->method('get')
            ->with('security.domainWhiteListForRegistrations')
            ->willReturn('a.b');

        $result = $this->registrationHelper->isDomainAllowed('test@a.b');
        $this->assertTrue($result);

        $result2 = $this->registrationHelper->isDomainAllowed('test@c.d');
        $this->assertFalse($result2);
    }

    public function testIsDomainAllowedWithoutAtSignReturnsFalse(): void
    {
        $this->configurationMock
            ->expects($this->once())
            ->method('get')
            ->with('security.domainWhiteListForRegistrations')
            ->willReturn('example.com');

        $this->assertFalse($this->registrationHelper->isDomainAllowed('invalid-email'));
    }

    public function testIsDomainAllowedWithMultipleAtSignsReturnsFalse(): void
    {
        $this->configurationMock
            ->expects($this->once())
            ->method('get')
            ->with('security.domainWhiteListForRegistrations')
            ->willReturn('example.com');

        $this->assertFalse($this->registrationHelper->isDomainAllowed('test@@example.com'));
    }

    public function testIsDomainAllowedWithEmptyEmailReturnsFalse(): void
    {
        $this->configurationMock
            ->expects($this->once())
            ->method('get')
            ->with('security.domainWhiteListForRegistrations')
            ->willReturn('example.com');

        $this->assertFalse($this->registrationHelper->isDomainAllowed(''));
    }
}
