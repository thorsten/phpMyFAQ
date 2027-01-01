<?php

/**
 * Configures native PHP Redis-backed sessions with connectivity checks.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-02-14
 */

declare(strict_types=1);

namespace phpMyFAQ\Session;

use RuntimeException;

class RedisSessionHandler
{
    public const string DEFAULT_DSN = 'tcp://redis:6379?database=0';

    /* @mago-expect lint:no-ini-set - registering the Redis session handler requires runtime session settings */
    public static function configure(string $dsn = '', bool $validate = false): void
    {
        if (!extension_loaded('redis')) {
            throw new RuntimeException('Redis session handler requires the PHP redis extension (ext-redis).');
        }

        $redisDsn = trim($dsn) !== '' ? trim($dsn) : self::DEFAULT_DSN;

        if ($validate) {
            self::validateConnection($redisDsn);
        }

        ini_set('session.save_handler', value: 'redis');
        ini_set('session.save_path', value: $redisDsn);
    }

    private const float MAX_TIMEOUT_SECONDS = 3.0;

    public static function validateConnection(string $dsn, float $timeoutSeconds = 1.0): void
    {
        $timeoutSeconds = min(max($timeoutSeconds, 0.1), self::MAX_TIMEOUT_SECONDS);

        [$socketTarget, $displayTarget] = self::buildSocketTarget($dsn);

        $errno = 0;
        $errorString = '';
        /* @mago-expect lint:no-error-control-operator - connection failure is reported via $errno/$errorString below */
        $connection = @stream_socket_client(
            $socketTarget,
            $errno,
            $errorString,
            $timeoutSeconds,
            STREAM_CLIENT_CONNECT,
        );

        if ($connection === false) {
            throw new RuntimeException(sprintf('Redis connection failed for %s.', $displayTarget));
        }

        // Verify the service speaks Redis by sending PING and checking for +PONG
        fwrite($connection, data: "PING\r\n");
        stream_set_timeout($connection, (int) ceil($timeoutSeconds));
        $response = fgets($connection, length: 128);
        fclose($connection);

        // A server that demands authentication answers the bare PING with -NOAUTH: it is
        // reachable and speaks Redis, and the session handler signs in with the DSN itself.
        $reply = $response === false ? '' : trim($response);
        if (!str_starts_with($reply, '+PONG') && !str_starts_with($reply, '-NOAUTH')) {
            throw new RuntimeException(sprintf('Redis connection failed for %s.', $displayTarget));
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function buildSocketTarget(string $dsn): array
    {
        $parsedUrl = parse_url($dsn);
        if (!is_array($parsedUrl) || !array_key_exists('scheme', $parsedUrl)) {
            throw new RuntimeException('Invalid Redis DSN for sessions.');
        }

        $scheme = strtolower($parsedUrl['scheme']);
        if ($scheme === 'redis' || $scheme === 'tcp') {
            $host = $parsedUrl['host'] ?? '127.0.0.1';
            $port = (int) ($parsedUrl['port'] ?? 6379);
            return [sprintf('tcp://%s:%d', $host, $port), sprintf('%s:%d', $host, $port)];
        }

        if ($scheme === 'unix') {
            $path = $parsedUrl['path'] ?? '';
            if ($path === '') {
                throw new RuntimeException('Invalid Redis unix socket DSN for sessions.');
            }

            return ['unix://' . $path, $path];
        }

        throw new RuntimeException(sprintf('Unsupported Redis DSN scheme "%s" for sessions.', $scheme));
    }
}
