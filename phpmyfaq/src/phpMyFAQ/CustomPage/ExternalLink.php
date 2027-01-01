<?php

/**
 * A safe external link of a custom page: an absolute http or https URL.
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
 * @since     2026-12-14
 */

declare(strict_types=1);

namespace phpMyFAQ\CustomPage;

final readonly class ExternalLink
{
    private const array TARGETS = ['blank', 'self', 'parent'];

    private function __construct(
        public string $url,
        public string $title,
        public string $target,
    ) {
    }

    /**
     * @throws \InvalidArgumentException when the URL is not an absolute http or https URL
     */
    public static function fromStrings(?string $url, ?string $title, ?string $target): ?self
    {
        $url = (string) $url;
        if (preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            throw new \InvalidArgumentException('The external link contains a control character.');
        }

        $url = trim($url);
        if ($url === '') {
            return null;
        }

        $parts = parse_url($url);
        $scheme = is_array($parts) ? strtolower($parts['scheme'] ?? '') : '';
        $host = is_array($parts) ? $parts['host'] ?? '' : '';
        if (!in_array($scheme, ['http', 'https'], strict: true) || $host === '') {
            throw new \InvalidArgumentException('The external link must be an absolute http or https URL.');
        }

        $title = trim((string) $title);
        $target = ltrim(strtolower(trim((string) $target)), characters: '_');

        return new self(
            $url,
            $title === '' ? $url : $title,
            in_array($target, self::TARGETS, strict: true) ? $target : 'self',
        );
    }

    public static function tryFromStrings(?string $url, ?string $title, ?string $target): ?self
    {
        try {
            return self::fromStrings($url, $title, $target);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
