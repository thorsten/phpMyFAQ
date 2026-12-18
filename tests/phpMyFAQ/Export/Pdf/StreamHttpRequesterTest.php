<?php

namespace phpMyFAQ\Export\Pdf;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

#[CoversClass(StreamHttpRequester::class)]
#[UsesNamespace('phpMyFAQ')]
final class StreamHttpRequesterTest extends TestCase
{
    public function testRequestReturnsZeroStatusAndFalseBodyWhenTheHostCannotBeResolved(): void
    {
        // ".invalid" is reserved by RFC 2606 to never resolve, so this deterministically
        // exercises the failure path without depending on real network availability.
        set_error_handler(static fn(): bool => true);
        try {
            [$statusCode, $headers, $body] = new StreamHttpRequester()->request('https://example.invalid/image.png');
        } finally {
            restore_error_handler();
        }

        self::assertSame(0, $statusCode);
        self::assertIsArray($headers);
        self::assertFalse($body);
    }

    public function testParseHttpStatusCodeExtractsTheCodeFromAValidStatusLine(): void
    {
        $requester = new StreamHttpRequester();
        $method = new ReflectionMethod($requester, 'parseHttpStatusCode');

        self::assertSame(200, $method->invoke($requester, ['HTTP/1.1 200 OK']));
        self::assertSame(302, $method->invoke($requester, ['HTTP/1.1 302 Found', 'Location: https://example.test/']));
    }

    public function testParseHttpStatusCodeReturnsZeroForMissingOrMalformedStatusLine(): void
    {
        $requester = new StreamHttpRequester();
        $method = new ReflectionMethod($requester, 'parseHttpStatusCode');

        self::assertSame(0, $method->invoke($requester, []));
        self::assertSame(0, $method->invoke($requester, ['not a status line']));
    }

    public function testRequestRefusesHostsThatResolveToNonRoutableAddressesWithoutConnecting(): void
    {
        // Loopback and link-local destinations (the latter covers cloud metadata endpoints) must
        // never be contacted, so request() returns the failure tuple before opening any socket.
        $requester = new StreamHttpRequester();

        foreach ([
            'http://localhost/x.png',
            'http://127.0.0.1/x.png',
            'http://169.254.169.254/latest/meta-data',
            'http://[::1]/x.png',
        ] as $url) {
            set_error_handler(static fn(): bool => true);
            try {
                [$statusCode, $headers, $body] = $requester->request($url);
            } finally {
                restore_error_handler();
            }

            self::assertSame(0, $statusCode, $url . ' must not be contacted');
            self::assertIsArray($headers);
            self::assertFalse($body, $url . ' must not be contacted');
        }
    }

    public function testResolveSafeAddressRefusesNonRoutableDestinations(): void
    {
        $requester = new StreamHttpRequester();
        $method = new ReflectionMethod($requester, 'resolveSafeAddress');

        foreach ([
            'localhost',
            '127.0.0.1',
            '127.255.255.254',
            '0.0.0.0',
            '169.254.169.254',
            '224.0.0.1',
            '255.255.255.255',
            '240.0.0.1',
            '::1',
            '[::1]',
            '::',
            '::ffff:127.0.0.1',
            '::ffff:169.254.169.254',
            '::127.0.0.1',
            'fe80::1',
            'ff02::1',
            '',
        ] as $host) {
            self::assertNull($method->invoke($requester, $host), $host . ' must not be contacted');
        }
    }

    public function testResolveSafeAddressKeepsRoutableAndPrivateDestinations(): void
    {
        $requester = new StreamHttpRequester();
        $method = new ReflectionMethod($requester, 'resolveSafeAddress');

        // Intranet image hosts are a legitimate configuration, so RFC 1918 / ULA stay allowed.
        foreach (['203.0.113.10', '10.0.0.5', '172.16.0.5', '192.168.1.5', '2001:db8::1', 'fd00::1'] as $host) {
            self::assertSame($host, $method->invoke($requester, $host));
        }

        self::assertSame('203.0.113.10', $method->invoke($requester, '[203.0.113.10]'));
    }

    public function testResolvePinnedTargetConnectsToTheLiteralAddressAndKeepsTheHostName(): void
    {
        $requester = new StreamHttpRequester();
        $method = new ReflectionMethod($requester, 'resolvePinnedTarget');

        // A routable literal is pinned verbatim, the Host header carries host and port, and the
        // TLS peer name is the host (not the address), so certificate verification still works.
        [$connectUrl, $hostHeader, $peerName] = $method->invoke($requester, 'http://203.0.113.10:8080/a/b.png?x=1');
        self::assertSame('http://203.0.113.10:8080/a/b.png?x=1', $connectUrl);
        self::assertSame('203.0.113.10:8080', $hostHeader);
        self::assertSame('203.0.113.10', $peerName);

        // An IPv6 literal is bracketed in the connect URL.
        [$connectUrl] = $method->invoke($requester, 'https://[2001:db8::1]/c.png');
        self::assertSame('https://[2001:db8::1]/c.png', $connectUrl);

        self::assertNull($method->invoke($requester, 'http://127.0.0.1/x.png'));
        self::assertNull($method->invoke($requester, 'ftp://203.0.113.10/x.png'));
    }

    public function testResolvePinnedTargetRefusesUrlsWithoutSchemeOrHost(): void
    {
        $requester = new StreamHttpRequester();
        $method = new ReflectionMethod($requester, 'resolvePinnedTarget');

        self::assertNull($method->invoke($requester, '/relative/image.png'));
        self::assertNull($method->invoke($requester, '203.0.113.10/image.png'));
        // parse_url() fails on an empty host.
        self::assertNull($method->invoke($requester, 'http:///image.png'));
    }

    public function testRequestFetchesTheVettedLiteralAddressWithTheOriginalHostHeader(): void
    {
        // The http stream wrapper is replaced by a recording stand-in, so nothing leaves the process.
        RecordingHttpWrapper::$body = 'image-bytes';
        RecordingHttpWrapper::$openedUrl = null;
        RecordingHttpWrapper::$options = [];

        stream_wrapper_unregister('http');
        stream_wrapper_register('http', RecordingHttpWrapper::class);
        try {
            [$statusCode, $headers, $body] = new StreamHttpRequester()->request('http://203.0.113.10:8080/a/b.png?x=1');
        } finally {
            stream_wrapper_restore('http');
        }

        self::assertSame('http://203.0.113.10:8080/a/b.png?x=1', RecordingHttpWrapper::$openedUrl);
        self::assertSame('image-bytes', $body);
        self::assertSame(0, $statusCode);
        self::assertSame([], $headers);
        self::assertFalse(RecordingHttpWrapper::$options['http']['follow_location']);
        self::assertTrue(RecordingHttpWrapper::$options['http']['ignore_errors']);
        self::assertSame(10, RecordingHttpWrapper::$options['http']['timeout']);
        self::assertSame('Host: 203.0.113.10:8080', RecordingHttpWrapper::$options['http']['header']);
        self::assertTrue(RecordingHttpWrapper::$options['ssl']['verify_peer']);
        self::assertTrue(RecordingHttpWrapper::$options['ssl']['verify_peer_name']);
        self::assertSame('203.0.113.10', RecordingHttpWrapper::$options['ssl']['peer_name']);
    }
}

/**
 * Stand-in for the http stream wrapper that records what the requester asked for.
 */
final class RecordingHttpWrapper
{
    public static string $body = '';

    public static ?string $openedUrl = null;

    /** @var array<string, array<string, mixed>> */
    public static array $options = [];

    /** @var resource|null */
    public $context;

    private int $position = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        self::$openedUrl = $path;
        /** @var array<string, array<string, mixed>> $contextOptions */
        $contextOptions = stream_context_get_options($this->context);
        self::$options = $contextOptions;

        return true;
    }

    public function stream_read(int $count): string
    {
        $chunk = substr(self::$body, $this->position, $count);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen(self::$body);
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return [];
    }
}
