<?php

/**
 * ext/filter wrapper class.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2009-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2009-01-28
 */

declare(strict_types=1);

namespace phpMyFAQ;

use phpMyFAQ\Helper\IframeSourceSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HttpFoundation\Request;

/**
 * Class Filter
 *
 * @package phpMyFAQ
 */
class Filter
{
    /**
     * Static wrapper method for filter_input().
     *
     * @template TDefault
     *
     * @param int      $type Filter type
     * @param string   $variableName Variable name
     * @param int      $filter Filter
     * @param TDefault $default Default value
     *
     * @return ($filter is 515|517|518|273|274|275 ? string|TDefault : ($filter is 257 ? int|TDefault : ($filter is 258 ? bool|TDefault : ($filter is 259 ? float|TDefault : mixed))))
     */
    public static function filterInput(int $type, string $variableName, int $filter, mixed $default = null): mixed
    {
        $return = $filter === FILTER_SANITIZE_SPECIAL_CHARS ? filter_input($type, $variableName, FILTER_CALLBACK, [
                'options' => new Filter()->filterSanitizeString(...),
            ]) : filter_input($type, $variableName, $filter);

        return is_null($return) || $return === false ? $default : $return;
    }

    /**
     * Static wrapper method for filter_input_array.
     *
     * @param int   $type Filter type
     * @param array $definition Definition
     */
    public static function filterInputArray(int $type, array $definition): array|bool|null
    {
        return filter_input_array($type, $definition);
    }

    /**
     * Static wrapper method for filter_var().
     *
     * The conditional return type narrows the result by filter so callers stop
     * receiving `mixed`. Literal filter values are used because mago currently
     * resolves named constants in conditional types as class names; the values
     * map to:
     *   515 = FILTER_SANITIZE_SPECIAL_CHARS, 257 = FILTER_VALIDATE_INT,
     *   258 = FILTER_VALIDATE_BOOLEAN.
     * On failure the method returns `$default`, so each branch is unioned with
     * the `TDefault` template (which resolves to `null` when no default is given,
     * or e.g. `string`/`array` when a typed default is passed).
     *
     * Interim workaround: mago already infers native `filter_var()` return types
     * from validation flags, but not through this wrapper (the `$filter` argument
     * is a runtime variable here). Migrate hot call sites to native `filter_var()`
     * once that inference is richer. See https://github.com/carthage-software/mago/issues/1117
     *
     * @template TDefault
     *
     * @param mixed    $variable Variable
     * @param int      $filter Filter
     * @param TDefault $default Default value
     *
     * @return ($filter is 515|517|518|273|274|275 ? string|TDefault : ($filter is 257 ? int|TDefault : ($filter is 258 ? bool|TDefault : ($filter is 259 ? float|TDefault : mixed))))
     */
    public static function filterVar(mixed $variable, int $filter, mixed $default = null): mixed
    {
        // FILTER_CALLBACK walks into arrays and would hand an array to callers that were
        // promised a string; every other filter already rejects an array.
        if (is_array($variable)) {
            return $default;
        }

        $return = $filter === FILTER_SANITIZE_SPECIAL_CHARS
            ? filter_var($variable, FILTER_CALLBACK, ['options' => new Filter()->filterSanitizeString(...)])
            : filter_var($variable, $filter);

        return $return === false || $return === null ? $default : $return;
    }

    /**
     * Validates an email address and sanitizes it for safe output.
     *
     * @template TDefault
     *
     * @param TDefault $default Default value
     *
     * @return string|TDefault
     */
    public static function filterEmail(mixed $variable, mixed $default = null): mixed
    {
        $validated = self::filterVar($variable, FILTER_VALIDATE_EMAIL, $default);
        if ($validated !== null && $validated !== false && $validated !== $default) {
            return self::filterVar($validated, FILTER_SANITIZE_SPECIAL_CHARS, $default);
        }

        return $validated;
    }

    /**
     * Static wrapper method for filter_var_array().
     */
    public static function filterArray(array $array, array|int $options = FILTER_UNSAFE_RAW): bool|array|null
    {
        return filter_var_array($array, $options);
    }

    /**
     * Filters a query string.
     */
    public static function getFilteredQueryString(): string
    {
        $urlData = [];
        $cleanUrlData = [];

        $request = Request::createFromGlobals();
        $queryString = $request->getQueryString();

        if ($queryString === null) {
            return '';
        }

        parse_str($queryString, $urlData);

        foreach ($urlData as $key => $urlPart) {
            $cleanKey = strip_tags((string) $key);
            $cleanUrlData[$cleanKey] = self::sanitizeQueryValue($urlPart);
        }

        return http_build_query($cleanUrlData, arg_separator: '&', encoding_type: PHP_QUERY_RFC3986);
    }

    /**
     * Recursively sanitizes query string values by stripping tags.
     */
    private static function sanitizeQueryValue(mixed $value): string|array
    {
        if (is_array($value)) {
            return array_map(self::sanitizeQueryValue(...), $value);
        }

        return strip_tags((string) $value);
    }

    /**
     * This method is a polyfill for FILTER_SANITIZE_STRING, deprecated since PHP 8.1.
     */
    public function filterSanitizeString(string $string): string
    {
        $string = str_replace("\x00", replace: '', subject: $string);
        $string = strip_tags($string);
        return str_replace(["'", '"'], ['&apos;', '&quot;'], $string);
    }

    /**
     * Filters a variable containing HTML: removes unsafe elements and attributes via
     * Symfony's HtmlSanitizer, so safe HTML markup is kept intact. Unlike
     * removeAttributes(), inline style attributes are preserved.
     *
     * @template TDefault
     *
     * @param mixed         $variable Variable
     * @param TDefault|null $default Default value
     *
     * @return string|TDefault
     */
    public static function filterHtml(mixed $variable, mixed $default = null): mixed
    {
        if (!is_string($variable)) {
            return $default ?? '';
        }

        $config = self::sanitizerConfig()->allowAttribute('style', allowedElements: '*');

        return new HtmlSanitizer($config)->sanitize(str_replace(search: '&#13;', replace: '', subject: $variable));
    }

    /**
     * Sanitizes HTML by allowing safe elements and attributes via Symfony's HtmlSanitizer.
     * Embedded iframes are kept only for rich text, i.e. when the allowed media hosts are
     * given, and only with an https source of one of these hosts.
     *
     * @param string[] $allowedIframeHosts Allowed media hosts (records.allowedMediaHosts)
     */
    public static function removeAttributes(string $html = '', array $allowedIframeHosts = []): string
    {
        // remove broken stuff
        $html = str_replace(search: '&#13;', replace: '', subject: $html);

        $config = self::sanitizerConfig();
        if ($allowedIframeHosts !== []) {
            $config = $config
                ->allowElement('iframe', ['title', 'src', 'width', 'height', 'allow', 'allowfullscreen'])
                ->withAttributeSanitizer(new IframeSourceSanitizer($allowedIframeHosts));
        }

        $sanitizer = new HtmlSanitizer($config);

        return $sanitizer->sanitize($html);
    }

    /**
     * Sanitizes the HTML of a user comment. Only the markup of the comment editor survives
     * (paragraphs, line breaks, bold, italic, underline, strikethrough, lists and links) and
     * no element keeps a class, id or style attribute: the page's Bootstrap CSS would otherwise
     * let a commenter lay a fake dialog or a full-page overlay over the FAQ. Links are marked
     * as user-generated and cannot open in another browsing context.
     */
    public static function sanitizeComment(string $html): string
    {
        $config = new HtmlSanitizerConfig()
            ->withMaxInputLength(-1)
            ->allowLinkSchemes(['http', 'https', 'mailto'])
            ->allowRelativeLinks()
            ->allowElement('a', ['href', 'title'])
            ->forceAttribute('a', 'rel', 'nofollow noopener noreferrer ugc');

        foreach (['p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'strike', 'del', 'ul', 'ol', 'li'] as $element) {
            $config = $config->allowElement($element);
        }

        // Unwrap layout and other formatting elements, keeping their text
        $unwrapped = [
            'div',
            'span',
            'section',
            'article',
            'header',
            'footer',
            'aside',
            'nav',
            'main',
            'font',
            'h1',
            'h2',
            'h3',
            'h4',
            'h5',
            'h6',
            'small',
            'big',
            'mark',
            'sub',
            'sup',
            'code',
            'pre',
            'blockquote',
            'table',
            'thead',
            'tbody',
            'tfoot',
            'tr',
            'th',
            'td',
            'caption',
            'dl',
            'dt',
            'dd',
            'figure',
            'figcaption',
        ];
        foreach ($unwrapped as $element) {
            $config = $config->blockElement($element);
        }

        return new HtmlSanitizer($config)->sanitize(str_replace(search: '&#13;', replace: '', subject: $html));
    }

    /**
     * Shared HtmlSanitizer configuration: safe elements only, no form controls.
     * The input length limit is lifted so large FAQ answers stay intact when saving.
     */
    private static function sanitizerConfig(): HtmlSanitizerConfig
    {
        return new HtmlSanitizerConfig()
            ->withMaxInputLength(-1)
            ->allowSafeElements()
            ->allowRelativeLinks()
            ->allowRelativeMedias()
            ->allowAttribute('class', allowedElements: '*')
            ->allowAttribute('id', allowedElements: '*')
            ->allowAttribute('dir', allowedElements: '*')
            ->allowAttribute('name', allowedElements: '*')
            ->allowAttribute('target', allowedElements: 'a')
            ->allowAttribute('controls', allowedElements: ['audio', 'video'])
            ->blockElement('form')
            ->blockElement('input')
            ->blockElement('textarea')
            ->blockElement('select')
            ->blockElement('button');
    }
}
