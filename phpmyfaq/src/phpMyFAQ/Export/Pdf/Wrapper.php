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
use phpMyFAQ\Link;
use phpMyFAQ\Strings;
use phpMyFAQ\Translation;
use TCPDF;

if (!defined(constant_name: 'PMF_ROOT_DIR')) {
    define(constant_name: 'PMF_ROOT_DIR', value: __DIR__ . '/../../../');
}

if (!defined(constant_name: 'PMF_SRC_DIR')) {
    define(constant_name: 'PMF_SRC_DIR', value: __DIR__ . '/../../');
}

define(constant_name: 'K_TCPDF_EXTERNAL_CONFIG', value: true);

define(constant_name: 'K_PATH_URL', value: '');

/*
 * path to TCPDF
 *
 */
define(constant_name: 'K_PATH_MAIN', value: PMF_SRC_DIR . '/libs/tecnickcom/tcpdf/');

/*
 * path for PDF fonts
 */
define(constant_name: 'K_PATH_FONTS', value: PMF_SRC_DIR . '/fonts/');

/*
 * cache directory for temporary files (full path)
 */
define(constant_name: 'K_PATH_CACHE', value: PMF_ROOT_DIR . '/content/user/images/');

/*
 * cache directory for temporary files (url path)
 */
define(constant_name: 'K_PATH_URL_CACHE', value: K_PATH_CACHE);

/*
 * images directory
 */
define(constant_name: 'K_PATH_IMAGES', value: PMF_ROOT_DIR . '/content/user/images/');

/*
 * blank image
 */
define(constant_name: 'K_BLANK_IMAGE', value: K_PATH_IMAGES . '_blank.png');

/*
 * page format
 */
define(constant_name: 'PDF_PAGE_FORMAT', value: 'A4');

/*
 * page orientation (P=portrait, L=landscape)
 */
define(constant_name: 'PDF_PAGE_ORIENTATION', value: 'P');

/*
 * document creator
 */
define(constant_name: 'PDF_CREATOR', value: 'TCPDF');

/*
 * document author
 */
define(constant_name: 'PDF_AUTHOR', value: 'TCPDF');

/*
 * header title
 */
define(constant_name: 'PDF_HEADER_TITLE', value: 'phpMyFAQ');

/*
 * header description string
 */
define(constant_name: 'PDF_HEADER_STRING', value: 'by phpMyFAQ - www.phpmyfaq.de');

/*
 * image logo
 */
define(constant_name: 'PDF_HEADER_LOGO', value: 'tcpdf_logo.jpg');

/*
 * header logo image width [mm]
 */
define(constant_name: 'PDF_HEADER_LOGO_WIDTH', value: 30);

/*
 * document unit of measure [pt=point, mm=millimeter, cm=centimeter, in=inch]
 */
define(constant_name: 'PDF_UNIT', value: 'mm');

/*
 * header margin
 */
define(constant_name: 'PDF_MARGIN_HEADER', value: 5);

/*
 * footer margin
 */
define(constant_name: 'PDF_MARGIN_FOOTER', value: 10);

/*
 * top margin
 */
define(constant_name: 'PDF_MARGIN_TOP', value: 27);

/*
 * bottom margin
 */
define(constant_name: 'PDF_MARGIN_BOTTOM', value: 25);

/*
 * left margin
 */
define(constant_name: 'PDF_MARGIN_LEFT', value: 15);

/*
 * right margin
 */
define(constant_name: 'PDF_MARGIN_RIGHT', value: 15);

/*
 * default main font name
 */
define(constant_name: 'PDF_FONT_NAME_MAIN', value: 'arialunicid0');

/*
 * default main font size
 */
define(constant_name: 'PDF_FONT_SIZE_MAIN', value: 10);

/*
 * default data font name
 */
define(constant_name: 'PDF_FONT_NAME_DATA', value: 'arialunicid0');

/*
 * default data font size
 */
define(constant_name: 'PDF_FONT_SIZE_DATA', value: 8);

/*
 * default monospaced font name
 */
define(constant_name: 'PDF_FONT_MONOSPACED', value: 'DejaVuSansMono');

/*
 * ratio used to adjust the conversion of pixels to user units
 */
define(constant_name: 'PDF_IMAGE_SCALE_RATIO', value: 1);

/*
 * magnification factor for titles
 */
define(constant_name: 'HEAD_MAGNIFICATION', value: 1.1);

/*
 * height of cell respect font height
 */
define(constant_name: 'K_CELL_HEIGHT_RATIO', value: 1.25);

/*
 * title magnification respect main font size
 */
define(constant_name: 'K_TITLE_MAGNIFICATION', value: 1.3);

/*
 * reduction factor for a small font
 */
define(constant_name: 'K_SMALL_RATIO', value: 2 / 3);

/**
 * Class Wrapper
 *
 * @package phpMyFAQ\Export\Pdf
 */
class Wrapper extends TCPDF
{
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
     */
    public array $categories = [];

    /**
     * The current category.
     */
    public int $category;

    /**
     * The current faq.
     */
    public array $faq = [];

    /**
     * Configuration.
     */
    protected ?Configuration $config = null;

    /**
     * Question.
     */
    private string $question = '';

    /**
     * Font files.
     */
    private array $fontFiles = [
        'zh' => 'arialunicid0',
        'zh_tw' => 'arialunicid0',
        'ja' => 'arialunicid0',
        'ko' => 'arialunicid0',
        'cs' => 'dejavusans',
        'sk' => 'dejavusans',
        'el' => 'arialunicid0',
        'he' => 'arialunicid0',
        'tr' => 'dejavusans',
        'default' => 'dejavusans',
    ];

    /**
     * Current font.
     */
    private string $currentFont = 'dejavusans';

    private string $customHeader = '';

    private string $customFooter = '';

    /**
     * Constructor.
     */
    public function __construct()
    {
        parent::__construct(PDF_PAGE_ORIENTATION, PDF_UNIT, PDF_PAGE_FORMAT);

        $this->setFontSubsetting(enable: false);

        // set image scale factor
        $this->setImageScale(PDF_IMAGE_SCALE_RATIO);

        // set default monospaced font
        $this->SetDefaultMonospacedFont(PDF_FONT_MONOSPACED);

        // Check on RTL
        if ('rtl' === Translation::get(key: 'direction')) {
            $this->setRTL(enable: true);
        }

        // Set font
        if (array_key_exists(Translation::get(key: 'metaLanguage'), $this->fontFiles)) {
            $this->currentFont = (string) $this->fontFiles[Translation::get(key: 'metaLanguage')];
        }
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
     * @param array $categories Categories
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
    #[\Override]
    public function Header(): void
    {
        // Set a custom header and footer
        $this->setCustomHeader();

        $title = array_key_exists($this->category, $this->categories) ? $this->categories[$this->category]['name'] : '';

        $this->SetTextColor(col1: 0, col2: 0, col3: 0);
        $this->SetFont($this->currentFont, style: 'B', size: 14);

        if (0 < Strings::strlen($this->customHeader)) {
            $this->writeHTMLCell(w: 0, h: 0, x: 0, y: 0, html: $this->customHeader);
            $this->Ln();
            $this->writeHTMLCell(
                w: 0,
                h: 0,
                x: 0,
                y: 0,
                html: html_entity_decode((string) $title, ENT_QUOTES, encoding: 'utf-8'),
                border: 0,
                ln: 0,
                fill: false,
                reseth: true,
                align: 'C',
            );
        } else {
            $this->MultiCell(
                w: 0,
                h: 10,
                txt: html_entity_decode((string) $title, ENT_QUOTES, encoding: 'utf-8'),
                border: 0,
                align: 'C',
            );
            $this->SetMargins(PDF_MARGIN_LEFT, $this->getLastH() + 5, PDF_MARGIN_RIGHT);
        }
    }

    /**
     * Sets custom header.
     */
    public function setCustomHeader(): void
    {
        $this->customHeader = html_entity_decode(
            (string) $this->config->get(item: 'main.customPdfHeader'),
            ENT_QUOTES,
            encoding: 'utf-8',
        );
    }

    /**
     * The footer of the PDF file.
     * @throws Exception
     */
    #[\Override]
    public function Footer(): void
    {
        // Set a custom footer
        $this->setCustomFooter();

        $date = new Date($this->config);

        $footer = sprintf(
            $this->config->get(item: 'spam.mailAddressInExport') ? '© %d %s <%s> | %s' : '© %d %s %s| %s',
            date(format: 'Y'),
            $this->config->get(item: 'main.metaPublisher'),
            $this->config->get(item: 'spam.mailAddressInExport') ? $this->config->getAdminEmail() : '',
            $date->format(date(format: 'Y-m-d H:i')),
        );

        if (0 < Strings::strlen($this->customFooter)) {
            $this->writeHTMLCell(w: 0, h: 0, x: null, y: null, html: $this->customFooter);
        }

        $currentTextColor = $this->TextColor;
        $this->SetTextColor(col1: 0, col2: 0, col3: 0);
        $this->SetY(-25);
        $this->SetFont($this->currentFont, style: '', size: 10);
        $this->Cell(
            w: 0,
            h: 10,
            txt: Translation::get(key: 'ad_gen_page') . ' ' . $this->getAliasNumPage() . ' / '
                . $this->getAliasNbPages(),
            border: 0,
            ln: 0,
            align: 'C',
        );
        $this->SetY(-20);
        $this->SetFont($this->currentFont, style: 'B', size: 8);
        $this->Cell(w: 0, h: 10, txt: $footer, border: 0, ln: 1, align: 'C');
        if (!$this->enableBookmarks) {
            $this->SetY(-15);
            $this->SetFont($this->currentFont, style: '', size: 8);
            $baseUrl = 'index.php';
            if ($this->faq !== []) {
                $baseUrl .= '?action=faq&';
                $baseUrl .= 'cat=0';
                if (array_key_exists($this->category, $this->categories)) {
                    $baseUrl .= 'cat=' . $this->categories[$this->category]['id'];
                }

                $baseUrl .= '&id=' . $this->faq['id'];
                $baseUrl .= '&artlang=' . $this->faq['lang'];
            }

            $url = $this->config->getDefaultUrl() . $baseUrl;
            $link = new Link($url, $this->config);
            $link->setTitle($this->question);
            $this->Cell(
                w: 0,
                h: 10,
                txt: 'URL: ' . $link->toString(),
                border: 0,
                ln: 1,
                align: 'C',
                fill: false,
                link: $link->toString(),
            );
        }

        $this->TextColor = $currentTextColor;
    }

    /**
     * Sets custom footer.
     */
    public function setCustomFooter(): void
    {
        $this->customFooter = $this->config->get(item: 'main.customPdfFooter') ?? '';
    }

    /**
     * Adds a table of content for exports of the complete FAQ.
     */
    public function addFaqToc(): void
    {
        $this->addTOCPage();

        // Title
        $this->SetFont($this->currentFont, style: 'B', size: 24);
        $this->MultiCell(w: 0, h: 0, txt: $this->config->getTitle(), border: 0, align: 'C');
        $this->Ln();

        // TOC
        $this->SetFont($this->currentFont, style: 'B', size: 16);
        $this->MultiCell(w: 0, h: 0, txt: Translation::get(key: 'msgTableOfContent'), border: 0, align: 'C');
        $this->Ln();
        $this->SetFont($this->currentFont, style: '', size: 12);

        // Render TOC
        $this->addTOC(
            page: 1,
            numbersfont: $this->currentFont,
            filler: '.',
            toc_name: Translation::get(key: 'msgTableOfContent'),
            style: 'B',
            color: [128, 0, 0],
        );
        $this->endTOCPage();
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
     */
    public function setFaq(array $faq): void
    {
        $this->faq = $faq;
    }

    /**
     * Extends the TCPDF::Image() method to convert all images to base64 encoded images.
     * This is necessary as TCPDF does not support external images from self-signed certificates.
     *
     * @param string $file Name of the file containing the image or a '@' character followed by the image data
     *                          string. To link an image without embedding it on the document, set an asterisk
     *                          character before the URL (i.e.: '*http://www.example.com/image.jpg').
     * @param float|null $x Abscissa of the upper-left corner (LTR) or upper-right corner (RTL).
     * @param float|null $y Ordinate of the upper-left corner (LTR) or upper-right corner (RTL).
     * @param float    $w Width of the image in the page. If not specified or equal to zero, it is automatically
     *                          calculated.
     * @param float    $h Height of the image in the page. If not specified or equal to zero, it is automatically
     *                          calculated.
     * @param string $type Image format. Possible values are (case-insensitive): JPEG and PNG (without a GD library)
     *                          and all images supported by GD: GD, GD2, GD2PART, GIF, JPEG, PNG, BMP, XBM, XPM;. If
     *                          not specified, the type is inferred from the file extension.
     * @param string $link URL or identifier returned by AddLink().
     * @param string $align Indicates the alignment of the pointer next to image insertion relative to image height.
     * @param bool   $resize If true resizes (reduce) the image to fit $w and $h (requires a GD or ImageMagick library);
     *                          if false do not resize; if two force resize in all cases (upscaling and downscaling).
     * @param int    $dpi dot-per-inch resolution used on resize
     * @param string $palign Allows centering or aligning the image on the current line.
     * @param bool   $ismask true if this image is a mask, false otherwise
     * @param mixed  $imgmask Image object returned by this function or false
     * @param int   $border Indicates if borders must be drawn around the cell.
     * @param mixed $fitbox If not, false scale image dimensions proportionally to fit within the ($w, $h) box.
     *                          $fitbox can be true or a 2-character string indicating the image alignment inside
     *                          the box. The first character indicates the horizontal alignment (L = left, C =
     *                          center, R = right) the second character indicates the vertical algnment (T = top, M
     *                          = middle, B = bottom).
     * @param bool  $hidden If true, do not display the image.
     * @param bool  $fitonpage If true, the image is resized to not exceed page dimensions.
     * @param bool  $alt If true, the image will be added as alternative and not directly printed (the ID of the
     *                          image will be returned).
     * @param array $alternateImages Array of alternate images IDs. Each alternative image must be an array with
     *                               two values:
     *                               an integer representing the image ID (the value returned by the Image method) and a
     *                               boolean value to indicate if the image is the default for printing.
     */
    #[\Override]
    /* @mago-ignore lint:excessive-parameter-list */
    public function Image(
        $file,
        $x = null,
        $y = null,
        $w = 0,
        $h = 0,
        $type = '',
        $link = '',
        $align = '',
        $resize = false,
        $dpi = 300,
        $palign = '',
        $ismask = false,
        $imgmask = false,
        $border = 0,
        $fitbox = false,
        $hidden = false,
        $fitonpage = false,
        $alt = false,
        $alternateImages = [],
    ): void {
        // Pass through raw image data ('@' prefix) and data URIs without
        // filesystem lookup. Nested references inside inline SVG data are still
        // routed through the overridden loaders below.
        if (is_string($file) && $file !== '' && $file[0] === '@') {
            parent::Image(
                $file,
                $x,
                $y,
                $w,
                $h,
                $type,
                $link,
                $align,
                $resize,
                $dpi,
                $palign,
                $ismask,
                $imgmask,
                $border,
                $fitbox,
                $hidden,
                $fitonpage,
                $alt,
                $alternateImages,
            );
            return;
        }

        if (is_string($file) && str_starts_with($file, 'data:')) {
            if (preg_match('#^data:[^;]+;base64,(.+)$#', $file, $matches)) {
                $decoded = base64_decode($matches[1], strict: true);
                if ($decoded !== false && $this->checkBase64Image($decoded)) {
                    parent::Image(
                        '@' . $decoded,
                        $x,
                        $y,
                        $w,
                        $h,
                        $type,
                        $link,
                        $align,
                        $resize,
                        $dpi,
                        $palign,
                        $ismask,
                        $imgmask,
                        $border,
                        $fitbox,
                        $hidden,
                        $fitonpage,
                        $alt,
                        $alternateImages,
                    );
                    return;
                }
            }
            return;
        }

        // Everything else is resolved against the local content directory;
        // remote URLs are never fetched here.
        $resolvedPath = $this->resolveLocalImagePath((string) $file);
        if ($resolvedPath === null) {
            return;
        }

        $data = file_get_contents($resolvedPath);
        if ($data === false || !$this->checkBase64Image($data)) {
            return;
        }

        $type = pathinfo($resolvedPath, PATHINFO_EXTENSION);
        $file = '@' . $data;

        parent::Image(
            $file,
            $x,
            $y,
            $w,
            $h,
            $type,
            $link,
            $align,
            $resize,
            $dpi,
            $palign,
            $ismask,
            $imgmask,
            $border,
            $fitbox,
            $hidden,
            $fitonpage,
            $alt,
            $alternateImages,
        );
    }

    /**
     * Extends TCPDF::ImageSVG() so that SVG references are never fetched from
     * the network. TCPDF dispatches ".svg" sources (and nested <image> elements
     * inside SVG documents) here instead of Image(), and its loader follows
     * redirects without any host policy (SSRF, CWE-918). Only inline data and
     * files below the local content directory are rendered.
     *
     * @param string     $file      Name of the SVG file or a '@' character followed by the SVG data string
     * @param float|null $x         Abscissa of the upper-left corner
     * @param float|null $y         Ordinate of the upper-left corner
     * @param float      $w         Width of the image in the page
     * @param float      $h         Height of the image in the page
     * @param string     $link      URL or identifier returned by AddLink()
     * @param string     $align     Alignment of the pointer next to image insertion
     * @param string     $palign    Centering or aligning the image on the current line
     * @param int        $border    Indicates if borders must be drawn around the cell
     * @param bool       $fitonpage If true, the image is resized to not exceed page dimensions
     */
    #[\Override]
    /* @mago-ignore lint:excessive-parameter-list */
    public function ImageSVG(
        $file,
        $x = null,
        $y = null,
        $w = 0,
        $h = 0,
        $link = '',
        $align = '',
        $palign = '',
        $border = 0,
        $fitonpage = false,
    ): void {
        $data = $this->loadVectorImage($file);
        if ($data === null) {
            return;
        }

        parent::ImageSVG('@' . $data, $x, $y, $w, $h, $link, $align, $palign, $border, $fitonpage);
    }

    /**
     * Extends TCPDF::ImageEps() so that EPS/AI references are never fetched from
     * the network. See ImageSVG() for the rationale.
     *
     * @param string     $file           Name of the EPS/AI file or a '@' character followed by the data string
     * @param float|null $x              Abscissa of the upper-left corner
     * @param float|null $y              Ordinate of the upper-left corner
     * @param float      $w              Width of the image in the page
     * @param float      $h              Height of the image in the page
     * @param string     $link           URL or identifier returned by AddLink()
     * @param bool       $useBoundingBox Specifies whether to position the bounding box (true) or the complete canvas
     * @param string     $align          Alignment of the pointer next to image insertion
     * @param string     $palign         Centering or aligning the image on the current line
     * @param int        $border         Indicates if borders must be drawn around the cell
     * @param bool       $fitonpage      If true, the image is resized to not exceed page dimensions
     * @param bool       $fixoutvals     If true, remove values outside the bounding box
     */
    #[\Override]
    /* @mago-ignore lint:excessive-parameter-list */
    public function ImageEps(
        $file,
        $x = null,
        $y = null,
        $w = 0,
        $h = 0,
        $link = '',
        $useBoundingBox = true,
        $align = '',
        $palign = '',
        $border = 0,
        $fitonpage = false,
        $fixoutvals = false,
    ): void {
        $data = $this->loadVectorImage($file);
        if ($data === null) {
            return;
        }

        parent::ImageEps(
            '@' . $data,
            $x,
            $y,
            $w,
            $h,
            $link,
            $useBoundingBox,
            $align,
            $palign,
            $border,
            $fitonpage,
            $fixoutvals,
        );
    }

    /**
     * Loads vector image data for ImageSVG()/ImageEps() from inline data or a
     * file below the local content directory. Returns null for anything else,
     * in particular for remote URLs.
     */
    private function loadVectorImage(mixed $file): ?string
    {
        if (!is_string($file) || $file === '') {
            return null;
        }

        if ($file[0] === '@') {
            return substr($file, 1);
        }

        $resolvedPath = $this->resolveLocalImagePath($file);
        if ($resolvedPath === null) {
            return null;
        }

        $data = file_get_contents($resolvedPath);

        return $data === false ? null : $data;
    }

    /**
     * Resolves an image reference (local path or URL) to a readable file below
     * the phpMyFAQ content directory. Only the path component of a URL is used,
     * so no reference handed to a TCPDF loader can trigger a network request.
     *
     * @return string|null The resolved filesystem path, or null if it cannot be served
     */
    private function resolveLocalImagePath(string $file): ?string
    {
        // TCPDF marks non-embedded external streams with a leading '*'; we treat
        // them like any other reference and never fetch them.
        if ($file !== '' && $file[0] === '*') {
            $file = substr($file, 1);
        }

        $path = parse_url($file, PHP_URL_PATH);
        if ($path === false || $path === null || $path === '') {
            return null;
        }

        // URL-decode the file path to handle filenames with spaces and other special characters
        $path = urldecode($path);

        $resolvedPath = $this->concatenatePaths(PMF_ROOT_DIR, $path);
        if ($resolvedPath === '' || !$this->isWithinRoot($resolvedPath)) {
            return null;
        }

        if (!is_file($resolvedPath) || !is_readable($resolvedPath)) {
            return null;
        }

        return $resolvedPath;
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

        return $info && $info[0] > 0 && $info[1] > 0 && isset($info['mime']);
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
        $realRoot = realpath(PMF_ROOT_DIR);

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
     * from the HTML instead of being handed to TCPDF: its own loaders would
     * otherwise fetch the URL and follow redirects without any host check.
     * Local references without a host, and absolute URLs pointing at this
     * installation's own host, are left untouched and resolved against the
     * content directory by the Image()/ImageSVG()/ImageEps() overrides, so the
     * server never opens a connection to itself.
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
                if ($parsedUrl === false || !isset($parsedUrl['host'])) {
                    return $fullMatch; // Local reference, resolved by the image loaders
                }

                // Images on our own host (e.g. uploaded via the editor) are read
                // from the content directory, never requested over the network.
                if ($ownHost !== null && $this->normalizeHost($parsedUrl['host']) === $ownHost) {
                    return $fullMatch;
                }

                // Check if the origin (scheme, host and port) is in the allowed list
                if (!$this->isOriginAllowed($parsedUrl, $allowedHosts)) {
                    return ''; // Neutralize images from hosts outside the policy
                }

                // Try to fetch the image and convert to base64
                try {
                    $imageData = $this->fetchExternalImage($imageUrl, $allowedHosts);
                } catch (Exception) {
                    return '';
                }

                if ($imageData === false) {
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
     * Removes <link> elements from HTML content. TCPDF fetches external
     * stylesheets referenced by <link type="text/css" href="..."> without any
     * host policy, which would reopen the server-side request vector.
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
        do {
            $html = preg_replace('/<link[^>]*>/i', '', $html, limit: -1, count: $count) ?? '';
        } while ($count > 0);

        return $html;
    }

    /**
     * Checks whether a host is covered by the configured media host allowlist.
     *
     * Matches an exact hostname or any subdomain of an allowed host. Empty
     * entries and the disabled sentinel "0" are ignored, and so is an optional
     * ":port" suffix on an entry (see isOriginAllowed() for the port policy).
     *
     * @param string   $host         The hostname to check
     * @param string[] $allowedHosts The configured allowlist
     * @return bool True if the host is allowed
     */
    private function isHostAllowed(string $host, array $allowedHosts): bool
    {
        return $this->findAllowedEntry($host, $allowedHosts) !== null;
    }

    /**
     * Checks whether a parsed URL may be fetched under the media host policy:
     * HTTP(S) only, the host must be allowlisted, and the port must be the
     * scheme default unless the matching allowlist entry names that port
     * ("host:port"). Without the port rule an allowlisted host would expose
     * every service listening on that machine to server-side requests.
     *
     * @param array<string, mixed> $parsedUrl    Result of parse_url()
     * @param string[]             $allowedHosts The configured allowlist
     */
    private function isOriginAllowed(array $parsedUrl, array $allowedHosts): bool
    {
        if (!isset($parsedUrl['host'])) {
            return false;
        }

        $scheme = strtolower((string) ($parsedUrl['scheme'] ?? 'http'));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return false;
        }

        $entry = $this->findAllowedEntry((string) $parsedUrl['host'], $allowedHosts);
        if ($entry === null) {
            return false;
        }

        $defaultPort = $scheme === 'https' ? 443 : 80;
        $port = isset($parsedUrl['port']) ? (int) $parsedUrl['port'] : $defaultPort;

        return $port === ($entry['port'] ?? $defaultPort);
    }

    /**
     * Finds the allowlist entry covering the given host.
     *
     * @param string[] $allowedHosts The configured allowlist
     * @return array{host: string, port: int|null}|null The matching entry, or null
     */
    private function findAllowedEntry(string $host, array $allowedHosts): ?array
    {
        $host = $this->normalizeHost($host);
        if ($host === '') {
            return null;
        }

        foreach ($allowedHosts as $allowedHost) {
            $entry = $this->parseAllowedEntry((string) $allowedHost);
            if ($entry === null) {
                continue;
            }

            // Allow exact match or subdomain match
            if ($host === $entry['host'] || str_ends_with($host, '.' . $entry['host'])) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * Parses one allowlist entry ("host", "host:port" or "[v6]:port") into its
     * host and optional port. Empty entries and the disabled sentinel "0" yield null.
     *
     * @return array{host: string, port: int|null}|null
     */
    private function parseAllowedEntry(string $entry): ?array
    {
        $entry = strtolower(trim($entry));
        if ($entry === '' || $entry === '0') {
            return null;
        }

        $port = null;
        if (preg_match('/^(\[[0-9a-f:.]+\]|[^:\[\]]+):(\d{1,5})$/', $entry, $matches)) {
            $entry = $matches[1];
            $port = (int) $matches[2];
            if ($port < 1 || $port > 65535) {
                return null;
            }
        }

        $host = $this->normalizeHost($entry);

        return $host === '' ? null : ['host' => $host, 'port' => $port];
    }

    /**
     * Lower-cases a host and strips the brackets of an IPv6 literal, so that
     * "[::1]" from parse_url() and "::1" from configuration compare equal.
     */
    private function normalizeHost(string $host): string
    {
        $host = strtolower(trim($host));
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }

        return rtrim($host, '.');
    }

    /**
     * Returns the host of this installation's reference URL, or null if unknown.
     */
    private function getOwnHost(): ?string
    {
        if (!$this->config instanceof Configuration) {
            return null;
        }

        $host = parse_url($this->config->getDefaultUrl(), PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return null;
        }

        $host = $this->normalizeHost($host);

        return $host === '' ? null : $host;
    }

    /**
     * Resolves a host name to the IP address the fetcher may connect to.
     *
     * Every address the name resolves to must be a routable unicast address:
     * loopback, link-local (cloud metadata endpoints), unspecified, multicast
     * and other reserved ranges are refused, even for an allowlisted host.
     * RFC 1918 / ULA private ranges stay allowed because intranet image hosts
     * are a legitimate configuration; the port policy limits their exposure.
     *
     * @return string|null The vetted IP address, or null if the host must not be contacted
     */
    private function resolveSafeAddress(string $host): ?string
    {
        $host = $this->normalizeHost($host);
        if ($host === '') {
            return null;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $this->isRoutableAddress($host) ? $host : null;
        }

        $addresses = [];
        $ipv4 = gethostbynamel($host);
        if (is_array($ipv4)) {
            $addresses = $ipv4;
        }

        // dns_get_record() warns on resolver failures; phpMyFAQ turns warnings
        // into exceptions globally, and an unresolvable host is simply skipped.
        set_error_handler(static fn(): bool => true, E_WARNING);
        try {
            $records = dns_get_record($host, DNS_AAAA);
        } finally {
            restore_error_handler();
        }

        if (is_array($records)) {
            foreach ($records as $record) {
                $ipv6 = $record['ipv6'] ?? null;
                if (is_string($ipv6)) {
                    $addresses[] = $ipv6;
                }
            }
        }

        $addresses = array_values(array_unique($addresses));
        if ($addresses === []) {
            return null;
        }

        foreach ($addresses as $address) {
            if (!$this->isRoutableAddress($address)) {
                return null;
            }
        }

        return $addresses[0];
    }

    /**
     * Tells whether an IP address is a routable unicast address outside the
     * loopback, link-local, unspecified, multicast and reserved ranges.
     */
    private function isRoutableAddress(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $firstOctet = (int) explode('.', $address)[0];

            // 224.0.0.0/4 multicast, 255.255.255.255 broadcast
            return $firstOctet < 224;
        }

        $packed = inet_pton($address);
        if ($packed === false || strlen($packed) !== 16) {
            return false;
        }

        // ff00::/8 multicast
        if (ord($packed[0]) === 0xff) {
            return false;
        }

        // IPv4-mapped (::ffff:a.b.c.d) and IPv4-compatible (::a.b.c.d) addresses
        // must satisfy the IPv4 policy for the embedded address.
        $prefix = substr($packed, 0, 12);
        if ($prefix === "\0\0\0\0\0\0\0\0\0\0\xff\xff" || $prefix === "\0\0\0\0\0\0\0\0\0\0\0\0") {
            $embedded = inet_ntop(substr($packed, 12, 4));

            return $embedded !== false && $this->isRoutableAddress($embedded);
        }

        return true;
    }

    /**
     * Fetches an external image, following redirects manually so that the media
     * host allowlist is re-applied to every redirect destination. Delegating
     * redirects to the PHP stream wrapper would let an allowed origin redirect
     * the server-side request to a disallowed host (SSRF, CWE-918).
     *
     * Each hop is resolved first and the connection is opened to the vetted IP
     * address (with the original host in the Host header and TLS SNI), so a DNS
     * answer that changes between the check and the connect cannot redirect
     * the request to an internal destination.
     *
     * @param string   $url          The image URL to fetch
     * @param string[] $allowedHosts The configured allowlist
     * @return string|false The image data or false on failure
     */
    private function fetchExternalImage(string $url, array $allowedHosts): false|string
    {
        $maxRedirects = 3;
        $currentUrl = $url;
        $ownHost = $this->getOwnHost();

        for ($hop = 0; $hop <= $maxRedirects; ++$hop) {
            $parsedUrl = parse_url($currentUrl);
            if ($parsedUrl === false || !isset($parsedUrl['scheme'], $parsedUrl['host'])) {
                return false;
            }

            // Only permit HTTP(S); reject file://, php://, data://, etc.
            $scheme = strtolower($parsedUrl['scheme']);
            if ($scheme !== 'http' && $scheme !== 'https') {
                return false;
            }

            $host = $this->normalizeHost($parsedUrl['host']);

            // Our own host is only ever read from disk, never contacted.
            if ($ownHost !== null && $host === $ownHost) {
                return false;
            }

            // Re-apply the allowlist to the current hop, not just the first URL.
            if (!$this->isOriginAllowed($parsedUrl, $allowedHosts)) {
                return false;
            }

            $address = $this->resolveSafeAddress($host);
            if ($address === null) {
                return false;
            }

            $port = isset($parsedUrl['port']) ? (int) $parsedUrl['port'] : null;
            $hostHeader = $parsedUrl['host'] . ($port !== null ? ':' . $port : '');
            $connectHost = str_contains($address, ':') ? '[' . $address . ']' : $address;
            $connectUrl =
                $scheme
                . '://'
                . $connectHost
                . ($port !== null ? ':' . $port : '')
                . ($parsedUrl['path'] ?? '/')
                . (isset($parsedUrl['query']) ? '?' . $parsedUrl['query'] : '');

            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'timeout' => 10, // 10-second timeout
                    'user_agent' => 'phpMyFAQ PDF Generator/1.0',
                    'header' => 'Host: ' . $hostHeader,
                    'follow_location' => 0, // do not let the wrapper follow redirects
                    'max_redirects' => 1,
                    'ignore_errors' => true, // read the body of 3xx/4xx responses
                ],
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                    'peer_name' => $host,
                ],
            ]);

            // Clear any headers left over from a previous hop so a failed
            // connection cannot be misread using stale redirect headers.
            // The legacy variable is only ever named indirectly: PHP 8.5 emits a
            // compile-time deprecation for every literal $http_response_header
            // in the source, even inside branches that never run.
            $legacyHeaderVariable = 'http_response_header';
            if (function_exists('http_clear_last_response_headers')) {
                http_clear_last_response_headers();
            } else {
                unset(${$legacyHeaderVariable});
            }

            $responseHeaders = [];
            $body = @file_get_contents($connectUrl, use_include_path: false, context: $context);

            if (function_exists('http_get_last_response_headers')) {
                // PHP 8.5+: replaces the deprecated predefined variable.
                $responseHeaders = http_get_last_response_headers() ?? [];
            } else {
                // PHP < 8.5: the HTTP wrapper populates the variable in the local scope.
                $legacyHeaders = ${$legacyHeaderVariable} ?? null;
                if (is_array($legacyHeaders)) {
                    $responseHeaders = $legacyHeaders;
                }
            }

            [$statusCode, $location] = $this->parseHttpResponse($responseHeaders);

            // Handle redirects explicitly.
            if ($statusCode >= 300 && $statusCode < 400) {
                if ($location === null || $hop === $maxRedirects) {
                    return false; // no target, or redirect budget exhausted
                }

                $nextUrl = $this->resolveRedirectUrl($currentUrl, $location);
                if ($nextUrl === null) {
                    return false;
                }

                $currentUrl = $nextUrl;
                continue;
            }

            // Validate that we actually got image data
            if ($body === false || $body === '') {
                return false;
            }

            // Quick validation that this looks like image data
            if (!$this->validateImageData($body)) {
                return false;
            }

            return $body;
        }

        return false;
    }

    /**
     * Extracts the HTTP status code and Location header from a raw response
     * header list as produced by $http_response_header.
     *
     * @param string[] $headers Raw response header lines
     * @return array{0: int, 1: string|null} Status code and Location value
     */
    private function parseHttpResponse(array $headers): array
    {
        $statusCode = 0;
        $location = null;

        foreach ($headers as $header) {
            // A new status line resets the parse for the current response
            // (relevant if the wrapper ever surfaces multiple response blocks).
            if (preg_match('#^HTTP/\d(?:\.\d)?\s+(\d{3})#i', $header, $matches)) {
                $statusCode = (int) $matches[1];
                $location = null;
                continue;
            }

            if (stripos($header, 'Location:') === 0) {
                $location = trim(substr($header, strlen('Location:')));
            }
        }

        return [$statusCode, $location];
    }

    /**
     * Resolves a (possibly relative) Location header against the current URL.
     * Returns null when the result cannot be turned into an absolute HTTP(S) URL.
     *
     * @param string $baseUrl  The URL that produced the redirect
     * @param string $location The raw Location header value
     * @return string|null The absolute redirect target, or null on failure
     */
    private function resolveRedirectUrl(string $baseUrl, string $location): ?string
    {
        $location = trim($location);
        if ($location === '') {
            return null;
        }

        $target = parse_url($location);
        if ($target === false) {
            return null;
        }

        // Absolute URL with its own scheme and host.
        if (isset($target['scheme'], $target['host'])) {
            return $location;
        }

        $base = parse_url($baseUrl);
        if ($base === false || !isset($base['scheme'], $base['host'])) {
            return null;
        }

        $authority = $base['scheme'] . '://' . $base['host'];
        if (isset($base['port'])) {
            $authority .= ':' . $base['port'];
        }

        // Scheme-relative ("//host/path") is handled by the absolute branch above;
        // here we resolve absolute-path and relative-path references.
        if (str_starts_with($location, '/')) {
            return $authority . $location;
        }

        $basePath = $base['path'] ?? '/';
        $basePath = substr($basePath, 0, (int) strrpos($basePath, '/') + 1);
        if ($basePath === '') {
            $basePath = '/';
        }

        return $authority . $basePath . $location;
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
        finfo_close($finfo);

        // Ensure it's actually an image MIME type
        if ($mimeType && str_starts_with($mimeType, 'image/')) {
            return $mimeType;
        }

        return false;
    }

    /**
     * Override TCPDF's WriteHTML method to pre-process external images.
     * This method converts external images from allowed hosts to base64 data URIs
     * before passing the content to TCPDF for rendering.
     *
     * @param string $html HTML content to write
     * @param bool $ln If true, the position after the call will be moved to the next line
     * @param bool $fill Indicates if the background must be painted (true) or transparent (false)
     * @param bool $reseth If true, reset the last cell height
     * @param bool $cell If true, add the current left/right/top/bottom cell margins to the coordinates
     * @param string $align Allows centering or align the image on the current line
     */
    #[\Override]
    /* @mago-ignore lint:excessive-parameter-list */
    public function WriteHTML(
        // phpcs:ignore
        $html,
        $ln = true,
        $fill = false,
        $reseth = false,
        $cell = false,
        $align = '',
    ): void {
        // Pre-process HTML content: drop external stylesheet references and
        // convert external images from allowed hosts to base64
        $processedHtml = $this->stripExternalStylesheetLinks((string) $html);
        $processedHtml = $this->convertExternalImagesToBase64($processedHtml);

        // Call the parent WriteHTML method with processed content
        parent::WriteHTML($processedHtml, $ln, $fill, $reseth, $cell, $align);
    }
}
