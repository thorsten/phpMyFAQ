<?php

declare(strict_types=1);

namespace phpMyFAQ\Auth\OAuth2;

use GuzzleHttp\Psr7\Response as Psr7Response;
use League\OAuth2\Server\AuthorizationServer as LeagueAuthorizationServer;
use phpMyFAQ\Configuration;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\HttpFoundation\Request;

#[AllowMockObjectsWithoutExpectations]
class AuthorizationServerTest extends TestCase
{
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            if (is_file($file)) {
                // nosemgrep: php.lang.security.unlink-use.unlink-use - test-created temp file path
                @unlink($file);
            }
        }
    }

    public function testIssueTokenUsesConfiguredIssuer(): void
    {
        $server = new AuthorizationServer($this->createStub(Configuration::class));

        $server->setTokenIssuer(static fn(Request $request): array => [
            'body' => ['access_token' => 'token-123', 'token_type' => 'Bearer'],
            'status' => 200,
            'headers' => ['Cache-Control' => 'no-store'],
        ]);

        $result = $server->issueToken(new Request());

        $this->assertSame(200, $result['status']);
        $this->assertSame('token-123', $result['body']['access_token']);
        $this->assertSame('no-store', $result['headers']['Cache-Control']);
    }

    public function testIssueTokenThrowsWhenOauth2IsDisabled(): void
    {
        $configuration = $this->createMock(Configuration::class);
        $configuration->expects($this->once())->method('get')->with('oauth2.enable')->willReturn('false');
        $server = new AuthorizationServer($configuration);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('OAuth2 authorization server is disabled');

        $server->issueToken(Request::create('https://localhost/token', 'POST'));
    }

    public function testIssueTokenThrowsWhenKeyConfigurationIsMissing(): void
    {
        $configuration = $this->createMock(Configuration::class);
        $configuration
            ->expects($this->atLeast(3))
            ->method('get')
            ->willReturnMap([
                ['oauth2.enable',         'true'],
                ['oauth2.privateKeyPath', ''],
                ['oauth2.encryptionKey',  ''],
            ]);
        $server = new AuthorizationServer($configuration);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('OAuth2 token issuance failed: OAuth2 keys are not configured.');

        $server->issueToken(Request::create('https://localhost/token', 'POST'));
    }

    public function testCompleteAuthorizationWrapsConfigurationFailure(): void
    {
        $configuration = $this->createMock(Configuration::class);
        $configuration
            ->expects($this->atLeast(2))
            ->method('get')
            ->willReturnMap([
                ['oauth2.privateKeyPath', ''],
                ['oauth2.encryptionKey',  ''],
            ]);
        $server = new AuthorizationServer($configuration);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('OAuth2 authorization failed: OAuth2 keys are not configured.');

        $server->completeAuthorization(Request::create('https://localhost/authorize', 'GET'), '123', true);
    }

    public function testCompleteAuthorizationUsesConfiguredCompleter(): void
    {
        $server = new AuthorizationServer($this->createStub(Configuration::class));

        $server->setAuthorizationCompleter(static fn(Request $request, string $userId, bool $approved): array => [
            'body' => ['code' => 'auth-code', 'user_id' => $userId, 'approved' => $approved],
            'status' => 302,
            'headers' => ['Location' => 'https://example.com/callback'],
        ]);

        $result = $server->completeAuthorization(Request::create('https://localhost/authorize', 'GET'), '42', true);

        $this->assertSame(302, $result['status']);
        $this->assertSame('auth-code', $result['body']['code']);
        $this->assertSame('42', $result['body']['user_id']);
        $this->assertTrue($result['body']['approved']);
    }

    public function testIsEnabledRecognizesTrueValues(): void
    {
        foreach ([true, 'true', 1, '1'] as $value) {
            $configuration = $this->createMock(Configuration::class);
            $configuration->method('get')->willReturn($value);
            $server = new AuthorizationServer($configuration);

            $this->assertTrue($server->isEnabled(), sprintf('Failed to recognize %s as enabled', var_export(
                $value,
                true,
            )));
        }
    }

    public function testIsEnabledReturnsFalseForOtherValues(): void
    {
        foreach ([false, 'false', 0, '0', 'yes', null] as $value) {
            $configuration = $this->createMock(Configuration::class);
            $configuration->method('get')->willReturn($value);
            $server = new AuthorizationServer($configuration);

            $this->assertFalse($server->isEnabled(), sprintf('Wrongly recognized %s as enabled', var_export(
                $value,
                true,
            )));
        }
    }

    public function testPrivateHelpersHandleWhitespaceAndInvalidIntervals(): void
    {
        $configuration = $this->createMock(Configuration::class);
        $logger = $this->createMock(\Monolog\Logger::class);
        $configuration
            ->expects($this->atLeast(1))
            ->method('get')
            ->willReturnMap([
                ['oauth2.publicKeyPath', '  /tmp/key.pem  '],
            ]);
        $configuration->method('getLogger')->willReturn($logger);
        $logger->expects($this->once())->method('notice')->with($this->stringContains('Invalid OAuth interval'));

        $server = new AuthorizationServer($configuration);
        $reflection = new ReflectionClass($server);

        $getConfigString = $reflection->getMethod('getConfigString');
        $this->assertSame('/tmp/key.pem', $getConfigString->invoke($server, 'oauth2.publicKeyPath'));

        $parseInterval = $reflection->getMethod('parseInterval');
        $interval = $parseInterval->invoke($server, 'not-an-interval', 'PT1H');
        $this->assertInstanceOf(\DateInterval::class, $interval);
        $this->assertSame('PT1H', $interval->format('PT%hH'));
    }

    public function testToPsr7RequestCopiesHeadersBodyAndParameters(): void
    {
        $server = new AuthorizationServer($this->createStub(Configuration::class));
        $reflection = new ReflectionClass($server);
        $method = $reflection->getMethod('toPsr7Request');

        $request = Request::create(
            'https://localhost/token?foo=bar',
            'POST',
            ['grant_type' => 'client_credentials'],
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer secret'],
            '{"scope":"read"}',
        );

        $psrRequest = $method->invoke($server, $request);

        $this->assertSame('POST', $psrRequest->getMethod());
        $this->assertSame('Bearer secret', $psrRequest->getHeaderLine('authorization'));
        $this->assertSame('bar', $psrRequest->getQueryParams()['foo']);
        $this->assertSame('client_credentials', $psrRequest->getParsedBody()['grant_type']);
        $this->assertSame('{"scope":"read"}', (string) $psrRequest->getBody());
    }

    public function testBuildLeagueAuthorizationServerReturnsInstanceWithConfiguredKeys(): void
    {
        [$privateKeyPath] = $this->getKeyPairPaths();

        $configuration = $this->createMock(Configuration::class);
        $configuration
            ->expects($this->atLeast(5))
            ->method('get')
            ->willReturnMap([
                ['oauth2.privateKeyPath',  $privateKeyPath],
                ['oauth2.encryptionKey',   'encryption-key-123456'],
                ['oauth2.accessTokenTTL',  'PT1H'],
                ['oauth2.refreshTokenTTL', 'P1M'],
                ['oauth2.authCodeTTL',     'PT10M'],
            ]);
        $configuration->method('getLogger')->willReturn($this->createStub(\Monolog\Logger::class));

        $server = new AuthorizationServer($configuration);
        $reflection = new ReflectionClass($server);
        $method = $reflection->getMethod('buildLeagueAuthorizationServer');

        $result = $method->invoke($server);

        $this->assertInstanceOf(LeagueAuthorizationServer::class, $result);
    }

    public function testIssueTokenReturnsOauthErrorPayloadForInvalidRequest(): void
    {
        [$privateKeyPath] = $this->getKeyPairPaths();

        $configuration = $this->createMock(Configuration::class);
        $configuration
            ->expects($this->atLeast(6))
            ->method('get')
            ->willReturnMap([
                ['oauth2.enable',          'true'],
                ['oauth2.privateKeyPath',  $privateKeyPath],
                ['oauth2.encryptionKey',   'encryption-key-123456'],
                ['oauth2.accessTokenTTL',  'PT1H'],
                ['oauth2.refreshTokenTTL', 'P1M'],
                ['oauth2.authCodeTTL',     'PT10M'],
            ]);
        $configuration->method('getLogger')->willReturn($this->createStub(\Monolog\Logger::class));

        $server = new AuthorizationServer($configuration);
        $result = $server->issueToken(Request::create('https://localhost/token', 'POST'));

        $this->assertIsArray($result['body']);
        $this->assertArrayHasKey('error', $result['body']);
        $this->assertGreaterThanOrEqual(400, $result['status']);
    }

    public function testIssueTokenFallsBackToAServerErrorWhenTheTokenResponseBodyIsNotJson(): void
    {
        $configuration = $this->createMock(Configuration::class);
        $configuration
            ->expects($this->atLeast(1))
            ->method('get')
            ->willReturnMap([['oauth2.enable', 'true']]);

        $leagueServer = $this->createMock(LeagueAuthorizationServer::class);
        $leagueServer
            ->method('respondToAccessTokenRequest')
            ->willReturn(new Psr7Response(200, ['Cache-Control' => ['no-store', 'private']], 'not json'));

        $server = new AuthorizationServer($configuration);
        $server->setLeagueAuthorizationServerFactory(static fn(): LeagueAuthorizationServer => $leagueServer);

        $result = $server->issueToken(Request::create('https://localhost/token', 'POST'));

        $this->assertSame(200, $result['status']);
        $this->assertSame(
            ['error' => 'server_error', 'error_description' => 'Invalid OAuth2 token response body'],
            $result['body'],
        );
        $this->assertSame('no-store, private', $result['headers']['Cache-Control']);
    }

    public function testCompleteAuthorizationReturnsOauthErrorPayloadForInvalidRequest(): void
    {
        [$privateKeyPath] = $this->getKeyPairPaths();

        $configuration = $this->createMock(Configuration::class);
        $configuration
            ->expects($this->atLeast(5))
            ->method('get')
            ->willReturnMap([
                ['oauth2.privateKeyPath',  $privateKeyPath],
                ['oauth2.encryptionKey',   'encryption-key-123456'],
                ['oauth2.accessTokenTTL',  'PT1H'],
                ['oauth2.refreshTokenTTL', 'P1M'],
                ['oauth2.authCodeTTL',     'PT10M'],
            ]);
        $configuration->method('getLogger')->willReturn($this->createStub(\Monolog\Logger::class));

        $server = new AuthorizationServer($configuration);
        $result = $server->completeAuthorization(Request::create('https://localhost/authorize', 'GET'), '123', true);

        $this->assertIsArray($result['body']);
        $this->assertArrayHasKey('error', $result['body']);
        $this->assertGreaterThanOrEqual(400, $result['status']);
    }

    private function getKeyPairPaths(): array
    {
        $privateKeyPath = tempnam(sys_get_temp_dir(), 'pmf-oauth-private-');
        $publicKeyPath = tempnam(sys_get_temp_dir(), 'pmf-oauth-public-');
        copy(__DIR__ . '/../../../fixtures/oauth2/private.key', $privateKeyPath);
        copy(__DIR__ . '/../../../fixtures/oauth2/public.key', $publicKeyPath);
        chmod($privateKeyPath, 0600);
        chmod($publicKeyPath, 0600);

        $this->temporaryFiles[] = $privateKeyPath;
        $this->temporaryFiles[] = $publicKeyPath;

        return [$privateKeyPath, $publicKeyPath];
    }
}
