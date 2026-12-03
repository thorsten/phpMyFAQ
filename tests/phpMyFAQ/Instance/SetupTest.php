<?php

namespace phpMyFAQ\Instance;

use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\User;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

#[AllowMockObjectsWithoutExpectations]
class SetupTest extends TestCase
{
    private Setup $setup;
    private Configuration $configuration;
    private User $user;

    /**
     * @throws \PHPUnit\Framework\MockObject\Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->setup = new Setup();
        $this->configuration = $this->createStub(Configuration::class);
        $this->user = $this->createStub(User::class);
    }

    public function testSetRootDir(): void
    {
        $rootDir = '/path/to/root';
        $this->setup->setRootDir($rootDir);

        $reflection = new ReflectionClass($this->setup);
        $property = $reflection->getProperty('rootDir');

        $this->assertSame($rootDir, $property->getValue($this->setup));
    }

    public function testCreateDatabaseFile(): void
    {
        $data = [
            'dbServer' => 'localhost',
            'dbPort' => '3306',
            'dbUser' => 'root',
            'dbPassword' => 'password',
            'dbDatabaseName' => 'phpmyfaq',
            'dbPrefix' => 'pmf_',
            'dbType' => 'mysql',
        ];
        $folder = '/content/core/config';

        $this->expectException(Exception::class);
        $this->setup->createDatabaseFile($data, $folder);
    }

    public function testCreateDatabaseFileKeepsSpecialCharactersInPassword(): void
    {
        $rootDir = sys_get_temp_dir() . '/pmf-setup-' . uniqid();
        mkdir($rootDir . '/config', 0o777, true);
        $password = 'p#ss&w\'o"r\\d<x>$y\\';

        $this->setup->setRootDir($rootDir);
        $this->setup->createDatabaseFile([
            'dbServer' => 'localhost',
            'dbPort' => '3306',
            'dbUser' => 'root',
            'dbPassword' => $password,
            'dbDatabaseName' => 'phpmyfaq',
            'dbPrefix' => 'pmf_',
            'dbType' => 'mysqli',
        ], '/config');

        $DB = [];
        try {
            include $rootDir . '/config/database.php';
        } finally {
            unlink($rootDir . '/config/database.php');
            rmdir($rootDir . '/config');
            rmdir($rootDir);
        }

        $this->assertSame($password, $DB['password']);
        $this->assertSame('root', $DB['user']);
    }

    public function testCreateLdapFileKeepsSpecialCharactersInPassword(): void
    {
        $rootDir = sys_get_temp_dir() . '/pmf-setup-' . uniqid();
        mkdir($rootDir . '/config', 0o777, true);
        $password = 'p#ss&w\'o"r\\d<x>$y\\';

        $this->setup->setRootDir($rootDir);
        $this->setup->createLdapFile([
            'ldapServer' => 'localhost',
            'ldapPort' => '389',
            'ldapUser' => 'cn=admin',
            'ldapPassword' => $password,
            'ldapBase' => 'dc=example,dc=org',
        ], '');

        $PMF_LDAP = [];
        try {
            include $rootDir . '/config/ldap.php';
        } finally {
            unlink($rootDir . '/config/ldap.php');
            rmdir($rootDir . '/config');
            rmdir($rootDir);
        }

        $this->assertSame($password, $PMF_LDAP['ldap_password']);
    }
}
