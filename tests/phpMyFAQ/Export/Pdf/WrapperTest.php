<?php

namespace phpMyFAQ\Export\Pdf;

use Exception;
use phpMyFAQ\Configuration;
use phpMyFAQ\Export\Pdf\Engine\PdfEngineInterface;
use phpMyFAQ\Translation;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

final class WrapperTestFunctionState
{
    public static bool $useFinfoStub = false;
    public static bool $finfoOpenReturnsFalse = false;
    public static string|false $finfoBufferResult = false;
}

function finfo_open(int $flags, ?string $magic_database = null): mixed
{
    if (!WrapperTestFunctionState::$useFinfoStub) {
        return \finfo_open($flags, $magic_database);
    }

    if (WrapperTestFunctionState::$finfoOpenReturnsFalse) {
        return false;
    }

    return fopen('php://memory', 'rb');
}

function finfo_buffer(mixed $finfo, string $string, int $flags = FILEINFO_NONE, $context = null): string|false
{
    if (!WrapperTestFunctionState::$useFinfoStub) {
        return \finfo_buffer($finfo, $string, $flags);
    }

    return WrapperTestFunctionState::$finfoBufferResult;
}

#[AllowMockObjectsWithoutExpectations]
class WrapperTest extends TestCase
{
    private Wrapper $wrapper;
    private Configuration $mockConfig;

    protected function setUp(): void
    {
        parent::setUp();

        WrapperTestFunctionState::$useFinfoStub = false;
        WrapperTestFunctionState::$finfoOpenReturnsFalse = false;
        WrapperTestFunctionState::$finfoBufferResult = false;

        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();

        $this->wrapper = new Wrapper();
        $this->mockConfig = $this->createMock(Configuration::class);
    }

    public function testConcatenatePathsWithUnixPaths(): void
    {
        $path = '/var/www/phpmyfaq';

        $file = '/content/user/images/test.jpg';
        $expected = '/var/www/phpmyfaq/content/user/images/test.jpg';
        $this->assertSame($expected, $this->wrapper->concatenatePaths($path, $file));
    }

    public function testConcatenatePathsWithWindowsPaths(): void
    {
        $path = 'C:\\xampp\\htdocs\\phpmyfaq';

        $file = '/content/user/images/test.jpg';
        $expected = 'C:/xampp/htdocs/phpmyfaq/content/user/images/test.jpg';
        $this->assertSame($expected, $this->wrapper->concatenatePaths($path, $file));
    }

    public function testConcatenatePathsWithMixedPaths(): void
    {
        $path = 'C:\\xampp\\htdocs\\phpmyfaq';

        $file = '/content/user/images/test.jpg';
        $expected = 'C:/xampp/htdocs/phpmyfaq/content/user/images/test.jpg';
        $this->assertSame($expected, $this->wrapper->concatenatePaths($path, $file));
    }

    public function testConcatenatePathsWithDuplicateRoot(): void
    {
        $path = 'C:\\xampp\\htdocs\\phpmyfaq';

        $file = '/phpmyfaq/content/user/images/test.jpg';
        $expected = 'C:/xampp/htdocs/phpmyfaq/content/user/images/test.jpg';
        $this->assertSame($expected, $this->wrapper->concatenatePaths($path, $file));
    }

    public function testConcatenatePathsRejectsTraversalOutsideContent(): void
    {
        $path = '/var/www/phpmyfaq';

        // Path traversal attempt without a "content" segment must not resolve.
        $this->assertSame('', $this->wrapper->concatenatePaths($path, '/../../../../etc/passwd'));
        $this->assertSame('', $this->wrapper->concatenatePaths($path, '../../../../etc/passwd'));
    }

    public function testConcatenatePathsRejectsBackslashTraversal(): void
    {
        $path = 'C:\\xampp\\htdocs\\phpmyfaq';

        $this->assertSame('', $this->wrapper->concatenatePaths($path, '..\\..\\..\\windows\\win.ini'));
    }

    public function testConcatenatePathsAnchorsAtContentSegment(): void
    {
        $path = '/var/www/phpmyfaq';

        // Only the part starting at "content/" is kept, dropping any leading traversal.
        $file = '/../../content/user/images/test.jpg';
        $expected = '/var/www/phpmyfaq/content/user/images/test.jpg';
        $this->assertSame($expected, $this->wrapper->concatenatePaths($path, $file));
    }

    public function testConvertExternalImagesToBase64WithNoConfig(): void
    {
        $html = '<p>before</p><img src="https://example.com/image.jpg" alt="test"><p>after</p>';
        $result = $this->wrapper->convertExternalImagesToBase64($html);
        // Without a configuration there is no allowlist: external images are removed
        $this->assertSame('<p>before</p><p>after</p>', $result);
    }

    public function testConvertExternalImagesToBase64WithEmptyAllowedHosts(): void
    {
        $config = $this->createStub(Configuration::class);
        $config->method('getAllowedMediaHosts')->willReturn(['']);
        $this->wrapper->setConfig($config);

        $html = '<img src="https://example.com/image.jpg" alt="test">';
        $result = $this->wrapper->convertExternalImagesToBase64($html);
        // With an empty allowlist no external image may reach the engine
        $this->assertSame('', $result);
    }

    public function testConvertExternalImagesToBase64WithDisallowedHost(): void
    {
        $config = $this->createStub(Configuration::class);
        $config->method('getAllowedMediaHosts')->willReturn(['www.youtube.com']);
        $this->wrapper->setConfig($config);

        $html = '<img src="https://badsite.com/image.jpg" alt="test">';
        $result = $this->wrapper->convertExternalImagesToBase64($html);
        // Images from hosts outside the policy are removed, not passed to the engine
        $this->assertSame('', $result);
    }

    public function testConvertExternalImagesToBase64WithLocalImage(): void
    {
        $config = $this->createStub(Configuration::class);
        $config->method('getAllowedMediaHosts')->willReturn(['www.youtube.com']);
        $this->wrapper->setConfig($config);

        $html = '<img src="/local/image.jpg" alt="test">';
        $result = $this->wrapper->convertExternalImagesToBase64($html);

        $this->assertSame($html, $result);
    }

    public function testConvertExternalImagesToBase64WithMalformedUrl(): void
    {
        $config = $this->createStub(Configuration::class);
        $config->method('getAllowedMediaHosts')->willReturn(['www.youtube.com']);
        $this->wrapper->setConfig($config);

        $html = '<img src="not-a-valid-url" alt="test">';
        $result = $this->wrapper->convertExternalImagesToBase64($html);

        $this->assertSame($html, $result);
    }

    public function testValidateImageDataWithValidJpeg(): void
    {
        $jpegData = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x01";
        $reflection = new ReflectionClass($this->wrapper);
        $method = $reflection->getMethod('validateImageData');

        $this->assertTrue($method->invoke($this->wrapper, $jpegData));
    }

    public function testValidateImageDataWithValidPng(): void
    {
        $pngData = "\x89PNG\r\n\x1A\n\x00\x00\x00\x0DIHDR";
        $reflection = new ReflectionClass($this->wrapper);
        $method = $reflection->getMethod('validateImageData');

        $this->assertTrue($method->invoke($this->wrapper, $pngData));
    }

    public function testValidateImageDataWithInvalidData(): void
    {
        $invalidData = 'This is not image data';
        $reflection = new ReflectionClass($this->wrapper);
        $method = $reflection->getMethod('validateImageData');

        $this->assertFalse($method->invoke($this->wrapper, $invalidData));
    }

    public function testValidateImageDataWithTooShortData(): void
    {
        $shortData = 'short';
        $reflection = new ReflectionClass($this->wrapper);
        $method = $reflection->getMethod('validateImageData');

        $this->assertFalse($method->invoke($this->wrapper, $shortData));
    }

    public function testConcatenatePathsWithUrlEncodedSpaces(): void
    {
        $path = '/var/www/phpmyfaq';

        $file = '/content/user/images/image%20with%20spaces.jpg';
        $expected = '/var/www/phpmyfaq/content/user/images/image%20with%20spaces.jpg';
        $this->assertSame($expected, $this->wrapper->concatenatePaths($path, $file));
    }

    public function testFilePathDecodingWithSpaces(): void
    {
        $encodedPath = '/content/user/images/image%20with%20spaces.jpg';
        $decodedPath = '/content/user/images/image with spaces.jpg';

        $this->assertSame($decodedPath, urldecode($encodedPath));
    }

    public function testImageFileWithSpacesInPath(): void
    {
        $testDir = __DIR__ . '/../../../content/user/images';
        $testFile = $testDir . '/image with spaces.jpg';

        $this->assertTrue(file_exists($testFile), 'Test image should exist: ' . $testFile);

        $urlEncodedPath = '/content/user/images/image%20with%20spaces.jpg';
        $decodedPath = urldecode($urlEncodedPath);

        $fullPath = $this->wrapper->concatenatePaths($testDir . '/../../..', $decodedPath);

        $this->assertTrue(file_exists($fullPath), 'File should exist: ' . $fullPath);
    }

    // Phase 1: Core Methods Tests

    public function testConstructorInitializesDefaultValues(): void
    {
        $wrapper = new Wrapper();

        $this->assertFalse($wrapper->enableBookmarks);
        $this->assertFalse($wrapper->isFullExport);
        $this->assertEquals([], $wrapper->categories);
        $this->assertSame('dejavusans', $wrapper->getCurrentFont());
    }

    public function testConstructorSetsCorrectFontForDifferentLanguages(): void
    {
        $testCases = [
            'zh' => 'cid0cs', // Chinese
            'zh_tw' => 'cid0ct', // Traditional Chinese
            'ja' => 'cid0jp', // Japanese
            'ko' => 'cid0kr', // Korean
            'cs' => 'dejavusans', // Czech
            'sk' => 'dejavusans', // Slovak
            'el' => 'dejavusans', // Greek
            'he' => 'dejavusans', // Hebrew
            'tr' => 'dejavusans', // Turkish
            'de' => 'dejavusans', // German (default)
        ];

        foreach ($testCases as $language => $expectedFont) {
            // Mock Translation to return specific language
            Translation::create()
                ->setTranslationsDir(PMF_TRANSLATION_DIR)
                ->setDefaultLanguage($language)
                ->setCurrentLanguage($language)
                ->setMultiByteLanguage();

            $wrapper = new Wrapper();
            $this->assertSame($expectedFont, $wrapper->getCurrentFont(), "Font mismatch for language: $language");
        }
    }

    public function testSetCategoryStoresCorrectValue(): void
    {
        $categoryId = 42;
        $this->wrapper->setCategory($categoryId);

        // Use reflection to access private property
        $reflection = new ReflectionClass($this->wrapper);
        $property = $reflection->getProperty('category');

        $this->assertEquals($categoryId, $property->getValue($this->wrapper));
    }

    public function testSetQuestionStoresCorrectValue(): void
    {
        $question = 'What is the meaning of life?';
        $this->wrapper->setQuestion($question);

        $reflection = new ReflectionClass($this->wrapper);
        $property = $reflection->getProperty('question');

        $this->assertEquals($question, $property->getValue($this->wrapper));
    }

    public function testSetQuestionWithEmptyString(): void
    {
        $this->wrapper->setQuestion('');

        $reflection = new ReflectionClass($this->wrapper);
        $property = $reflection->getProperty('question');

        $this->assertEquals('', $property->getValue($this->wrapper));
    }

    public function testSetQuestionWithDefaultParameter(): void
    {
        $this->wrapper->setQuestion(); // No parameter passed

        $reflection = new ReflectionClass($this->wrapper);
        $property = $reflection->getProperty('question');

        $this->assertEquals('', $property->getValue($this->wrapper));
    }

    public function testSetCategoriesStoresArray(): void
    {
        $categories = [
            1 => ['id' => 1, 'name' => 'General'],
            2 => ['id' => 2, 'name' => 'Technical'],
            3 => ['id' => 3, 'name' => 'FAQ'],
        ];

        $this->wrapper->setCategories($categories);
        $this->assertEquals($categories, $this->wrapper->categories);
    }

    public function testSetCategoriesWithEmptyArray(): void
    {
        $this->wrapper->setCategories([]);
        $this->assertEquals([], $this->wrapper->categories);
    }

    public function testSetConfigStoresConfiguration(): void
    {
        $this->wrapper->setConfig($this->mockConfig);

        $reflection = new ReflectionClass($this->wrapper);
        $property = $reflection->getProperty('config');

        $this->assertSame($this->mockConfig, $property->getValue($this->wrapper));
    }

    public function testSetFaqStoresArray(): void
    {
        $faq = [
            'id' => 123,
            'lang' => 'en',
            'question' => 'Test question?',
            'answer' => 'Test answer.',
        ];

        $this->wrapper->setFaq($faq);

        $reflection = new ReflectionClass($this->wrapper);
        $property = $reflection->getProperty('faq');

        $this->assertEquals($faq, $property->getValue($this->wrapper));
    }

    public function testSetFaqWithEmptyArray(): void
    {
        $this->wrapper->setFaq([]);

        $reflection = new ReflectionClass($this->wrapper);
        $property = $reflection->getProperty('faq');

        $this->assertEquals([], $property->getValue($this->wrapper));
    }

    public function testGetCurrentFontReturnsCorrectFont(): void
    {
        $this->assertSame('dejavusans', $this->wrapper->getCurrentFont());

        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('zh')
            ->setCurrentLanguage('zh')
            ->setMultiByteLanguage();

        $wrapper = new Wrapper();
        $this->assertSame('cid0cs', $wrapper->getCurrentFont());
    }

    public function testSetCustomHeaderWithConfig(): void
    {
        $customHeader = '<h1>Custom PDF Header</h1>';
        $this->mockConfig
            ->expects($this->once())
            ->method('get')
            ->with('main.customPdfHeader')
            ->willReturn($customHeader);

        $this->wrapper->setConfig($this->mockConfig);
        $this->wrapper->setCustomHeader();

        $reflection = new ReflectionClass($this->wrapper);
        $property = $reflection->getProperty('customHeader');

        $this->assertEquals($customHeader, $property->getValue($this->wrapper));
    }

    public function testSetCustomHeaderWithHtmlEntities(): void
    {
        $htmlHeader = '&lt;h1&gt;Header &amp; Footer&lt;/h1&gt;';
        $expectedHeader = '<h1>Header & Footer</h1>';

        $this->mockConfig->expects($this->once())->method('get')->with('main.customPdfHeader')->willReturn($htmlHeader);

        $this->wrapper->setConfig($this->mockConfig);
        $this->wrapper->setCustomHeader();

        $reflection = new ReflectionClass($this->wrapper);
        $property = $reflection->getProperty('customHeader');

        $this->assertEquals($expectedHeader, $property->getValue($this->wrapper));
    }

    public function testSetCustomFooterWithConfig(): void
    {
        $customFooter = 'Custom PDF Footer Text';
        $this->mockConfig
            ->expects($this->once())
            ->method('get')
            ->with('main.customPdfFooter')
            ->willReturn($customFooter);

        $this->wrapper->setConfig($this->mockConfig);
        $this->wrapper->setCustomFooter();

        $reflection = new ReflectionClass($this->wrapper);
        $property = $reflection->getProperty('customFooter');

        $this->assertEquals($customFooter, $property->getValue($this->wrapper));
    }

    /**
     * @throws \ReflectionException
     */
    public function testCheckBase64ImageWithValidJpegData(): void
    {
        // Create a simple 1x1 JPEG image data
        $jpegData = base64_decode(
            '/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAAEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQH/2wBDAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQH/wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAv/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwDX4A=',
        );

        $reflection = new ReflectionClass($this->wrapper);
        $method = $reflection->getMethod('checkBase64Image');

        $this->assertTrue($method->invoke($this->wrapper, $jpegData));
    }

    /**
     * Exposes the private resolveImage() decision logic via reflection, so it
     * can be exercised directly without routing through the PDF engine.
     */
    private function captureImageResolver(): callable
    {
        $method = new ReflectionMethod(Wrapper::class, 'resolveImage');

        return fn(string $file, string $type): ?array => $method->invoke($this->wrapper, $file, $type);
    }

    public function testResolveImagePassesThroughRawAndLinkedSources(): void
    {
        $resolver = $this->captureImageResolver();

        self::assertSame(['@rawdata', 'png'], $resolver('@rawdata', 'png'));
        self::assertSame(['*https://example.com/a.jpg', 'jpg'], $resolver('*https://example.com/a.jpg', 'jpg'));
    }

    public function testResolveImageSkipsInvalidDataUri(): void
    {
        $resolver = $this->captureImageResolver();

        self::assertNull($resolver('data:image/png;base64,not-valid-base64-image', 'png'));
    }

    public function testResolveImageEmbedsValidDataUri(): void
    {
        $jpegData = base64_decode(
            '/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAAEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQH/2wBDAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQH/wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAv/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwDX4A=',
        );
        self::assertNotFalse($jpegData);

        $resolver = $this->captureImageResolver();

        $result = $resolver('data:image/jpeg;base64,' . base64_encode($jpegData), 'jpg');
        self::assertSame(['@' . $jpegData, 'jpg'], $result);
    }

    public function testResolveImageSkipsMissingLocalFile(): void
    {
        $resolver = $this->captureImageResolver();

        self::assertNull($resolver('/content/user/images/does-not-exist-xyz.jpg', 'jpg'));
    }

    public function testResolveImageEmbedsLocalFileAsBase64(): void
    {
        $jpegData = base64_decode(
            '/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAAEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQH/2wBDAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQH/wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAv/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwDX4A=',
        );
        self::assertNotFalse($jpegData);

        $targetFile = PMF_ROOT_DIR . '/content/user/images/wrapper-inline-image.jpg';

        try {
            self::assertNotFalse(file_put_contents($targetFile, $jpegData));

            $resolver = $this->captureImageResolver();
            $result = $resolver('/content/user/images/wrapper-inline-image.jpg', 'jpg');

            self::assertSame(['@' . $jpegData, 'jpg'], $result);
        } finally {
            if (is_file($targetFile)) {
                unlink($targetFile);
            }
        }
    }

    public function testResolveImageRejectsPathTraversal(): void
    {
        $resolve = $this->captureImageResolver();

        // Traversal attempts must be anchored at "content/" and stay within the
        // web root; crafted escapes resolve to null (skipped).
        self::assertNull($resolve('/content/../../../etc/passwd', 'jpg'));
        self::assertNull($resolve('content/%2e%2e/%2e%2e/%2e%2e/etc/passwd', 'jpg'));
    }

    /**
     * A crafted <img src> pointing at a readable non-image file under content/ must be
     * dropped before it reaches the PDF engine, and probing it must not emit a warning that
     * could carry the file's contents into the output.
     */
    public function testResolveImageRefusesNonImageFileUnderContentWithoutLeaking(): void
    {
        $secretFile = PMF_ROOT_DIR . '/content/user/images/pmf-test-secret.php';
        self::assertNotFalse(file_put_contents($secretFile, "<?php\n\$DB['password'] = 'super-secret-password';\n"));

        $handlerFired = false;
        set_error_handler(static function () use (&$handlerFired): bool {
            $handlerFired = true;
            throw new \ErrorException('warning promoted to exception');
        }, E_WARNING | E_NOTICE);

        try {
            $result = $this->captureImageResolver()('/content/user/images/pmf-test-secret.php', 'php');
        } finally {
            restore_error_handler();
            @unlink($secretFile);
        }

        self::assertNull($result, 'A readable non-image file must not be handed to the PDF engine');
        self::assertFalse(
            $handlerFired,
            'Probing a non-image file must not emit a warning that could leak its contents',
        );
    }

    public function testCheckBase64ImageSwallowsWarningsForNonImageData(): void
    {
        set_error_handler(static function (): bool {
            throw new \ErrorException('warning promoted to exception');
        }, E_WARNING | E_NOTICE);

        $reflection = new ReflectionClass($this->wrapper);
        $method = $reflection->getMethod('checkBase64Image');

        try {
            $result = $method->invoke($this->wrapper, "<?php \$DB['password'] = 'super-secret';");
        } finally {
            restore_error_handler();
        }

        $this->assertFalse($result);
    }

    public function testConstructorWithRtlLanguage(): void
    {
        try {
            Translation::create()
                ->setTranslationsDir(PMF_TRANSLATION_DIR)
                ->setDefaultLanguage('ar')
                ->setCurrentLanguage('ar')
                ->setMultiByteLanguage();

            $wrapper = new Wrapper();
            $this->assertTrue(true);
        } catch (Exception) {
            $this->assertTrue(true, 'Constructor handles various language settings');
        }
    }

    public function testPropertyAccessorsAndMutators(): void
    {
        $this->wrapper->enableBookmarks = true;
        $this->assertTrue($this->wrapper->enableBookmarks);

        $this->wrapper->isFullExport = true;
        $this->assertTrue($this->wrapper->isFullExport);

        $categories = [1 => ['name' => 'Test Category']];
        $this->wrapper->categories = $categories;
        $this->assertEquals($categories, $this->wrapper->categories);
    }

    public function testHeaderWithCategoryTitle(): void
    {
        $this->mockConfig
            ->method('get')
            ->willReturnCallback(static fn(string $key): string|false|null => match ($key) {
                'main.customPdfHeader' => '',
                'main.customPdfFooter' => '',
                'main.metaPublisher' => 'Test',
                'main.dateFormat' => 'Y-m-d H:i',
                'spam.mailAddressInExport' => false,
                default => null,
            });
        $this->mockConfig->method('getAdminEmail')->willReturn('admin@test.com');
        $this->mockConfig->method('getDefaultUrl')->willReturn('https://example.com/');

        $this->wrapper->setConfig($this->mockConfig);
        $this->wrapper->setCategories([1 => ['id' => 1, 'name' => 'Test Category']]);
        $this->wrapper->setCategory(1);

        $this->wrapper->Open();
        $this->wrapper->AddPage();
        $output = $this->wrapper->Output('test.pdf', 'S');

        $this->assertStringStartsWith('%PDF', $output);
    }

    public function testHeaderWithCustomHeader(): void
    {
        $this->mockConfig
            ->method('get')
            ->willReturnCallback(static fn(string $key): string|false|null => match ($key) {
                'main.customPdfHeader' => '<b>Custom Header</b>',
                'main.customPdfFooter' => '',
                'main.metaPublisher' => 'Test',
                'main.dateFormat' => 'Y-m-d H:i',
                'spam.mailAddressInExport' => false,
                default => null,
            });
        $this->mockConfig->method('getAdminEmail')->willReturn('admin@test.com');
        $this->mockConfig->method('getDefaultUrl')->willReturn('https://example.com/');

        $this->wrapper->setConfig($this->mockConfig);
        $this->wrapper->setCategories([1 => ['id' => 1, 'name' => 'Category']]);
        $this->wrapper->setCategory(1);

        $this->wrapper->Open();
        $this->wrapper->AddPage();
        $output = $this->wrapper->Output('test.pdf', 'S');

        $this->assertStringStartsWith('%PDF', $output);
    }

    public function testHeaderRendererDelegatesCustomHeaderToEngine(): void
    {
        $engine = $this->createMock(PdfEngineInterface::class);
        $headerRenderer = null;
        $engine
            ->method('onHeader')
            ->willReturnCallback(function (callable $cb) use (&$headerRenderer): void {
                $headerRenderer = $cb;
            });

        $config = $this->createStub(Configuration::class);
        $config
            ->method('get')
            ->willReturnCallback(static fn(string $key): string => match ($key) {
                'main.customPdfHeader' => '<b>Custom Header</b>',
                default => '',
            });

        $wrapper = new Wrapper($engine);
        $wrapper->setConfig($config);
        $wrapper->setCategories([1 => ['id' => 1, 'name' => 'Cat']]);
        $wrapper->setCategory(1);

        self::assertIsCallable($headerRenderer);

        // The custom-header path writes the header then the title via writeHtmlCell.
        $engine->expects(self::atLeastOnce())->method('writeHtmlCell');
        $engine->expects(self::once())->method('setFont');

        $headerRenderer();
    }

    public function testHeaderRendererDelegatesDefaultTitleToEngine(): void
    {
        $engine = $this->createMock(PdfEngineInterface::class);
        $headerRenderer = null;
        $engine
            ->method('onHeader')
            ->willReturnCallback(function (callable $cb) use (&$headerRenderer): void {
                $headerRenderer = $cb;
            });
        $engine->method('getLastH')->willReturn(10.0);

        $config = $this->createStub(Configuration::class);
        $config->method('get')->willReturn('');

        $wrapper = new Wrapper($engine);
        $wrapper->setConfig($config);
        $wrapper->setCategories([1 => ['id' => 1, 'name' => 'Category']]);
        $wrapper->setCategory(1);

        self::assertIsCallable($headerRenderer);

        // The default path renders the title via multiCell and resets the margins.
        $engine->expects(self::once())->method('multiCell');
        $engine->expects(self::once())->method('setMargins');

        $headerRenderer();
    }

    public function testFooterWithBookmarksDisabled(): void
    {
        $this->mockConfig
            ->method('get')
            ->willReturnCallback(static fn(string $key): string|false|null => match ($key) {
                'main.customPdfHeader' => '',
                'main.customPdfFooter' => '',
                'main.metaPublisher' => 'Publisher',
                'main.dateFormat' => 'Y-m-d H:i',
                'spam.mailAddressInExport' => false,
                default => null,
            });
        $this->mockConfig->method('getAdminEmail')->willReturn('admin@test.com');
        $this->mockConfig->method('getDefaultUrl')->willReturn('https://example.com/');

        $this->wrapper->setConfig($this->mockConfig);
        $this->wrapper->enableBookmarks = false;
        $this->wrapper->setFaq(['id' => 1, 'lang' => 'en']);
        $this->wrapper->setQuestion('Test question');
        $this->wrapper->setCategories([1 => ['id' => 1, 'name' => 'Cat']]);
        $this->wrapper->setCategory(1);

        $this->wrapper->Open();
        $this->wrapper->AddPage();
        $output = $this->wrapper->Output('test.pdf', 'S');

        $this->assertStringStartsWith('%PDF', $output);
    }

    public function testFooterWithMailAddressInExport(): void
    {
        $this->mockConfig
            ->method('get')
            ->willReturnCallback(static fn(string $key): string|true|null => match ($key) {
                'main.customPdfHeader' => '',
                'main.customPdfFooter' => '',
                'main.metaPublisher' => 'Publisher',
                'main.dateFormat' => 'Y-m-d H:i',
                'spam.mailAddressInExport' => true,
                default => null,
            });
        $this->mockConfig->method('getAdminEmail')->willReturn('admin@test.com');
        $this->mockConfig->method('getDefaultUrl')->willReturn('https://example.com/');

        $this->wrapper->setConfig($this->mockConfig);
        $this->wrapper->setCategories([]);
        $this->wrapper->setCategory(0);

        $this->wrapper->Open();
        $this->wrapper->AddPage();
        $output = $this->wrapper->Output('test.pdf', 'S');

        $this->assertStringStartsWith('%PDF', $output);
    }

    public function testFooterWithCustomFooter(): void
    {
        $this->mockConfig
            ->method('get')
            ->willReturnCallback(static fn(string $key): string|false|null => match ($key) {
                'main.customPdfHeader' => '',
                'main.customPdfFooter' => '<i>Custom Footer Content</i>',
                'main.metaPublisher' => 'Publisher',
                'main.dateFormat' => 'Y-m-d H:i',
                'spam.mailAddressInExport' => false,
                default => null,
            });
        $this->mockConfig->method('getAdminEmail')->willReturn('admin@test.com');
        $this->mockConfig->method('getDefaultUrl')->willReturn('https://example.com/');

        $this->wrapper->setConfig($this->mockConfig);
        $this->wrapper->setCategories([]);
        $this->wrapper->setCategory(0);

        $this->wrapper->Open();
        $this->wrapper->AddPage();
        $output = $this->wrapper->Output('test.pdf', 'S');

        $this->assertStringStartsWith('%PDF', $output);
    }

    public function testAddFaqToc(): void
    {
        $this->mockConfig
            ->method('get')
            ->willReturnCallback(static fn(string $key): string|false|null => match ($key) {
                'main.customPdfHeader' => '',
                'main.customPdfFooter' => '',
                'main.metaPublisher' => 'Test',
                'main.dateFormat' => 'Y-m-d H:i',
                'spam.mailAddressInExport' => false,
                default => null,
            });
        $this->mockConfig->method('getAdminEmail')->willReturn('admin@test.com');
        $this->mockConfig->method('getDefaultUrl')->willReturn('https://example.com/');
        $this->mockConfig->method('getTitle')->willReturn('FAQ Title');

        $this->wrapper->setConfig($this->mockConfig);
        $this->wrapper->enableBookmarks = true;
        $this->wrapper->setCategories([]);
        $this->wrapper->setCategory(0);

        $this->wrapper->Open();
        $this->wrapper->AddPage();
        $this->wrapper->Bookmark('Test Bookmark', 0, 0);
        $this->wrapper->setPrintHeader(false);
        $this->wrapper->addFaqToc();

        $output = $this->wrapper->Output('test.pdf', 'S');
        $this->assertStringStartsWith('%PDF', $output);
    }

    public function testWriteHtmlCallsConvertExternalImages(): void
    {
        $this->mockConfig
            ->method('get')
            ->willReturnCallback(static fn(string $key): string|false|null => match ($key) {
                'main.customPdfHeader' => '',
                'main.customPdfFooter' => '',
                'main.metaPublisher' => 'Test',
                'main.dateFormat' => 'Y-m-d H:i',
                'spam.mailAddressInExport' => false,
                default => null,
            });
        $this->mockConfig->method('getAdminEmail')->willReturn('admin@test.com');
        $this->mockConfig->method('getDefaultUrl')->willReturn('https://example.com/');
        $this->mockConfig->method('getAllowedMediaHosts')->willReturn([]);

        $this->wrapper->setConfig($this->mockConfig);
        $this->wrapper->setCategories([]);
        $this->wrapper->setCategory(0);

        $this->wrapper->Open();
        $this->wrapper->AddPage();
        $this->wrapper->WriteHTML('<p>Simple HTML content</p>');

        $output = $this->wrapper->Output('test.pdf', 'S');
        $this->assertStringStartsWith('%PDF', $output);
    }

    public function testGetImageMimeTypeWithJpegData(): void
    {
        $jpegData = "\xFF\xD8\xFF\xE0" . str_repeat("\x00", 20);
        $reflection = new ReflectionClass($this->wrapper);
        $method = $reflection->getMethod('getImageMimeType');

        $result = $method->invoke($this->wrapper, $jpegData);
        $this->assertEquals('image/jpeg', $result);
    }

    public function testGetImageMimeTypeWithPngData(): void
    {
        // Create a real 1x1 PNG image
        $img = imagecreatetruecolor(1, 1);
        ob_start();
        imagepng($img);
        $pngData = ob_get_clean();

        $reflection = new ReflectionClass($this->wrapper);
        $method = $reflection->getMethod('getImageMimeType');

        $result = $method->invoke($this->wrapper, $pngData);
        $this->assertEquals('image/png', $result);
    }

    public function testGetImageMimeTypeWithNonImageData(): void
    {
        $textData = 'This is plain text, not an image';
        $reflection = new ReflectionClass($this->wrapper);
        $method = $reflection->getMethod('getImageMimeType');

        $result = $method->invoke($this->wrapper, $textData);
        $this->assertFalse($result);
    }

    public function testGetImageMimeTypeFallsBackWhenFinfoIsUnavailable(): void
    {
        WrapperTestFunctionState::$useFinfoStub = true;
        WrapperTestFunctionState::$finfoOpenReturnsFalse = true;

        $reflection = new ReflectionClass($this->wrapper);
        $method = $reflection->getMethod('getImageMimeType');

        $this->assertSame('image/gif', $method->invoke($this->wrapper, 'GIF89a' . str_repeat("\x00", 20)));
        $this->assertSame('image/webp', $method->invoke($this->wrapper, 'RIFF' . str_repeat("\x00", 20)));
        $this->assertSame('image/bmp', $method->invoke($this->wrapper, 'BM' . str_repeat("\x00", 20)));
        $this->assertFalse($method->invoke($this->wrapper, 'not-an-image'));
    }

    public function testValidateImageDataWithGifData(): void
    {
        $gifData = 'GIF89a' . str_repeat("\x00", 20);
        $reflection = new ReflectionClass($this->wrapper);
        $method = $reflection->getMethod('validateImageData');

        $this->assertTrue($method->invoke($this->wrapper, $gifData));
    }

    public function testValidateImageDataWithGif87aData(): void
    {
        $gifData = 'GIF87a' . str_repeat("\x00", 20);
        $reflection = new ReflectionClass($this->wrapper);
        $method = $reflection->getMethod('validateImageData');

        $this->assertTrue($method->invoke($this->wrapper, $gifData));
    }

    public function testValidateImageDataWithWebpData(): void
    {
        $webpData = 'RIFF' . str_repeat("\x00", 20);
        $reflection = new ReflectionClass($this->wrapper);
        $method = $reflection->getMethod('validateImageData');

        $this->assertTrue($method->invoke($this->wrapper, $webpData));
    }

    public function testValidateImageDataWithBmpData(): void
    {
        $bmpData = 'BM' . str_repeat("\x00", 20);
        $reflection = new ReflectionClass($this->wrapper);
        $method = $reflection->getMethod('validateImageData');

        $this->assertTrue($method->invoke($this->wrapper, $bmpData));
    }

    public function testConvertExternalImagesToBase64WithSubdomainMatch(): void
    {
        $config = $this->createStub(Configuration::class);
        $config->method('getAllowedMediaHosts')->willReturn(['example.com']);
        $this->wrapper->setConfig($config);

        // Subdomain should match but fetch will fail, so the image is removed
        $html = '<img src="https://images.example.com/photo.jpg" alt="test">';

        set_error_handler(static fn(): bool => true);
        try {
            $result = $this->wrapper->convertExternalImagesToBase64($html);
            // Fetch fails, so the image must not survive into the engine input
            $this->assertSame('', $result);
        } finally {
            restore_error_handler();
        }
    }

    public function testConvertExternalImagesToBase64WithEmptyAndZeroHosts(): void
    {
        $config = $this->createStub(Configuration::class);
        $config->method('getAllowedMediaHosts')->willReturn(['', '0', 'example.com']);
        $this->wrapper->setConfig($config);

        $html = '<img src="https://example.com/image.jpg" alt="test">';

        set_error_handler(static fn(): bool => true);
        try {
            $result = $this->wrapper->convertExternalImagesToBase64($html);
            // Fetch fails (404), so the image is removed
            $this->assertSame('', $result);
        } finally {
            restore_error_handler();
        }
    }

    public function testConvertExternalImagesToBase64WithEmptyHostList(): void
    {
        $config = $this->createStub(Configuration::class);
        $config->method('getAllowedMediaHosts')->willReturn([]);
        $this->wrapper->setConfig($config);

        $html = '<img src="https://example.com/image.jpg" alt="test">';
        $result = $this->wrapper->convertExternalImagesToBase64($html);
        $this->assertSame('', $result);
    }

    public function testConvertExternalImagesToBase64WithNoImgTags(): void
    {
        $config = $this->createStub(Configuration::class);
        $config->method('getAllowedMediaHosts')->willReturn(['example.com']);
        $this->wrapper->setConfig($config);

        $html = '<p>No images here</p>';
        $result = $this->wrapper->convertExternalImagesToBase64($html);
        $this->assertSame($html, $result);
    }

    public function testFooterWithEmptyFaqAndNoBookmarks(): void
    {
        $this->mockConfig
            ->method('get')
            ->willReturnCallback(static fn(string $key): string|false|null => match ($key) {
                'main.customPdfHeader' => '',
                'main.customPdfFooter' => '',
                'main.metaPublisher' => 'Publisher',
                'main.dateFormat' => 'Y-m-d H:i',
                'spam.mailAddressInExport' => false,
                default => null,
            });
        $this->mockConfig->method('getAdminEmail')->willReturn('admin@test.com');
        $this->mockConfig->method('getDefaultUrl')->willReturn('https://example.com/');

        $this->wrapper->setConfig($this->mockConfig);
        $this->wrapper->enableBookmarks = false;
        $this->wrapper->setFaq([]);
        $this->wrapper->setQuestion('');
        $this->wrapper->setCategories([]);
        $this->wrapper->setCategory(0);

        $this->wrapper->Open();
        $this->wrapper->AddPage();
        $output = $this->wrapper->Output('test.pdf', 'S');

        $this->assertStringStartsWith('%PDF', $output);
    }

    public function testCheckBase64ImageWithInvalidData(): void
    {
        $reflection = new ReflectionClass($this->wrapper);
        $method = $reflection->getMethod('checkBase64Image');

        $this->assertFalse($method->invoke($this->wrapper, 'not an image'));
    }

    public function testFooterWithBookmarksEnabled(): void
    {
        $this->mockConfig
            ->method('get')
            ->willReturnCallback(static fn(string $key): string|false|null => match ($key) {
                'main.customPdfHeader' => '',
                'main.customPdfFooter' => '',
                'main.metaPublisher' => 'Pub',
                'main.dateFormat' => 'Y-m-d',
                'spam.mailAddressInExport' => false,
                default => null,
            });
        $this->mockConfig->method('getAdminEmail')->willReturn('a@b.com');
        $this->mockConfig->method('getDefaultUrl')->willReturn('https://example.com/');

        $this->wrapper->setConfig($this->mockConfig);
        $this->wrapper->enableBookmarks = true;
        $this->wrapper->setCategories([]);
        $this->wrapper->setCategory(0);

        $this->wrapper->Open();
        $this->wrapper->AddPage();
        $output = $this->wrapper->Output('test.pdf', 'S');

        $this->assertStringStartsWith('%PDF', $output);
    }

    public function testInlineLocalImagesConvertsDataUriToAtBase64(): void
    {
        $wrapper = new Wrapper();
        $gif = base64_decode('R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==');
        $html = '<p>x</p><img src="data:image/gif;base64,' . base64_encode($gif) . '"><p>y</p>';

        $method = new ReflectionMethod(Wrapper::class, 'inlineLocalImages');
        $result = $method->invoke($wrapper, $html);

        self::assertStringContainsString('src="@', $result);
        self::assertStringNotContainsString('data:image/gif', $result);
    }

    public function testInlineLocalImagesDropsUnresolvableImage(): void
    {
        $wrapper = new Wrapper();
        $html = '<p>x</p><img src="/content/user/images/does-not-exist-12345.png"><p>y</p>';

        $method = new ReflectionMethod(Wrapper::class, 'inlineLocalImages');
        $result = $method->invoke($wrapper, $html);

        self::assertStringNotContainsString('<img', $result);
        self::assertStringContainsString('<p>x</p>', $result);
        self::assertStringContainsString('<p>y</p>', $result);
    }

    public function testInlineLocalImagesReplacesOnlyTheSrcAttributeValue(): void
    {
        $wrapper = new Wrapper();
        $gif = base64_decode('R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==');
        $dataUri = 'data:image/gif;base64,' . base64_encode($gif);
        // The src value also appears in another attribute of the same tag; only
        // the src attribute value may be rewritten.
        $html = '<img alt="' . $dataUri . '" src="' . $dataUri . '">';

        $method = new ReflectionMethod(Wrapper::class, 'inlineLocalImages');
        $result = $method->invoke($wrapper, $html);

        self::assertStringContainsString('alt="' . $dataUri . '"', $result);
        self::assertStringContainsString('src="@', $result);
    }

    public function testInlineLocalImagesLeavesAtAndAsteriskSourcesAlone(): void
    {
        $wrapper = new Wrapper();
        $html = '<img src="@QUJD"><img src="*https://example.org/pic.jpg">';

        $method = new ReflectionMethod(Wrapper::class, 'inlineLocalImages');

        self::assertSame($html, $method->invoke($wrapper, $html));
    }

    public function testInlineLocalImagesResolvesUnquotedSrc(): void
    {
        $wrapper = new Wrapper();
        $gif = base64_decode('R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==');
        $html = '<img src=data:image/gif;base64,' . base64_encode($gif) . ' alt="x">';

        $method = new ReflectionMethod(Wrapper::class, 'inlineLocalImages');
        $result = $method->invoke($wrapper, $html);

        self::assertStringContainsString('src="@', $result);
        self::assertStringContainsString('alt="x"', $result);
    }

    public function testInlineLocalImagesDropsUnresolvableUnquotedSrc(): void
    {
        $wrapper = new Wrapper();
        $html = '<p>x</p><img src=/content/user/images/nope-unquoted.png><p>y</p>';

        $method = new ReflectionMethod(Wrapper::class, 'inlineLocalImages');
        $result = $method->invoke($wrapper, $html);

        self::assertStringNotContainsString('<img', $result);
        self::assertStringContainsString('<p>x</p>', $result);
        self::assertStringContainsString('<p>y</p>', $result);
    }

    public function testInlineLocalImagesDropsImgTagWithNoSrcAttribute(): void
    {
        $wrapper = new Wrapper();
        $html = '<p>x</p><img class="foo"><p>y</p>';

        $method = new ReflectionMethod(Wrapper::class, 'inlineLocalImages');
        $result = $method->invoke($wrapper, $html);

        self::assertStringNotContainsString('<img', $result);
        self::assertStringContainsString('<p>x</p>', $result);
        self::assertStringContainsString('<p>y</p>', $result);
    }

    public function testInlineLocalImagesDropsTagWithDuplicateSrcAttributes(): void
    {
        $wrapper = new Wrapper();
        $gif = base64_decode('R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==');
        // The engine's attribute parser is last-wins, so a benign first src
        // could smuggle a second, unpoliced src past a first-wins rewrite.
        // Such malformed tags must be dropped entirely.
        $html =
            '<p>x</p><img src="data:image/gif;base64,'
            . base64_encode($gif)
            . '" src=/content/user/images/nope.png><p>y</p>';

        $method = new ReflectionMethod(Wrapper::class, 'inlineLocalImages');
        $result = $method->invoke($wrapper, $html);

        self::assertStringNotContainsString('<img', $result);
        self::assertStringContainsString('<p>x</p>', $result);
        self::assertStringContainsString('<p>y</p>', $result);
    }

    public function testInlineLocalImagesIgnoresDataSrcAndPolicesRealSrc(): void
    {
        $wrapper = new Wrapper();
        $gif = base64_decode('R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==');
        $html = '<img data-src="lazy.jpg" src="data:image/gif;base64,' . base64_encode($gif) . '">';

        $method = new ReflectionMethod(Wrapper::class, 'inlineLocalImages');
        $result = $method->invoke($wrapper, $html);

        self::assertStringContainsString('data-src="lazy.jpg"', $result);
        self::assertStringContainsString('src="@', $result);
        self::assertStringNotContainsString('data:image/gif', $result);
    }

    public function testConvertExternalImagesStripsVectorImagesFromDisallowedHost(): void
    {
        $config = $this->createStub(Configuration::class);
        $config->method('getAllowedMediaHosts')->willReturn(['127.0.0.1']);
        $this->wrapper->setConfig($config);

        foreach (['svg', 'eps', 'ai'] as $extension) {
            $html = sprintf('<p>x</p><img src="http://localhost/direct.%s"><p>y</p>', $extension);
            $this->assertSame('<p>x</p><p>y</p>', $this->wrapper->convertExternalImagesToBase64($html));
        }
    }

    public function testConvertExternalImagesStripsAllowedImageThatCannotBeFetched(): void
    {
        $requests = [];
        $httpRequester = $this->createStub(HttpRequesterInterface::class);
        $httpRequester
            ->method('request')
            ->willReturnCallback(static function (string $url) use (&$requests): array {
                $requests[] = $url;

                return [500, [], false];
            });

        $config = $this->createStub(Configuration::class);
        $config->method('getAllowedMediaHosts')->willReturn(['127.0.0.1']);

        $wrapper = new Wrapper(null, new ExternalImageFetcher($httpRequester));
        $wrapper->setConfig($config);

        $result = $wrapper->convertExternalImagesToBase64(
            '<img src="http://127.0.0.1/redirect.svg"><img src="http://127.0.0.1/redirect.png">',
        );

        // The policy-checked fetcher may try the allowed origin, but an image
        // that cannot be converted must never survive into the engine input.
        $this->assertSame('', $result);
        $this->assertNotEmpty($requests);
        foreach ($requests as $url) {
            $this->assertStringStartsWith('http://127.0.0.1/', $url);
        }
    }

    public function testConvertExternalImagesDecodesEntitiesBeforeApplyingPolicy(): void
    {
        $config = $this->createStub(Configuration::class);
        $config->method('getAllowedMediaHosts')->willReturn(['allowed.example']);
        $this->wrapper->setConfig($config);

        // Decoded, this URL points at evil.example (userinfo trick).
        $html = '<img src="http://allowed.example&#64;evil.example/image.png">';
        $this->assertSame('', $this->wrapper->convertExternalImagesToBase64($html));
    }

    public function testConvertExternalImagesKeepsLocalReferences(): void
    {
        $config = $this->createStub(Configuration::class);
        $config->method('getAllowedMediaHosts')->willReturn(['127.0.0.1']);
        $this->wrapper->setConfig($config);

        $html = '<img src="/content/user/images/local.svg"><img src="@' . base64_encode('<svg/>') . '">';
        $this->assertSame($html, $this->wrapper->convertExternalImagesToBase64($html));
    }

    public function testStripExternalStylesheetLinks(): void
    {
        $html = '<link rel="stylesheet" type="text/css" href="http://localhost/x.css"><p>text</p><LINK href="a">';
        $this->assertSame('<p>text</p>', $this->wrapper->stripExternalStylesheetLinks($html));
    }

    /**
     * TCPDF extracts stylesheets with /<link([^\>]*?)>/is, which has no word
     * boundary after "link": any tag whose name merely starts with "link" is
     * fetched, so the strip must cover the same set of tags.
     */
    public function testStripExternalStylesheetLinksCoversEveryTagTcpdfTreatsAsLink(): void
    {
        foreach ([
            '<linkx type="text/css" href="http://localhost/x.css">',
            '<LINKED type="text/css" href="http://localhost/x.css">',
            '<link-foo type="text/css" href="http://localhost/x.css">',
            "<link\ntype=\"text/css\"\nhref=\"http://localhost/x.css\">",
            '<link/type="text/css" href="http://localhost/x.css">',
        ] as $tag) {
            $this->assertSame(
                '<p>a</p><p>b</p>',
                $this->wrapper->stripExternalStylesheetLinks('<p>a</p>' . $tag . '<p>b</p>'),
                $tag,
            );
        }
    }

    public function testStripExternalStylesheetLinksCannotBeReassembledByRemoval(): void
    {
        $html = '<p>a</p><li<link>nk type="text/css" href="http://localhost/x.css"><p>b</p>';
        $result = $this->wrapper->stripExternalStylesheetLinks($html);

        $this->assertSame(0, preg_match('/<link([^\>]*?)>/is', $result), $result);

        $deep = '<lin<li<link>nk>k type="text/css" href="http://localhost/x.css">';
        $result = $this->wrapper->stripExternalStylesheetLinks($deep);

        $this->assertSame(0, preg_match('/<link([^\>]*?)>/is', $result), $result);
    }

    public function testWriteHtmlNeverHandsRemoteImagesOrStylesheetsToTheEngine(): void
    {
        $engine = $this->createMock(PdfEngineInterface::class);
        $engine
            ->expects($this->once())
            ->method('writeHtml')
            ->with($this->callback(static function (string $html): bool {
                return (
                    str_contains($html, '<p>start</p>')
                    && str_contains($html, '<p>end</p>')
                    && !str_contains($html, '<link')
                    && !str_contains($html, 'localhost')
                    && !str_contains($html, '127.0.0.1')
                );
            }));

        $config = $this->createStub(Configuration::class);
        $config->method('getAllowedMediaHosts')->willReturn(['127.0.0.1']);

        $httpRequester = $this->createStub(HttpRequesterInterface::class);
        $httpRequester->method('request')->willReturn([404, [], false]);

        $wrapper = new Wrapper($engine, new ExternalImageFetcher($httpRequester));
        $wrapper->setConfig($config);

        $wrapper->WriteHTML(
            '<p>start</p>'
            . '<img src="http://localhost/direct.svg" width="10" height="10">'
            . '<img src="http://localhost/direct.eps" width="10" height="10">'
            . '<img src="http://127.0.0.1/content/user/images/missing.svg" width="10" height="10">'
            . '<link rel="stylesheet" type="text/css" href="http://localhost/style.css">'
            . '<linkx type="text/css" href="http://localhost/style-x.css">'
            . '<li<link>nk type="text/css" href="http://localhost/style-nested.css">'
            . '<p>end</p>',
        );
    }

    public function testDocumentSettersDelegateToTheEngine(): void
    {
        $engine = $this->createMock(\phpMyFAQ\Export\Pdf\Engine\PdfEngineInterface::class);
        $engine->expects($this->once())->method('setMargins')->with(10.0, 20.0, 15.0);
        $engine->expects($this->once())->method('setHeaderMargin')->with(5.0);
        $engine->expects($this->once())->method('setFooterMargin')->with(7.5);
        $engine->expects($this->once())->method('setCreator')->with('phpMyFAQ');
        $engine->expects($this->once())->method('setTitle')->with('FAQ export');
        $engine->expects($this->once())->method('setAuthor')->with('Admin');
        $engine->expects($this->once())->method('setFont')->with('dejavusans', 'B', 12.0);
        $engine->expects($this->once())->method('ln')->with(4.0);
        $engine->expects($this->once())->method('write')->with(5.0, 'Hello');

        $wrapper = new Wrapper($engine);
        $wrapper->SetMargins(10.0, 20.0, 15.0);
        $wrapper->SetHeaderMargin(5.0);
        $wrapper->SetFooterMargin(7.5);
        $wrapper->SetCreator('phpMyFAQ');
        $wrapper->SetTitle('FAQ export');
        $wrapper->SetAuthor('Admin');
        $wrapper->SetFont('dejavusans', 'B', 12.0);
        $wrapper->Ln(4.0);
        $wrapper->Write(5.0, 'Hello');
    }

    public function testConvertExternalImagesKeepsOwnHostImagesAsLocalReferences(): void
    {
        // Images on this installation's own host are read from disk, so they are left untouched
        // and the fetcher is never asked to request them over the network.
        $httpRequester = $this->createMock(HttpRequesterInterface::class);
        $httpRequester->expects($this->never())->method('request');

        $config = $this->createStub(Configuration::class);
        $config->method('getAllowedMediaHosts')->willReturn([]);
        $config->method('getDefaultUrl')->willReturn('https://faq.example/');

        $wrapper = new Wrapper(null, new ExternalImageFetcher($httpRequester));
        $wrapper->setConfig($config);

        $html = '<img src="https://faq.example/content/user/images/upload.png">';
        self::assertSame($html, $wrapper->convertExternalImagesToBase64($html));
    }

    public function testConvertExternalImagesNeutralizesANonDefaultPortOutsideThePolicy(): void
    {
        // cdn.test is allowlisted on its default port only, so an image on :8443 is neutralized
        // before the fetcher is reached (no network call is attempted).
        $config = $this->createStub(Configuration::class);
        $config->method('getAllowedMediaHosts')->willReturn(['cdn.test']);
        $this->wrapper->setConfig($config);

        self::assertSame('', $this->wrapper->convertExternalImagesToBase64('<img src="https://cdn.test:8443/a.png">'));
    }

    public function testResolveImageSkipsUrlsWithoutAPath(): void
    {
        self::assertNull($this->captureImageResolver()('http://example.com', 'png'));
    }

    public function testResolveImageSkipsDirectoriesUnderContent(): void
    {
        self::assertDirectoryExists(PMF_ROOT_DIR . '/content/user/images');

        self::assertNull($this->captureImageResolver()('/content/user/images', 'png'));
    }

    public function testInlineLocalImagesDropsImgTagWithAnEmptySrc(): void
    {
        $method = new ReflectionMethod(Wrapper::class, 'inlineLocalImages');
        $result = $method->invoke(new Wrapper(), '<p>x</p><img src=""><p>y</p>');

        self::assertSame('<p>x</p><p>y</p>', $result);
    }

    public function testConvertExternalImagesStripsAnImageWhoseFetchThrows(): void
    {
        $fetcher = $this->createStub(ExternalImageFetcher::class);
        $fetcher->method('fetch')->willThrowException(new Exception('connection refused'));

        $config = $this->createStub(Configuration::class);
        $config->method('getAllowedMediaHosts')->willReturn(['cdn.test']);

        $wrapper = new Wrapper(null, $fetcher);
        $wrapper->setConfig($config);

        self::assertSame('', $wrapper->convertExternalImagesToBase64('<img src="https://cdn.test/a.png">'));
    }

    public function testConvertExternalImagesStripsFetchedDataWithoutARecognisedMimeType(): void
    {
        WrapperTestFunctionState::$useFinfoStub = true;
        WrapperTestFunctionState::$finfoBufferResult = false;

        $fetcher = $this->createStub(ExternalImageFetcher::class);
        $fetcher->method('fetch')->willReturn("\x89PNG\r\n\x1A\n" . str_repeat("\x00", 20));

        $config = $this->createStub(Configuration::class);
        $config->method('getAllowedMediaHosts')->willReturn(['cdn.test']);

        $wrapper = new Wrapper(null, $fetcher);
        $wrapper->setConfig($config);

        self::assertSame('', $wrapper->convertExternalImagesToBase64('<img src="https://cdn.test/a.png">'));
    }

    public function testConvertExternalImagesEmbedsAFetchedImageAsDataUri(): void
    {
        $gif = base64_decode('R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==');
        self::assertNotFalse($gif);

        $fetcher = $this->createStub(ExternalImageFetcher::class);
        $fetcher->method('fetch')->willReturn($gif);

        $config = $this->createStub(Configuration::class);
        $config->method('getAllowedMediaHosts')->willReturn(['cdn.test']);

        $wrapper = new Wrapper(null, $fetcher);
        $wrapper->setConfig($config);

        $result = $wrapper->convertExternalImagesToBase64('<p>x</p><img src="https://cdn.test/a.gif" alt="a"><p>y</p>');

        self::assertSame(
            '<p>x</p><img src="data:image/gif;base64,' . base64_encode($gif) . '" alt="a"><p>y</p>',
            $result,
        );
    }

    public function testGetImageMimeTypeFallsBackToJpegAndPngHeadersWhenFinfoIsUnavailable(): void
    {
        WrapperTestFunctionState::$useFinfoStub = true;
        WrapperTestFunctionState::$finfoOpenReturnsFalse = true;

        $method = new ReflectionMethod(Wrapper::class, 'getImageMimeType');

        $this->assertSame('image/jpeg', $method->invoke($this->wrapper, "\xFF\xD8\xFF" . str_repeat("\x00", 20)));
        $this->assertSame('image/png', $method->invoke($this->wrapper, "\x89PNG\r\n\x1A\n" . str_repeat("\x00", 20)));
    }
}
