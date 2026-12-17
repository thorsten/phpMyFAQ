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
 * @copyright 2026 phpMyFAQ Team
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

        $port = array_key_exists('port', $parts) ? (int) $parts['port'] : null;
        $suffix = $port === null || $port === self::DEFAULT_PORTS[$scheme] ? '' : ':' . $port;

        return new self($scheme . '://' . $host . $suffix);
    }
}
