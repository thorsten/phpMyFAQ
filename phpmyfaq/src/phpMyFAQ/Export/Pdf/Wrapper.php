<?php

/**
 * Main PDF class for phpMyFAQ which "just" extends the TCPDF library.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @author    Peter Beauvain <pbeauvain@web.de>
 * @author    Krzysztof Kruszynski <thywolf@wolf.homelinux.net>
 * @copyright 2004-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2004-11-21
 */

declare(strict_types=1);

namespace phpMyFAQ\Export\Pdf;

use Exception;
use phpMyFAQ\Configuration;
use phpMyFAQ\Date;
use phpMyFAQ\Export\Pdf\Engine\PdfEngineInterface;
use phpMyFAQ\Export\Pdf\Engine\TcpdfEngine;
use phpMyFAQ\Link\Util\TitleSlugifier;
use phpMyFAQ\Strings;
use phpMyFAQ\Translation;

/**
 * Class Wrapper
 *
 * @package phpMyFAQ\Export\Pdf
 */
/* @mago-ignore lint:too-many-methods */
class Wrapper
{
    /**
     * Default left page margin in mm, mirroring the engine's left-margin default.
     */
    private const float MARGIN_LEFT = 15;

    /**
     * Default right page margin in mm, mirroring the engine's right-margin default.
     */
    private const float MARGIN_RIGHT = 15;

    /**
     * With or without bookmarks.
     */
    public bool $enableBookmarks = false;

    /**
     * Full export from admin backend?
     */
    public bool $isFullExport = false;

    /**
     * Categories.
     *
     * @var array<int, array<string, mixed>>
     */
    public array $categories = [];

    /**
     * The current category.
     */
    public int $category;

    /**
     * The current faq.
     *
     * @var array<string, mixed>
     */
    public array $faq = [];

    /**
     * Configuration. Optional until injected via setConfig(); rendering requires it.
     */
    protected ?Configuration $config = null;

    /**
     * Returns the configuration or fails loudly when setConfig() was not called
     * before rendering started.
     */
    private function config(): Configuration
    {
        return (
            $this->config ?? throw new \LogicException('Wrapper::setConfig() must be called before rendering a PDF.')
        );
    }

    /**
     * Question.
     */
    private string $question = '';

    /**
     * Font files.
     */
    private array $fontFiles = [
        'zh' => 'cid0cs',
        'zh_tw' => 'cid0ct',
        'ja' => 'cid0jp',
        'ko' => 'cid0kr',
        'cs' => 'dejavusans',
        'sk' => 'dejavusans',
        'el' => 'dejavusans',
        'he' => 'dejavusans',
        'tr' => 'dejavusans',
        'default' => 'dejavusans',
    ];

    /**
     * Current font.
     */
    private string $currentFont = 'dejavusans';

    private string $customHeader = '';

    private string $customFooter = '';

    private readonly PdfEngineInterface $engine;

    private readonly ExternalImageFetcher $externalImageFetcher;

    /**
     * Constructor.
     */
    public function __construct(?PdfEngineInterface $engine = null, ?ExternalImageFetcher $externalImageFetcher = null)
    {
        $this->engine = $engine ?? new TcpdfEngine();
        $this->externalImageFetcher = $externalImageFetcher ?? new ExternalImageFetcher();

        // Check on RTL
        if ('rtl' === Translation::get(key: 'direction')) {
            $this->engine->setRtl(true);
        }

        // Set font
        $metaLanguage = Translation::getString(key: 'metaLanguage');
        if ($metaLanguage !== '' && array_key_exists($metaLanguage, $this->fontFiles)) {
            $this->currentFont = (string) $this->fontFiles[$metaLanguage];
        }

        // Register render-time callbacks so the engine's Header/Footer hooks
        // call back into this renderer's domain logic.
        $this->engine->onHeader($this->renderHeader(...));
        $this->engine->onFooter($this->renderFooter(...));
    }

    public function Open(): void
    {
        $this->engine->open();
    }

    public function Output(string $name, string $dest): string
    {
        return $this->engine->output($name, $dest);
    }

    public function AddPage(): void
    {
        $this->engine->addPage();
    }

    public function setPrintHeader(bool $val = true): void
    {
        $this->engine->setPrintHeader($val);
    }

    public function SetDisplayMode(mixed $zoom): void
    {
        $this->engine->setDisplayMode($zoom);
    }

    public function SetMargins(float $left, float $top, float $right = -1): void
    {
        $this->engine->setMargins($left, $top, $right);
    }

    public function SetHeaderMargin(float $margin): void
    {
        $this->engine->setHeaderMargin($margin);
    }

    public function SetFooterMargin(float $margin): void
    {
        $this->engine->setFooterMargin($margin);
    }

    public function SetCreator(string $creator): void
    {
        $this->engine->setCreator($creator);
    }

    public function SetTitle(string $title): void
    {
        $this->engine->setTitle($title);
    }

    public function SetAuthor(string $author): void
    {
        $this->engine->setAuthor($author);
    }

    public function SetFont(string $family, string $style = '', float $size = 0): void
    {
        $this->engine->setFont($family, $style, $size);
    }

    public function Ln(?float $h = null): void
    {
        $this->engine->ln($h);
    }

    public function Write(float $h, string $txt): void
    {
        $this->engine->write($h, $txt);
    }

    public function Bookmark(string $txt, int $level = 0, float $y = -1): void
    {
        $this->engine->bookmark($txt, $level, $y);
    }

    /**
     * Setter for the category name.
     *
     * @param int $category Entity name
     */
    public function setCategory(int $category): void
    {
        $this->category = $category;
    }

    /**
     * Setter for the question.
     *
     * @param string $question Question
     */
    public function setQuestion(string $question = ''): void
    {
        $this->question = $question;
    }

    /**
     * Setter for a category array.
     *
     * @param array<int, array<string, mixed>> $categories Categories
     */
    public function setCategories(array $categories): void
    {
        $this->categories = $categories;
    }

    public function setConfig(Configuration $configuration): void
    {
        $this->config = $configuration;
    }

    /**
     * The header of the PDF file.
     */
    public function renderHeader(): void
    {
        // Set a custom header and footer
        $this->setCustomHeader();

        $title = array_key_exists($this->category, $this->categories)
            ? (string) ($this->categories[$this->category]['name'] ?? '')
            : '';

        $this->engine->setTextColor(0, 0, 0);
        $this->engine->setFont($this->currentFont, 'B', 14);

        if (0 < Strings::strlen($this->customHeader)) {
            $this->engine->writeHtmlCell(w: 0, h: 0, x: 0, y: 0, html: $this->customHeader);
            $this->engine->ln();
            $this->engine->writeHtmlCell(
                w: 0,
                h: 0,
                x: 0,
                y: 0,
                html: html_entity_decode($title, ENT_QUOTES, encoding: 'utf-8'),
                border: 0,
                ln: 0,
                fill: false,
                reseth: true,
                align: 'C',
            );
            return;
        }

        $this->engine->multiCell(
            w: 0,
            h: 10,
            txt: html_entity_decode($title, ENT_QUOTES, encoding: 'utf-8'),
            border: 0,
            align: 'C',
        );
        $this->engine->setMargins(self::MARGIN_LEFT, $this->engine->getLastH() + 5, self::MARGIN_RIGHT);
    }

    /**
     * Sets custom header.
     */
    public function setCustomHeader(): void
    {
        $this->customHeader = $this->inlineLocalImages(html_entity_decode(
            (string) $this->config()->get(item: 'main.customPdfHeader'),
            ENT_QUOTES,
            encoding: 'utf-8',
        ));
    }

    /**
     * The footer of the PDF file.
     * @throws Exception
     */
    public function renderFooter(): void
    {
        // Set a custom footer
        $this->setCustomFooter();

        $date = new Date($this->config());

        $footer = sprintf(
            $this->config()->get(item: 'spam.mailAddressInExport') ? '© %d %s <%s> | %s' : '© %d %s %s| %s',
            date(format: 'Y'),
            (string) $this->config()->get(item: 'main.metaPublisher'),
            $this->config()->get(item: 'spam.mailAddressInExport') ? $this->config()->getAdminEmail() : '',
            $date->format(date(format: 'Y-m-d H:i')),
        );

        if (0 < Strings::strlen($this->customFooter)) {
            $this->engine->writeHtmlCell(w: 0, h: 0, x: null, y: null, html: $this->customFooter);
        }

        $this->engine->setTextColor(0, 0, 0);
        $this->engine->setY(-25);
        $this->engine->setFont($this->currentFont, '', 10);
        $this->engine->cell(
            w: 0,
            h: 10,
            txt: Translation::getString(key: 'ad_gen_page') . ' ' . $this->engine->getAliasNumPage() . ' / '
                . $this->engine->getAliasNbPages(),
            border: 0,
            ln: 0,
            align: 'C',
        );
        $this->engine->setY(-20);
        $this->engine->setFont($this->currentFont, 'B', 8);
        $this->engine->cell(w: 0, h: 10, txt: $footer, border: 0, ln: 1, align: 'C');
        if (!$this->enableBookmarks) {
            $this->engine->setY(-15);
            $this->engine->setFont($this->currentFont, '', 8);
            $baseUrl = $this->config()->getDefaultUrl() . 'content';
            if ($this->faq !== []) {
                if (array_key_exists($this->category, $this->categories)) {
                    $baseUrl .= '/' . (int) ($this->categories[$this->category]['id'] ?? 0);
                }

                $baseUrl .= '/' . (string) ($this->faq['id'] ?? '');
                $baseUrl .= '/' . (string) ($this->faq['lang'] ?? '');
                $baseUrl .= '/' . TitleSlugifier::slug($this->question) . '.html';
            }

            $this->engine->cell(
                w: 0,
                h: 10,
                txt: 'URL: ' . $baseUrl,
                border: 0,
                ln: 1,
                align: 'C',
                fill: false,
                link: $baseUrl,
            );
        }
    }

    /**
     * Sets custom footer.
     */
    public function setCustomFooter(): void
    {
        $this->customFooter = $this->inlineLocalImages(
            (string) ($this->config()->get(item: 'main.customPdfFooter') ?? ''),
        );
    }

    /**
     * Adds a table of content for exports of the complete FAQ.
     */
    public function addFaqToc(): void
    {
        $this->engine->addTocPage();

        // Title
        $this->engine->setFont($this->currentFont, 'B', 24);
        $this->engine->multiCell(w: 0, h: 0, txt: $this->config()->getTitle(), border: 0, align: 'C');
        $this->engine->ln();

        // TOC
        $this->engine->setFont($this->currentFont, 'B', 16);
        $this->engine->multiCell(w: 0, h: 0, txt: Translation::getString('msgTableOfContent'), border: 0, align: 'C');
        $this->engine->ln();
        $this->engine->setFont($this->currentFont, '', 12);

        // Render TOC
        $this->engine->addToc(
            page: 1,
            numbersfont: $this->currentFont,
            filler: '.',
            tocName: Translation::getString('msgTableOfContent'),
            style: 'B',
            color: [128, 0, 0],
        );
        $this->engine->endTocPage();
    }

    /**
     * Returns the current font for PDF export.
     */
    public function getCurrentFont(): string
    {
        return $this->currentFont;
    }

    /**
     * Sets the FAQ array.
     *
     * @param array<string, mixed> $faq
     */
    public function setFaq(array $faq): void
    {
        $this->faq = $faq;
    }

    /**
     * Resolves an image source for the engine to draw, converting local and data-URI
     * images to embedded base64 data where possible. This is necessary as the
     * underlying PDF library does not support external images from self-signed
     * certificates.
     *
     * Returns [resolvedFile, resolvedType] to draw, or null to skip the image.
     *
     * @param string $file Name of the file containing the image or a '@' character followed by the image data
     *                     string. To link an image without embedding it on the document, set an asterisk
     *                     character before the URL (i.e.: '*http://www.example.com/image.jpg').
     * @param string $type Image format inferred from the file extension if not specified.
     * @return array{0: string, 1: string}|null
     */
    private function resolveImage(string $file, string $type): ?array
    {
        // Pass through raw image data ('@' prefix) and non-embedded links ('*' prefix)
        // without filesystem lookup.
        if ($file !== '' && ($file[0] === '@' || $file[0] === '*')) {
            return [$file, $type];
        }

        if (str_starts_with($file, 'data:')) {
            $matches = [];
            if (preg_match('#^data:[^;]+;base64,(.+)$#', $file, $matches)) {
                $decoded = base64_decode($matches[1], strict: true);
                if ($decoded !== false && $this->checkBase64Image($decoded)) {
                    return ['@' . $decoded, $type];
                }
            }

            return null;
        }

        $path = parse_url($file, PHP_URL_PATH);
        if ($path === false || $path === null) {
            return null;
        }

        // URL-decode the file path to handle filenames with spaces and other special characters
        $path = urldecode($path);

        $type = pathinfo($path, PATHINFO_EXTENSION);
        $resolvedPath = $this->concatenatePaths((string) PMF_ROOT_DIR, $path);
        if ($resolvedPath === '' || !$this->isWithinRoot($resolvedPath)) {
            return null;
        }

        if (!is_file($resolvedPath) || !is_readable($resolvedPath)) {
            return null;
        }

        $data = file_get_contents($resolvedPath);
        if ($data === false) {
            return null;
        }

        // A readable file under content/ that is not an image (e.g. a PHP or config file
        // referenced via a crafted <img src>) must never reach the PDF engine, which would
        // otherwise try to parse it and could leak its contents.
        if (!$this->checkBase64Image($data)) {
            return null;
        }

        return ['@' . $data, $type];
    }

    /**
     * Rewrites every <img> source to inline '@'-base64 data (or a resolvable
     * local path) via resolveImage(), and removes images that cannot be
     * resolved. Runs before the HTML reaches the PDF engine, because the
     * modern engine renders HTML images directly without calling back into
     * the Image() hook.
     */
    private function inlineLocalImages(string $html): string
    {
        return (string) preg_replace_callback(
            '/<img\b[^>]*>/i',
            /** @param array<array-key, string> $matches */
            function (array $matches): string {
                [$tag] = $matches;

                // The engine's attribute parser is last-wins, so a tag with
                // more than one src attribute could smuggle an unpoliced
                // source past a first-wins rewrite. Drop such malformed tags.
                $srcCount = preg_match_all('/(?<![\w-])src\s*=/i', $tag);
                if ($srcCount === false || $srcCount > 1) {
                    return '';
                }

                $srcMatch = [];
                $found = preg_match(
                    '/(?<![\w-])src\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+))/i',
                    $tag,
                    $srcMatch,
                    PREG_OFFSET_CAPTURE,
                );
                if ($found !== 1) {
                    return '';
                }

                /* @mago-expect analysis:docblock-type-mismatch - PREG_OFFSET_CAPTURE turns each $srcMatch element into a [text, offset] pair; mago's stub does not model the flag */
                /** @var array<array-key, array{0: string, 1: int}> $srcMatch */

                $src = '';
                foreach ([1, 2, 3] as $group) {
                    if (!array_key_exists($group, $srcMatch) || $srcMatch[$group][1] === -1) {
                        continue;
                    }

                    [$src] = $srcMatch[$group];
                    break;
                }

                if ($src === '') {
                    return '';
                }

                if (str_starts_with($src, '@') || str_starts_with($src, '*')) {
                    return $tag;
                }

                $resolved = $this->resolveImage($src, pathinfo($src, PATHINFO_EXTENSION));
                if ($resolved === null) {
                    return '';
                }

                [$file] = $resolved;
                $newSrc = str_starts_with($file, '@') ? '@' . base64_encode(substr($file, offset: 1)) : $file;

                [$attr, $attrOffset] = $srcMatch[0];
                return substr_replace($tag, 'src="' . $newSrc . '"', $attrOffset, strlen($attr));
            },
            $html,
        );
    }

    private function checkBase64Image(string $base64): bool
    {
        set_error_handler(static fn(): bool => true, E_WARNING);
        try {
            $img = imagecreatefromstring($base64);
            if (!$img) {
                return false;
            }

            $info = getimagesizefromstring($base64);
        } finally {
            restore_error_handler();
        }

        return $info && $info[0] > 0 && $info[1] > 0 && array_key_exists('mime', $info);
    }

    public function concatenatePaths(string $path, string $file): string
    {
        $trimmedPath = rtrim(str_replace(search: '\\', replace: '/', subject: $path), characters: '/');
        $trimmedFile = ltrim(str_replace(search: '\\', replace: '/', subject: $file), characters: '/');

        $pos = strpos($trimmedFile, needle: 'content/');
        if ($pos === false) {
            return '';
        }

        $relativePath = substr($trimmedFile, $pos);

        return $trimmedPath . DIRECTORY_SEPARATOR . $relativePath;
    }

    /**
     * Ensures a resolved filesystem path stays inside the phpMyFAQ web root,
     * preventing path traversal (e.g. "../../../etc/passwd") in image sources.
     */
    private function isWithinRoot(string $resolvedPath): bool
    {
        $realPath = realpath($resolvedPath);
        $realRoot = realpath((string) PMF_ROOT_DIR);

        if ($realPath === false || $realRoot === false) {
            return false;
        }

        return $realPath === $realRoot || str_starts_with($realPath, $realRoot . DIRECTORY_SEPARATOR);
    }

    /**
     * Converts external images from allowed hosts to base64 data URIs in HTML content.
     * This enables TCPDF to display external images that would otherwise fail due to SSL/certificate issues.
     *
     * Any external image that cannot be converted under the media host policy
     * (disallowed host, no allowlist, failed fetch, non-raster data) is removed
     * from the HTML instead of being handed to the engine. Local references
     * without a host, and absolute URLs pointing at this installation's own
     * host, are left untouched and resolved against the content directory by
     * inlineLocalImages(), so the server never opens a connection to itself.
     *
     * @param string $html The HTML content to process
     * @return string The processed HTML content with external images converted to base64
     */
    public function convertExternalImagesToBase64(string $html): string
    {
        $allowedHosts = $this->config instanceof Configuration ? $this->config->getAllowedMediaHosts() : [];
        $ownHost = $this->getOwnHost();

        // Pattern to match img tags with src attributes
        $pattern = '/<img\s+[^>]*src\s*=\s*["\']([^"\']+)["\'][^>]*>/i';
        return preg_replace_callback(
            $pattern,
            function (array $matches) use ($allowedHosts, $ownHost): string {
                $fullMatch = $matches[0];
                // Decode entities so the URL we check is the URL that would be fetched
                $imageUrl = html_entity_decode(trim($matches[1]), ENT_QUOTES | ENT_HTML5, encoding: 'UTF-8');

                // Parse the URL to get the host
                $parsedUrl = parse_url($imageUrl);
                if (!$parsedUrl || !array_key_exists('host', $parsedUrl)) {
                    return $fullMatch; // Local reference, resolved by inlineLocalImages()
                }

                // Images on our own host (e.g. uploaded via the editor) are read
                // from the content directory, never requested over the network.
                if ($ownHost !== null && MediaHostPolicy::normalizeHost($parsedUrl['host']) === $ownHost) {
                    return $fullMatch;
                }

                // Neutralize images whose origin (scheme, host and port) is outside
                // the policy instead of handing them to the engine.
                if (!MediaHostPolicy::isOriginAllowed($parsedUrl, $allowedHosts)) {
                    return '';
                }

                // Try to fetch the image and convert to base64. The fetcher itself
                // re-checks the policy and resolves a safe address on every redirect
                // hop, so a disallowed or unfetchable URL simply returns false here.
                try {
                    $imageData = $this->externalImageFetcher->fetch($imageUrl, $allowedHosts, $ownHost);
                } catch (Exception) {
                    return '';
                }

                if ($imageData === false || !$this->validateImageData($imageData)) {
                    return '';
                }

                $mimeType = $this->getImageMimeType($imageData);
                if ($mimeType === false) {
                    return '';
                }

                $dataUri = sprintf('data:%s;base64,%s', $mimeType, base64_encode($imageData));

                return str_replace($matches[1], $dataUri, $fullMatch);
            },
            $html,
        ) ?? '';
    }

    /**
     * Removes <link> elements from HTML content. The PDF engine would otherwise
     * try to load external stylesheets referenced by <link type="text/css"
     * href="...">, which is a server-side request the media host policy does
     * not govern.
     *
     * The pattern deliberately mirrors the one TCPDF uses to find stylesheets
     * (/<link([^\>]*?)>/is): it has no word boundary after "link", so TCPDF
     * also fetches the href of tags such as <linkx>. Removal is repeated until
     * nothing matches, otherwise stripping the inner tag of "<li<link>nk ...>"
     * would assemble a new <link> element.
     *
     * @param string $html The HTML content to process
     * @return string The HTML content without <link> elements
     */
    public function stripExternalStylesheetLinks(string $html): string
    {
        $count = 0;
        do {
            $html = preg_replace('/<link[^>]*>/i', replacement: '', subject: $html, limit: -1, count: $count) ?? '';
        } while ($count > 0);

        return $html;
    }

    /**
     * Returns the host of this installation's reference URL, or null if unknown. Images on this
     * host are read from disk, never requested over the network.
     */
    private function getOwnHost(): ?string
    {
        if (!$this->config instanceof Configuration) {
            return null;
        }

        $host = parse_url($this->config->getDefaultUrl(), PHP_URL_HOST);
        if (!is_string($host)) {
            return null;
        }

        $host = MediaHostPolicy::normalizeHost($host);

        return $host === '' ? null : $host;
    }

    /**
     * Validates that the given data appears to be a valid image.
     *
     * @param string $data The image data to validate
     * @return bool True if data appears to be a valid image
     */
    private function validateImageData(string $data): bool
    {
        if (strlen($data) < 10) {
            return false; // Too small to be a real image
        }

        // Check for common image file signatures
        $signatures = [
            'jpeg' => ["\xFF\xD8\xFF"],
            'png' => ["\x89PNG\r\n\x1A\n"],
            'gif' => ['GIF87a', 'GIF89a'],
            'webp' => ['RIFF'],
            'bmp' => ['BM'],
        ];

        foreach ($signatures as $signature) {
            foreach ($signature as $sig) {
                if (!str_starts_with($data, $sig)) {
                    continue;
                }

                return true;
            }
        }

        return false;
    }

    /**
     * Determines the MIME type of image data.
     *
     * @param string $data The image data
     * @return string|false The MIME type or false if not determined
     */
    private function getImageMimeType(string $data): string|false
    {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo === false) {
            // Fallback to header-based detection
            if (str_starts_with($data, "\xFF\xD8\xFF")) {
                return 'image/jpeg';
            }

            if (str_starts_with($data, "\x89PNG\r\n\x1A\n")) {
                return 'image/png';
            }

            if (str_starts_with($data, 'GIF87a') || str_starts_with($data, 'GIF89a')) {
                return 'image/gif';
            }

            if (str_starts_with($data, 'RIFF')) {
                return 'image/webp';
            }

            // Fallback to header-based detection
            if (str_starts_with($data, 'BM')) {
                return 'image/bmp';
            }

            return false;
        }

        $mimeType = finfo_buffer($finfo, $data);

        // Ensure it's actually an image MIME type
        if ($mimeType && str_starts_with($mimeType, 'image/')) {
            return $mimeType;
        }

        return false;
    }

    /**
     * Writes HTML content, pre-processing external images to base64 data URIs.
     * This method converts external images from allowed hosts to base64 data URIs
     * before passing the content to the engine for rendering.
     *
     * @param string $html HTML content to write
     * @param bool $ln If true, the position after the call will be moved to the next line
     * @param bool $fill Indicates if the background must be painted (true) or transparent (false)
     * @param bool $reseth If true, reset the last cell height
     * @param bool $cell If true, add the current left/right/top/bottom cell margins to the coordinates
     * @param string $align Allows centering or align the image on the current line
     */
    public function WriteHTML(
        string $html,
        bool $ln = true,
        bool $fill = false,
        bool $reseth = false,
        bool $cell = false,
        string $align = '',
    ): void {
        // Pre-process HTML content: drop external stylesheet references and
        // convert external images from allowed hosts to base64, then delegate.
        $html = $this->convertExternalImagesToBase64($this->stripExternalStylesheetLinks($html));
        $this->engine->writeHtml($this->inlineLocalImages($html), $ln, $fill, $reseth, $cell, $align);
    }
}
