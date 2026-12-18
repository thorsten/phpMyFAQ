<?php

/**
 * Helper class for phpMyFAQ FAQs.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL wasn't distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ\Helper
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2010-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2010-11-12
 */

declare(strict_types=1);

namespace phpMyFAQ\Helper;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Exception\CommonMarkException;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\MarkdownConverter;
use phpMyFAQ\Category;
use phpMyFAQ\Configuration;
use phpMyFAQ\Entity\FaqEntity;
use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Faq;
use phpMyFAQ\Link;
use phpMyFAQ\Link\Util\TitleSlugifier;
use phpMyFAQ\Utils;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\UrlAttributeSanitizer;

/**
 * Class FaqHelper
 *
 * @package phpMyFAQ\Helper
 */
class FaqHelper extends AbstractHelper
{
    /**
     * Constructor.
     */
    public function __construct(Configuration $configuration)
    {
        $this->configuration = $configuration;
    }

    /**
     * Extends URL fragments (e.g. <a href="#foo">) with the full default URL.
     */
    public function rewriteUrlFragments(string $answer, string $currentUrl): string
    {
        return str_replace('href="#', 'href="' . htmlspecialchars($currentUrl, ENT_QUOTES) . '#', $answer);
    }

    /**
     * Renders a preview of the answer
     *
     * @param string $answer The answer to be previewed
     * @param int    $wordCount The number of words to display in the preview
     * @return string The preview of the answer
     * @throws CommonMarkException
     */
    public function renderAnswerPreview(string $answer, int $wordCount): string
    {
        return Utils::chopString(strip_tags($this->renderAnswer($answer)), $wordCount);
    }

    /**
     * Converts a Markdown answer to HTML when the Markdown editor is on, and returns the answer
     * unchanged otherwise. Raw HTML in Markdown is stripped, unsafe links are dropped.
     *
     * @throws CommonMarkException
     */
    public function renderAnswer(string $answer): string
    {
        if (!$this->configuration->get(item: 'main.enableMarkdownEditor')) {
            return $answer;
        }

        $environment = new Environment([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new GithubFlavoredMarkdownExtension());

        return new MarkdownConverter($environment)
            ->convert($answer)
            ->getContent();
    }

    /**
     * Creates an overview with all categories with their FAQs.
     */
    public function createOverview(Category $category, Faq $faq, string $language = ''): array
    {
        $category->transform(0);

        $faq->getAllFaqs(Faq::SORTING_TYPE_CATID_FAQID, ['lang' => $language, 'status' => FaqStatus::Published->value]);

        return $faq->faqRecords;
    }

    /**
     * Returns the URL for a given FAQ Entity and category ID.
     */
    public function createFaqUrl(FaqEntity $faqEntity, int $categoryId): string
    {
        return sprintf(
            '%scontent/%d/%d/%s/%s.html',
            $this->configuration->getDefaultUrl(),
            $categoryId,
            $faqEntity->getId(),
            $faqEntity->getLanguage(),
            TitleSlugifier::slug($faqEntity->getQuestion()),
        );
    }

    /**
     * Remove <script> tags, we don't need them
     */
    public function cleanUpContent(string $content): string
    {
        $contentLength = strlen($content);
        // An allowlist entry may carry a ":port" suffix for the server-side PDF
        // image fetcher; the browser-side sanitizer matches host names only.
        $allowedHosts = array_values(array_map(
            static fn(string $host): string => (
                preg_replace('/^(\[[0-9a-f:.]+\]|[^:\[\]]+):\d{1,5}$/i', replacement: '$1', subject: trim($host)) ?? ''
            ),
            $this->configuration->getAllowedMediaHosts(),
        ));
        $defaultHost = parse_url($this->configuration->getDefaultUrl(), PHP_URL_HOST);
        if (is_string($defaultHost)) {
            $allowedHosts[] = $defaultHost;
        }
        $forceHttpsUrls = filter_var($this->configuration->get(item: 'security.useSslOnly'), FILTER_VALIDATE_BOOLEAN);
        // The default URL sanitizer is replaced by one that additionally keeps
        // Base64-encoded raster images on <img> elements; "data" stays out of the
        // allowed schemes, so it remains blocked for iframes, links and other media.
        $sanitizerConfig = new HtmlSanitizerConfig();
        foreach ($sanitizerConfig->getAttributeSanitizers() as $attributeSanitizer) {
            if (!$attributeSanitizer instanceof UrlAttributeSanitizer) {
                continue;
            }

            $sanitizerConfig = $sanitizerConfig->withoutAttributeSanitizer($attributeSanitizer);
        }

        $htmlSanitizer = new HtmlSanitizer(
            $sanitizerConfig
                ->withAttributeSanitizer(new MediaUrlAttributeSanitizer())
                ->withMaxInputLength($contentLength + 1)
                ->allowSafeElements()
                ->allowRelativeLinks()
                ->allowStaticElements()
                ->allowRelativeMedias()
                ->forceHttpsUrls($forceHttpsUrls)
                ->allowElement('iframe', ['title', 'src', 'width', 'height', 'allow', 'allowfullscreen'])
                ->allowMediaSchemes(['https', 'http', 'mailto'])
                ->allowMediaHosts($allowedHosts)
                ->allowLinkSchemes(['https', 'http', 'mailto']),
        );

        // Pre-encode whitespace in src/href attribute values, since Symfony HtmlSanitizer
        // rejects URLs containing unencoded spaces and strips the attribute entirely.
        $content =
            preg_replace_callback(
                '/\b(src|href)\s*=\s*"([^"]*)"/i',
                static fn(array $matches): string => sprintf(
                    '%s="%s"',
                    $matches[1],
                    str_replace([' ', "\t"], ['%20', '%09'], $matches[2]),
                ),
                $content,
            ) ?? $content;

        // Suppress HTML parser warnings during sanitization. Dom\HTMLDocument::createFromString()
        // emits tokenizer warnings for slightly malformed user-generated HTML content, and a
        // registered error handler (e.g. Symfony ErrorHandler) may otherwise convert them to
        // uncaught ErrorExceptions.
        $previousErrorReporting = error_reporting(E_ALL & ~E_WARNING);
        set_error_handler(static fn(int $severity): bool => ($severity & E_WARNING) !== 0);
        try {
            $sanitizedContent = $htmlSanitizer->sanitize($content);
        } finally {
            restore_error_handler();
            error_reporting($previousErrorReporting);
        }

        $strippedContent = preg_replace(
            '/<iframe\b(?:(?!src)[^>])*>\s*<\/iframe>/i',
            replacement: '',
            subject: $sanitizedContent,
        );
        $sanitizedContent = $strippedContent ?? $sanitizedContent;

        return preg_replace_callback(
            '/style\s*=\s*"([^"]*)"/i',
            static function (array $matches): string {
                $styles = explode(';', $matches[1]);
                $filteredStyles = array_filter(
                    $styles,
                    static fn(string $style): bool => stripos(trim($style), needle: 'overflow:') !== 0,
                );
                $newStyle = implode('; ', $filteredStyles);
                // Remove the style attribute if empty
                return $newStyle !== '' && $newStyle !== '0' ? 'style="' . $newStyle . '"' : '';
            },
            $sanitizedContent,
        ) ?? $sanitizedContent;
    }

    /**
     * Converts old internal links to the current format
     * Formats from:
     * - http://<url>/index.php?action=artikel&cat=<category id>&id=<id>
     * - http://<url>/index.php?action=artikel&cat=<category id>&id=<id>&artlang=<language>
     * - http://<url>/index.php?action=faq&cat=<category id>&id=<id>
     * - http://<url>/index.php?action=faq&cat=<category id>&id=<id>&artlang=<language>
     * - supports also HTML encoded parameter (&#61; instead of =, & instead of &)
     * - relative links in an attribute value ("index.php?...", "./index.php?...", "/<base path>/index.php?...")
     *
     * Only links to this installation are converted: relative ones and absolute ones whose host and
     * base path match the configured default URL, whatever the scheme. Links with the same query shape
     * that point to another site are left untouched.
     *
     * to the new URL structure:
     * https://<url>/content/<category id>/<id>/<language>/<the question with underscores as spaces>.html
     */
    public function convertOldInternalLinks(string $question, string $answer): string
    {
        $link = new Link($this->configuration->getDefaultUrl(), $this->configuration);

        // Match legacy URLs in both their plain form and the entity-encoded form the HTML sanitizer
        // produces (`=` becomes `&#61;`, `&` becomes `&amp;`). The pattern is applied to the answer as-is
        // — never to an html_entity_decode()'d copy — so that entity-encoded content elsewhere in the
        // answer (e.g. a neutralized `&lt;img onerror=...&gt;` payload) is not reactivated. Each match is
        // replaced with a freshly built, safe URL.
        $eq = '(?:=|&#61;)';
        $amp = '(?:&|&amp;)';
        $pattern =
            '~(https?://[^\s"\'<>?#]+?/|(?<=["\'])/(?:[^\s"\'<>?#]*?/)?|(?<=["\'])(?:\./)?)index\.php\?action'
            . $eq
            . '(artikel|faq)'
            . $amp
            . 'cat'
            . $eq
            . '(\d+)'
            . $amp
            . 'id'
            . $eq
            . '(\d+)'
            . '(?:'
            . $amp
            . 'artlang'
            . $eq
            . '([a-z]{2}))?~i';

        return preg_replace_callback(
            $pattern,
            function (array $matches) use ($question, $link): string {
                $baseUrl = $this->configuration->getDefaultUrl();
                if (!$this->pointsToThisInstallation($matches[1], $baseUrl)) {
                    return $matches[0];
                }

                $categoryId = (int) $matches[3];
                $faqId = (int) $matches[4];
                $language = $matches[5] ?? $this->configuration->getLanguage()->getLanguage();
                if ($language === '' || $language === '0') {
                    $language = 'en';
                }

                return sprintf(
                    '%scontent/%d/%d/%s/%s.html',
                    $baseUrl,
                    $categoryId,
                    $faqId,
                    $language,
                    $link->getSEOTitle($question),
                );
            },
            $answer,
        ) ?? $answer;
    }

    /**
     * Decides whether the part of a legacy link in front of "index.php" addresses this installation.
     *
     * @param string $linkPrefix "" or "./" (relative), "/<path>/" (path-absolute) or "http(s)://<host>/<path>/"
     */
    private function pointsToThisInstallation(string $linkPrefix, string $defaultUrl): bool
    {
        if ($linkPrefix === '' || $linkPrefix === './') {
            return true;
        }

        $installation = $this->withoutSchemeAndDefaultPort($defaultUrl);

        if (str_starts_with($linkPrefix, '/')) {
            $pathStart = strpos($installation, needle: '/');

            return $pathStart !== false && $linkPrefix === substr($installation, $pathStart);
        }

        return $this->withoutSchemeAndDefaultPort($linkPrefix) === $installation;
    }

    /**
     * Reduces an absolute URL to "<lower-case host>[:<port>]/<path>/", so that http and https
     * addresses of the same installation compare equal.
     */
    private function withoutSchemeAndDefaultPort(string $url): string
    {
        $withoutScheme = preg_replace('~^https?://~i', replacement: '', subject: $url) ?? '';
        $pathStart = strpos($withoutScheme, needle: '/');
        $host = $pathStart === false ? $withoutScheme : substr($withoutScheme, offset: 0, length: $pathStart);
        $path = $pathStart === false ? '' : substr($withoutScheme, $pathStart);

        $host = preg_replace('~:(?:80|443)$~', replacement: '', subject: strtolower($host)) ?? '';

        return $host . rtrim($path, characters: '/') . '/';
    }
}
