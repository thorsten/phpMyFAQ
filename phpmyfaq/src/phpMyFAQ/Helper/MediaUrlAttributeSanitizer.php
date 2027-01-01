<?php

/**
 * URL attribute sanitizer that keeps Base64-encoded raster images on <img> elements.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL wasn't distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ\Helper
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-09
 */

declare(strict_types=1);

namespace phpMyFAQ\Helper;

use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\UrlAttributeSanitizer;

/**
 * Replaces Symfony's UrlAttributeSanitizer. The "data" scheme stays forbidden for
 * every URL attribute; the only exception is the "src" attribute of an <img> element
 * that carries a Base64-encoded PNG, JPEG, GIF or WebP image, e.g. an image pasted
 * from the clipboard into the editor. SVG is excluded on purpose.
 */
final readonly class MediaUrlAttributeSanitizer implements AttributeSanitizerInterface
{
    private const array DATA_IMAGE_PREFIXES = [
        'data:image/png;base64,',
        'data:image/jpeg;base64,',
        'data:image/gif;base64,',
        'data:image/webp;base64,',
    ];

    private const string BASE64_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/';

    private UrlAttributeSanitizer $urlAttributeSanitizer;

    public function __construct()
    {
        $this->urlAttributeSanitizer = new UrlAttributeSanitizer();
    }

    #[\Override]
    public function getSupportedElements(): ?array
    {
        return $this->urlAttributeSanitizer->getSupportedElements();
    }

    #[\Override]
    public function getSupportedAttributes(): ?array
    {
        return $this->urlAttributeSanitizer->getSupportedAttributes();
    }

    #[\Override]
    public function sanitizeAttribute(
        string $element,
        string $attribute,
        string $value,
        HtmlSanitizerConfig $config,
    ): ?string {
        if ($element === 'img' && $attribute === 'src' && $this->isBase64RasterImage($value)) {
            return $value;
        }

        return $this->urlAttributeSanitizer->sanitizeAttribute($element, $attribute, $value, $config);
    }

    /**
     * Uses string functions instead of a regular expression, as pasted images are
     * often several megabytes large.
     */
    private function isBase64RasterImage(string $value): bool
    {
        foreach (self::DATA_IMAGE_PREFIXES as $prefix) {
            if (!str_starts_with($value, $prefix)) {
                continue;
            }

            $payload = substr($value, strlen($prefix));
            $data = rtrim($payload, characters: '=');

            return (
                $data !== ''
                && (strlen($payload) - strlen($data)) <= 2
                && strspn($data, self::BASE64_ALPHABET) === strlen($data)
            );
        }

        return false;
    }
}
