<?php

namespace phpMyFAQ\Helper;

use League\CommonMark\Exception\CommonMarkException;
use phpMyFAQ\Category;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Entity\FaqEntity;
use phpMyFAQ\Faq;
use phpMyFAQ\Language;
use phpMyFAQ\Strings;
use phpMyFAQ\System;
use phpMyFAQ\Translation;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;

#[AllowMockObjectsWithoutExpectations]
class FaqHelperTest extends TestCase
{
    /** @var Configuration */
    private Configuration $configuration;

    /** @var FaqHelper*/
    private FaqHelper $faqHelper;

    private string $sqliteTestFile;

    protected function setUp(): void
    {
        parent::setUp();

        Strings::init();

        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();

        $this->sqliteTestFile = tempnam(sys_get_temp_dir(), 'pmf-faq-helper-');
        if ($this->sqliteTestFile === false) {
            $this->fail('Could not create temporary SQLite test file.');
        }

        copy(PMF_TEST_DIR . '/test.db', $this->sqliteTestFile);

        $dbHandle = new Sqlite3();
        $dbHandle->connect($this->sqliteTestFile, '', '');
        $this->configuration = new Configuration($dbHandle);
        $this->configuration->set('main.currentVersion', System::getVersion());
        $this->configuration->set('main.referenceURL', 'https://localhost:443/');
        $this->configuration->set('main.enableMarkdownEditor', true);
        $this->configuration->set('records.allowedMediaHosts', 'www.youtube.com,example.com,phpmyfaq.de');

        $session = $this->createStub(Session::class);
        $language = new Language($this->configuration, $session);
        $this->configuration->setLanguage($language);

        $this->faqHelper = new FaqHelper($this->configuration);
    }

    protected function tearDown(): void
    {
        if (isset($this->sqliteTestFile) && is_file($this->sqliteTestFile)) {
            @unlink($this->sqliteTestFile);
        }

        parent::tearDown();
    }

    public function testRewriteUrlFragments(): void
    {
        $content = '<a href="#Foobar">Hello, World</a>';
        $result = $this->faqHelper->rewriteUrlFragments($content, 'https://localhost:443/');

        $this->assertEquals('<a href="https://localhost:443/#Foobar">Hello, World</a>', $result);
    }

    public function testRewriteUrlFragmentsEscapesTheCurrentUrl(): void
    {
        $content = '<a href="#Foobar">Hello, World</a>';
        $result = $this->faqHelper->rewriteUrlFragments($content, '//evil.example/"><script>alert(1)</script>');

        $this->assertStringNotContainsString('<script>', $result);
        $this->assertSame(
            '<a href="//evil.example/&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;#Foobar">Hello, World</a>',
            $result,
        );
    }

    public function testCleanUpContentDropsDataLinks(): void
    {
        $content =
            '<p><a href="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==">x</a>'
            . '<a href="data:image/png;base64,iVBORw0KGgo=">y</a></p>';

        $actualOutput = $this->faqHelper->cleanUpContent($content);

        $this->assertStringNotContainsString('data:', $actualOutput);
        $this->assertStringContainsString('<a>x</a>', $actualOutput);
        $this->assertStringContainsString('<a>y</a>', $actualOutput);
    }

    #[DataProvider('allowedDataImageProvider')]
    public function testCleanUpContentKeepsBase64RasterImages(string $source): void
    {
        $content = '<p><img src="' . $source . '" alt="Pasted"></p>';

        $actualOutput = $this->faqHelper->cleanUpContent($content);

        // The sanitizer writes "=" and "+" as character references, which browsers decode again
        $this->assertSame('<p><img src="' . $source . '" alt="Pasted" /></p>', html_entity_decode($actualOutput));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function allowedDataImageProvider(): array
    {
        return [
            'png' => ['data:image/png;base64,iVBORw0KGgo='],
            'jpeg' => ['data:image/jpeg;base64,/9j/4AAQSkZJRg=='],
            'gif' => ['data:image/gif;base64,R0lGODlhAQABAAAAACw='],
            'webp' => ['data:image/webp;base64,UklGRhIAAABXRUJQ+/8='],
        ];
    }

    #[DataProvider('forbiddenDataImageProvider')]
    public function testCleanUpContentDropsOtherDataUrlsOnImages(string $source): void
    {
        $content = '<p><img src="' . $source . '" alt="Pasted"></p>';

        $actualOutput = $this->faqHelper->cleanUpContent($content);

        $this->assertStringNotContainsString('data:', strtolower($actualOutput));
        $this->assertStringNotContainsString('src=', $actualOutput);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function forbiddenDataImageProvider(): array
    {
        return [
            'svg' => ['data:image/svg+xml;base64,PHN2ZyBvbmxvYWQ9YWxlcnQoMSk+'],
            'html' => ['data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg=='],
            'not base64 encoded' => ['data:image/png,iVBORw0KGgo='],
            'extra parameter' => ['data:image/png;charset=utf-8;base64,iVBORw0KGgo='],
            'invalid payload characters' => ['data:image/png;base64,iVBOR&quot;w0KGgo='],
            'whitespace in payload' => ['data:image/png;base64,iVBOR w0KGgo='],
            'empty payload' => ['data:image/png;base64,'],
            'padding only' => ['data:image/png;base64,=='],
            'uppercase scheme' => ['DATA:image/png;base64,iVBORw0KGgo='],
            'leading whitespace' => [' data:image/png;base64,iVBORw0KGgo='],
        ];
    }

    public function testCleanUpContentDropsBase64ImagesOutsideImageSource(): void
    {
        $dataUrl = 'data:image/png;base64,iVBORw0KGgo=';
        $content =
            '<p>Before</p>'
            . '<iframe src="'
            . $dataUrl
            . '"></iframe>'
            . '<img srcset="'
            . $dataUrl
            . ' 1x" alt="a">'
            . '<video poster="'
            . $dataUrl
            . '"></video>'
            . '<p>After</p>';

        $actualOutput = $this->faqHelper->cleanUpContent($content);

        $this->assertStringNotContainsString('data:', $actualOutput);
    }

    public function testCleanUpContentAllowsMediaFromTheConfiguredDefaultUrlHost(): void
    {
        $_SERVER['HTTP_HOST'] = 'attacker.example';
        $content = '<p><img src="https://localhost/images/a.png"><img src="https://attacker.example/b.png"></p>';

        $actualOutput = $this->faqHelper->cleanUpContent($content);
        unset($_SERVER['HTTP_HOST']);

        $this->assertStringContainsString('https://localhost/images/a.png', $actualOutput);
        $this->assertStringNotContainsString('attacker.example', $actualOutput);
    }

    public function testCreateOverviewTransformsTheCategoryTreeAndCollectsPublishedFaqs(): void
    {
        $category = $this->createMock(Category::class);
        $category->expects($this->once())->method('transform')->with(0);

        $faq = new Faq($this->configuration);

        $overview = $this->faqHelper->createOverview($category, $faq, 'en');

        $this->assertSame($faq->faqRecords, $overview);
        foreach ($overview as $record) {
            $this->assertSame('en', $record['lang']);
        }
    }

    public function testConvertOldInternalLinksFallsBackToEnglishWithoutACurrentLanguage(): void
    {
        $language = $this->createStub(Language::class);
        $language->method('getLanguage')->willReturn('');

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDefaultUrl')->willReturn('https://localhost:443/');
        $configuration->method('getLanguage')->willReturn($language);

        $faqHelper = new FaqHelper($configuration);
        $content = 'See <a href="http://localhost/index.php?action=artikel&cat=42&id=123">this link</a>';

        $this->assertSame('See <a href="https://localhost:443/content/42/123/en/how-can-i-create-an-account.html">this link</a>', $faqHelper->convertOldInternalLinks(
            'How can I create an account?',
            $content,
        ));
    }

    public function testCreateFaqUrl(): void
    {
        $faqEntity = new FaqEntity();
        $faqEntity->setId(42)->setLanguage('de')->setQuestion('Foobar');

        $this->assertEquals('https://localhost:443/content/1/42/de/foobar.html', $this->faqHelper->createFaqUrl(
            $faqEntity,
            1,
        ));
    }

    public function testCleanUpContent(): void
    {
        $content =
            '<p>Some text <script>alert("Hello, world!");'
            . '</script><img src=foo onerror=alert(document.cookie)></p>';
        $expectedOutput = '<p>Some text <img src="foo" /></p>';

        $actualOutput = $this->faqHelper->cleanUpContent($content);

        $this->assertEquals($expectedOutput, $actualOutput);
    }

    public function testCleanUpContentStripsTextareaBreakoutEventHandler(): void
    {
        // Regression test for the stored XSS via the frontend FAQ submission API.
        // A guest-submitted answer that decodes to a </textarea> breakout followed
        // by an event-handler payload must have its script-execution vector removed,
        // otherwise it runs when an admin opens the FAQ editor (faq.editor.twig).
        // The remaining inert markup is additionally rendered escaped at the sink.
        $content = '</textarea><img src=x onerror=alert(document.domain)><textarea>';

        $actualOutput = $this->faqHelper->cleanUpContent($content);

        $this->assertStringNotContainsString('onerror', $actualOutput);
        $this->assertStringNotContainsString('alert(', $actualOutput);
    }

    public function testCleanUpContentAcceptsAllowedHostEntriesWithPortSuffix(): void
    {
        $this->configuration->set('records.allowedMediaHosts', 'cdn.example:8080,[2001:db8::1]:8443');
        $content =
            '<p><img src="https://cdn.example:8080/a.png" />'
            . '<img src="https://[2001:db8::1]:8443/b.png" />'
            . '<img src="https://other.example/c.png" /></p>';

        $actualOutput = $this->faqHelper->cleanUpContent($content);

        $this->assertStringContainsString('src="https://cdn.example:8080/a.png"', $actualOutput);
        $this->assertStringContainsString('src="https://[2001:db8::1]:8443/b.png"', $actualOutput);
        $this->assertStringNotContainsString('other.example', $actualOutput);
    }

    public function testCleanUpContentWithUmlauts(): void
    {
        $content = '<p>Hellö, wörld!</p>';
        $expectedOutput = '<p>Hellö, wörld!</p>';

        $actualOutput = $this->faqHelper->cleanUpContent($content);

        $this->assertEquals($expectedOutput, $actualOutput);
    }

    public function testCleanUpContentWithLegacyDoctypeDoesNotThrow(): void
    {
        $content = '<p>Before</p><!DOCTYPE html><script>alert(1)</script><p>After</p>';

        $actualOutput = $this->faqHelper->cleanUpContent($content);

        $this->assertStringContainsString('<p>Before</p>', $actualOutput);
        $this->assertStringContainsString('<p>After</p>', $actualOutput);
        $this->assertStringNotContainsString('<!DOCTYPE', $actualOutput);
        $this->assertStringNotContainsString('<script', $actualOutput);
    }

    public function testCleanUpContentWithProcessingInstructionDoesNotThrow(): void
    {
        $content = '<p>Before</p><?xml version="1.0"?><p>After <? echo "foo"; ?></p>';

        // Mimics the production error handler, which converts warnings into exceptions
        set_error_handler(static function (int $level, string $message): bool {
            throw new \ErrorException($message, 0, $level);
        }, E_WARNING);
        try {
            $actualOutput = $this->faqHelper->cleanUpContent($content);
        } finally {
            restore_error_handler();
        }

        $this->assertStringContainsString('<p>Before</p>', $actualOutput);
        $this->assertStringContainsString('After', $actualOutput);
    }

    public function testCleanUpContentWithYoutubeContent(): void
    {
        $content = <<<'HTML'
            <iframe 
              title="YouTube video player" 
              src="https://www.youtube.com/embed/WaFetxHpCbE" 
              width="560" 
              height="315" 
              frameborder="0" 
              allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" 
              allowfullscreen="allowfullscreen"></iframe>
            HTML;

        $actualOutput = $this->faqHelper->cleanUpContent($content);

        $this->assertStringContainsString('YouTube video player', $actualOutput);
        $this->assertStringNotContainsString('frameborder', $actualOutput);
    }

    public function testCleanUpContentRemovesIframesWithDataUrlSource(): void
    {
        $content =
            '<p>Before</p>'
            . '<iframe src="data:text/html,<script>alert(document.domain)</script>"></iframe>'
            . '<iframe src="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg=="></iframe>'
            . '<p>After</p>';

        $actualOutput = $this->faqHelper->cleanUpContent($content);

        $this->assertStringNotContainsString('data:', $actualOutput);
        $this->assertStringNotContainsString('<iframe', $actualOutput);
        $this->assertStringNotContainsString('script', $actualOutput);
        $this->assertSame('<p>Before</p><p>After</p>', $actualOutput);
    }

    public function testCleanUpEmptyIframes(): void
    {
        $content = '<iframe></iframe>';
        $expectedOutput = '';

        $actualOutput = $this->faqHelper->cleanUpContent($content);

        $this->assertEquals($expectedOutput, $actualOutput);
    }

    public function testCleanUpContentWithOverflow(): void
    {
        $content = '<p style="position: relative; overflow: auto;">Foobar!</p>';
        $expectedOutput = '<p style="position: relative; ">Foobar!</p>';

        $actualOutput = $this->faqHelper->cleanUpContent($content);

        $this->assertEquals($expectedOutput, $actualOutput);
    }

    public function testCleanUpContentWithDifferentImageSource(): void
    {
        $content = '<img src="https://example.com/image.jpg" alt="Example Image">';
        $expectedOutput = '<img src="https://example.com/image.jpg" alt="Example Image" />';

        $actualOutput = $this->faqHelper->cleanUpContent($content);
        $this->assertEquals($expectedOutput, $actualOutput);

        $content = '<img src="https://www.phpmyfaq.de/images/1725540590Erro%20403%20MD-e.png" alt="Example Image" />';
        $expectedOutput = '<img src="https://www.phpmyfaq.de/images/1725540590Erro%20403%20MD-e.png" alt="Example Image" />';

        $actualOutput = $this->faqHelper->cleanUpContent($content);
        $this->assertEquals($expectedOutput, $actualOutput);
    }

    public function testExternalLinks(): void
    {
        $content = '<a rel="nofollow" target="_blank" href="https://www.phpmyfaq.de">phpMyFAQ</a>';
        $expectedOutput = '<a rel="nofollow" target="_blank" href="https://www.phpmyfaq.de">phpMyFAQ</a>';

        $actualOutput = $this->faqHelper->cleanUpContent($content);

        $this->assertEquals($expectedOutput, $actualOutput);
    }

    /**
     * @throws CommonMarkException
     */
    public function testRenderAnswerPreviewWithMarkdown(): void
    {
        $answer = '# Hello, World!';
        $wordCount = 2;

        $result = $this->faqHelper->renderAnswerPreview($answer, $wordCount);

        $this->assertEquals('Hello, World!', trim($result));
    }

    /**
     * @throws CommonMarkException
     */
    public function testRenderAnswerPreviewWithoutMarkdown(): void
    {
        $this->configuration->set('main.enableMarkdownEditor', false);
        $answer = '<p>Hello, <strong>World!</strong></p>';
        $wordCount = 2;

        $result = $this->faqHelper->renderAnswerPreview($answer, $wordCount);

        $this->assertEquals('Hello, World!', trim($result));
    }

    /**
     * @throws CommonMarkException
     */
    public function testRenderAnswerPreviewWithLineBreaksInAnswer(): void
    {
        $this->configuration->set('main.enableMarkdownEditor', false);
        $answer = "<ul>\n<li>Download</li>\n<li>Unpack</li>\n<li>Configure</li>\n" .
            "<li>Install</li>\n<li>Verify</li>\n</ul>";
        $wordCount = 3;

        $result = $this->faqHelper->renderAnswerPreview($answer, $wordCount);

        $this->assertEquals('Download Unpack Configure', trim($result));
    }

    /**
     * @throws CommonMarkException
     */
    public function testRenderAnswerConvertsMarkdownWhenTheMarkdownEditorIsOn(): void
    {
        $result = $this->faqHelper->renderAnswer('**x** <script>alert(1)</script> [a](javascript:alert(1))');

        $this->assertStringContainsString('<strong>x</strong>', $result);
        $this->assertStringNotContainsString('<script>', $result);
        $this->assertStringNotContainsString('javascript:', $result);
    }

    /**
     * @throws CommonMarkException
     */
    public function testRenderAnswerKeepsTheAnswerWhenTheMarkdownEditorIsOff(): void
    {
        $this->configuration->set('main.enableMarkdownEditor', false);

        $this->assertSame('<p>**x**</p>', $this->faqHelper->renderAnswer('<p>**x**</p>'));
    }

    public function testConvertOldInternalLinks(): void
    {
        // Test questions for slug generation
        $question1 = 'How can I create an account?';
        $question2 = 'Software installation guide';

        // Test case 1: URL with "artikel" and without language parameter
        $content1 = 'See <a href="http://localhost/index.php?action=artikel&cat=42&id=123">this link</a>';
        $expected1 = 'See <a href="https://localhost:443/content/42/123/en/how-can-i-create-an-account.html">this link</a>';

        // Test case 2: URL with "artikel" and with language parameter
        $content2 = '<p>See <a href="http://localhost/index.php?action=artikel&cat=10&id=99&artlang=en">this link</a></p>';
        $expected2 = '<p>See <a href="https://localhost:443/content/10/99/en/how-can-i-create-an-account.html">this link</a></p>';

        // Test case 3: URL with "faq" instead of "artikel"
        $content3 = 'More information: <a href="http://localhost/index.php?action=faq&cat=7&id=42">Click here</a>';
        $expected3 = 'More information: <a href="https://localhost:443/content/7/42/en/how-can-i-create-an-account.html">Click here</a>';

        // Test case 4: URL with "faq" and language parameter
        $content4 = 'FAQ: <a href="http://localhost/index.php?action=faq&cat=5&id=12&artlang=fr">In French</a>';
        $expected4 = 'FAQ: <a href="https://localhost:443/content/5/12/fr/how-can-i-create-an-account.html">In French</a>';

        // Test case 5: No change if pattern doesn't match
        $content5 = '<a href="https://example.org/index.php?action=search&q=test">Search</a>';
        $expected5 = '<a href="https://example.org/index.php?action=search&q=test">Search</a>';

        // Test case 6: Multiple links in one text
        $content6 =
            'Here are two links: '
            . '<a href="http://localhost/index.php?action=artikel&cat=1&id=42">Link 1</a> and '
            . '<a href="http://localhost/index.php?action=faq&cat=2&id=43&artlang=en">Link 2</a>';
        $expected6 =
            'Here are two links: '
            . '<a href="https://localhost:443/content/1/42/en/how-can-i-create-an-account.html">Link 1</a> and '
            . '<a href="https://localhost:443/content/2/43/en/how-can-i-create-an-account.html">Link 2</a>';

        // Test case 7: Test with special characters in question
        $question3 = 'How to install PHP 8.1? (Quick & Easy)';
        $content7 = '<a href="http://localhost/index.php?action=artikel&cat=3&id=55">PHP Installation</a>';
        $expected7 = '<a href="https://localhost:443/content/3/55/en/how-to-install-php-81-quick-&-easy.html">PHP Installation</a>';

        // Run tests
        $this->assertEquals($expected1, $this->faqHelper->convertOldInternalLinks($question1, $content1));
        $this->assertEquals($expected2, $this->faqHelper->convertOldInternalLinks($question1, $content2));
        $this->assertEquals($expected3, $this->faqHelper->convertOldInternalLinks($question1, $content3));
        $this->assertEquals($expected4, $this->faqHelper->convertOldInternalLinks($question1, $content4));
        $this->assertEquals($expected5, $this->faqHelper->convertOldInternalLinks($question1, $content5));
        $this->assertEquals($expected6, $this->faqHelper->convertOldInternalLinks($question1, $content6));
        $this->assertEquals($expected7, $this->faqHelper->convertOldInternalLinks($question3, $content7));

        // Test with different question text
        $this->assertEquals('See <a href="https://localhost:443/content/42/123/en/software-installation-guide.html">this link</a>', $this->faqHelper->convertOldInternalLinks(
            $question2,
            $content1,
        ));
    }

    /**
     * Legacy URLs as produced by the HTML sanitizer (`=` encoded as &#61;, `&` encoded as &amp;)
     * must still be converted, without decoding the surrounding answer body.
     */
    public function testConvertOldInternalLinksWithEntityEncodedUrls(): void
    {
        $question = 'How can I create an account?';

        $content = 'See <a href="http://localhost/index.php?action&#61;faq&amp;cat&#61;7&amp;id&#61;42">this link</a>';
        $expected = 'See <a href="https://localhost:443/content/7/42/en/how-can-i-create-an-account.html">this link</a>';

        $this->assertEquals($expected, $this->faqHelper->convertOldInternalLinks($question, $content));
    }

    /**
     * convertOldInternalLinks() must not reverse the entity-encoding applied by the HTML sanitizer.
     * A neutralized payload elsewhere in the answer has to stay neutralized even when a legacy URL is
     * present to trigger the conversion code path (regression test for the stored XSS via
     * html_entity_decode()).
     */
    public function testConvertOldInternalLinksDoesNotReviveEncodedPayload(): void
    {
        $question = 'How can I create an account?';

        $content =
            '&lt;img src=x onerror=alert(document.domain)&gt; '
            . 'See also <a href="http://localhost/index.php?action&#61;faq&amp;cat&#61;1&amp;id&#61;1">link</a>';

        $result = $this->faqHelper->convertOldInternalLinks($question, $content);

        // The neutralized <img> payload must remain entity-encoded.
        $this->assertStringContainsString('&lt;img src=x onerror=alert(document.domain)&gt;', $result);
        $this->assertStringNotContainsString('<img src=x onerror=alert(document.domain)>', $result);
        // The legacy URL is still rewritten to the new format.
        $this->assertStringContainsString(
            'https://localhost:443/content/1/1/en/how-can-i-create-an-account.html',
            $result,
        );
    }

    public function testConvertOldInternalLinksLeavesLinksToOtherSitesUntouched(): void
    {
        $question = 'How can I create an account?';

        $foreignLinks = [
            '<a href="https://example.org/index.php?action=faq&cat=7&id=42&artlang=en">other phpMyFAQ</a>',
            '<a href="http://example.org/index.php?action&#61;artikel&amp;cat&#61;7&amp;id&#61;42">encoded</a>',
            '<a href="https://localhost.example.org/index.php?action=faq&cat=7&id=42">look-alike host</a>',
            '<a href="https://localhost:8443/index.php?action=faq&cat=7&id=42">other port</a>',
            '<a href="https://localhost/other/index.php?action=faq&cat=7&id=42">other base path</a>',
            '<a href="/other/index.php?action=faq&cat=7&id=42">other absolute path</a>',
            '<a href="//example.org/index.php?action=faq&cat=7&id=42">protocol-relative</a>',
        ];

        foreach ($foreignLinks as $foreignLink) {
            $this->assertSame($foreignLink, $this->faqHelper->convertOldInternalLinks($question, $foreignLink));
        }
    }

    public function testConvertOldInternalLinksConvertsLinksToThisInstallation(): void
    {
        $question = 'How can I create an account?';
        $expected = '<a href="https://localhost:443/content/7/42/en/how-can-i-create-an-account.html">link</a>';

        $ownLinks = [
            '<a href="https://localhost:443/index.php?action=faq&cat=7&id=42">link</a>',
            '<a href="http://localhost/index.php?action=faq&cat=7&id=42">link</a>',
            '<a href="HTTPS://LOCALHOST/index.php?action=faq&cat=7&id=42">link</a>',
            '<a href="index.php?action=faq&cat=7&id=42">link</a>',
            '<a href="./index.php?action=faq&cat=7&id=42">link</a>',
            '<a href="/index.php?action=faq&cat=7&id=42">link</a>',
            "<a href='index.php?action&#61;faq&amp;cat&#61;7&amp;id&#61;42'>link</a>",
        ];

        foreach ($ownLinks as $ownLink) {
            $this->assertSame(
                str_contains($ownLink, "href='") ? str_replace('"', "'", $expected) : $expected,
                $this->faqHelper->convertOldInternalLinks($question, $ownLink),
            );
        }
    }

    public function testConvertOldInternalLinksMatchesTheBasePathOfTheInstallation(): void
    {
        $language = $this->createStub(Language::class);
        $language->method('getLanguage')->willReturn('en');

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDefaultUrl')->willReturn('https://www.example.org/faq/');
        $configuration->method('getLanguage')->willReturn($language);

        $faqHelper = new FaqHelper($configuration);
        $question = 'How can I create an account?';
        $converted = 'https://www.example.org/faq/content/7/42/en/how-can-i-create-an-account.html';

        $this->assertSame($converted, $faqHelper->convertOldInternalLinks(
            $question,
            'http://www.example.org/faq/index.php?action=faq&cat=7&id=42',
        ));
        $this->assertSame('<a href="' . $converted . '">x</a>', $faqHelper->convertOldInternalLinks(
            $question,
            '<a href="/faq/index.php?action=faq&cat=7&id=42">x</a>',
        ));

        $untouched = [
            'http://www.example.org/index.php?action=faq&cat=7&id=42',
            'http://www.example.org/faq/old/index.php?action=faq&cat=7&id=42',
            '<a href="/index.php?action=faq&cat=7&id=42">x</a>',
            'Plain text index.php?action=faq&cat=7&id=42 is not a link',
        ];

        foreach ($untouched as $content) {
            $this->assertSame($content, $faqHelper->convertOldInternalLinks($question, $content));
        }
    }
}
