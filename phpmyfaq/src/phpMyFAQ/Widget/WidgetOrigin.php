<?php

/**
 * An origin that may embed the widget.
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
 * @since     2026-12-17
 */

declare(strict_types=1);

namespace phpMyFAQ\Widget;

use InvalidArgumentException;

final readonly class WidgetOrigin
{
    private const array DEFAULT_PORTS = ['http' => 80, 'https' => 443];

    private function __construct(
        private string $origin,
    ) {
    }

    /**
     * Accepts exactly an origin: scheme, host and optional port. A trailing slash is tolerated.
     *
     * @throws InvalidArgumentException
     */
    public static function fromString(string $origin): self
    {
        $origin = trim($origin);
        $parts = self::parse($origin);

        $path = $parts['path'] ?? '';
        if (
            $path !== '' && $path !== '/'
            || array_key_exists('query', $parts)
            || array_key_exists('fragment', $parts)
            || array_key_exists('user', $parts)
            || array_key_exists('pass', $parts)
        ) {
            throw new InvalidArgumentException(sprintf(
                '"%s" is not an origin: give scheme, host and optional port only, e.g. https://shop.example.com',
                $origin,
            ));
        }

        // Browsers send an internationalised host name in its punycode form (xn--...), so a host
        // with other characters would never match.
        if (preg_match('/[^\x00-\x7F]/', (string) ($parts['host'] ?? '')) === 1) {
            throw new InvalidArgumentException(sprintf(
                '"%s" is not an origin: write an internationalised host name in its punycode form (xn--...).',
                $origin,
            ));
        }

        return self::fromParts($parts, $origin);
    }

    /**
     * The origin of an absolute http(s) URL; path, query and fragment are ignored.
     *
     * @throws InvalidArgumentException
     */
    public static function ofUrl(string $url): self
    {
        $url = trim($url);

        return self::fromParts(self::parse($url), $url);
    }

    public function toString(): string
    {
        return $this->origin;
    }

    public function equals(self $other): bool
    {
        return $this->origin === $other->origin;
    }

    /**
     * @return array<string, int|string>
     * @throws InvalidArgumentException
     */
    private static function parse(string $value): array
    {
        $parts = preg_match('/\s/', $value) === 1 ? false : parse_url($value);
        if (!is_array($parts)) {
            throw new InvalidArgumentException(sprintf('"%s" is not a URL.', $value));
        }

        return $parts;
    }

    /**
     * @param array<string, int|string> $parts
     * @throws InvalidArgumentException
     */
    private static function fromParts(array $parts, string $given): self
    {
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (!array_key_exists($scheme, self::DEFAULT_PORTS) || $host === '' || str_contains($host, '*')) {
            throw new InvalidArgumentException(sprintf(
                '"%s" is not an origin: the scheme has to be http or https and the host a plain host name.',
                $given,
            ));
        }

        if (str_starts_with($host, '[')) {
            $host = self::canonicalIpv6Host($host, $given);
        }

        $port = array_key_exists('port', $parts) ? (int) $parts['port'] : null;
        $suffix = $port === null || $port === self::DEFAULT_PORTS[$scheme] ? '' : ':' . $port;

        return new self($scheme . '://' . $host . $suffix);
    }

    /**
     * Serialises a bracketed IPv6 literal the way browsers do in an Origin header (WHATWG URL
     * standard): eight lowercase hex pieces without leading zeros, the first longest run of at
     * least two zero pieces compressed to "::". [0:0:0:0:0:0:0:1] and [::1] are the same origin.
     *
     * @throws InvalidArgumentException
     */
    private static function canonicalIpv6Host(string $host, string $given): string
    {
        $address = str_ends_with($host, ']') ? substr($host, offset: 1, length: -1) : '';
        $binary = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false ? false : inet_pton($address);
        if (!is_string($binary) || strlen($binary) !== 16) {
            throw new InvalidArgumentException(sprintf(
                '"%s" is not an origin: the IPv6 address is not valid.',
                $given,
            ));
        }

        /** @var list<int> $pieces */
        $pieces = array_values((array) unpack('n8', $binary));

        $bestStart = -1;
        $bestLength = 1;
        for ($start = 0; $start < 8; ++$start) {
            $length = 0;
            while (($start + $length) < 8 && $pieces[$start + $length] === 0) {
                ++$length;
            }

            if ($length > $bestLength) {
                $bestStart = $start;
                $bestLength = $length;
            }
        }

        $hex = array_map(static fn(int $piece): string => dechex($piece), $pieces);
        if ($bestStart === -1) {
            return '[' . implode(':', $hex) . ']';
        }

        return (
            '['
            . implode(':', array_slice($hex, offset: 0, length: $bestStart))
            . '::'
            . implode(':', array_slice($hex, $bestStart + $bestLength))
            . ']'
        );
    }
}
