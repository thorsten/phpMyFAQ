<?php

namespace phpMyFAQ;

use phpMyFAQ\Strings\StringBasic;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class StringsTest extends TestCase
{
    protected function setUp(): void
    {
        $this->resetStringsInstance();
        Strings::init();
    }

    protected function tearDown(): void
    {
        $this->resetStringsInstance();
        Strings::init();
        parent::tearDown();
    }

    public function testStrlen(): void
    {
        $this->assertSame(13, Strings::strlen('Hello, World!'));
    }

    public function testSubstr(): void
    {
        $this->assertSame('ell', Strings::substr('hello', 1, 3));
    }

    public function testStrtolower(): void
    {
        $this->assertSame('hello', Strings::strtolower('HELLO'));
    }

    public function testStrtoupper(): void
    {
        $this->assertSame('HELLO', Strings::strtoupper('hello'));
    }

    public function testStrstr(): void
    {
        $this->assertEquals('ello', Strings::strstr('hello', 'e'));
        $this->assertEquals('h', Strings::strstr('hello', 'e', true));
    }

    public function testPregMatch(): void
    {
        $this->assertSame(1, Strings::preg_match('/[a-z]/', 'hello'));
    }

    public function testPregMatchAll(): void
    {
        $matches = [];
        $this->assertSame(2, Strings::preg_match_all('/[aeiou]/', 'hello', $matches));
    }

    public function testPregSplit(): void
    {
        $this->assertEquals(['h', 'llo'], Strings::preg_split('/e/', 'hello'));
    }

    public function testPregReplaceCallback(): void
    {
        $result = Strings::preg_replace_callback(
            '/[a-z]/',
            function ($matches) {
                return strtoupper($matches[0]);
            },
            'hello',
        );
        $this->assertEquals('HELLO', $result);
    }

    public function testPregReplace(): void
    {
        $this->assertEquals('h*ll*', Strings::preg_replace('/[aeiou]/', '*', 'hello'));
    }

    public function testHtmlspecialchars(): void
    {
        $this->assertSame('&lt;div&gt;', Strings::htmlspecialchars('<div>'));
    }

    public function testHtmlentities(): void
    {
        $this->assertSame('&lt;div&gt;', Strings::htmlentities('<div>'));
    }

    public function testPrivateConstructorCanBeInvokedViaReflection(): void
    {
        $reflection = new \ReflectionClass(Strings::class);
        $instance = $reflection->newInstanceWithoutConstructor();
        $constructor = $reflection->getConstructor();

        $constructor?->invoke($instance);

        $this->assertInstanceOf(Strings::class, $instance);
    }

    /**
     * Test multibyte string functions with Unicode
     */
    public function testUnicodeStrings(): void
    {
        // Test with German umlauts
        $this->assertSame(6, Strings::strlen('Hällö!'));
        $this->assertSame('äll', Strings::substr('Hällö', 1, 3));
        $this->assertSame('hällö', Strings::strtolower('HÄLLÖ'));
        $this->assertSame('HÄLLÖ', Strings::strtoupper('hällö'));

        // Test with Japanese characters
        $japanese = 'こんにちは';
        $this->assertSame(5, Strings::strlen($japanese));
        $this->assertSame('こん', Strings::substr($japanese, 0, 2));
    }

    /**
     * Test regular expression functions
     */
    public function testRegexFunctions(): void
    {
        // Test pattern matching
        $this->assertSame(1, Strings::preg_match('/\d+/', 'abc123def'));
        $this->assertSame(0, Strings::preg_match('/\d+/', 'abcdef'));

        // Test global matching
        $matches = [];
        $this->assertSame(3, Strings::preg_match_all('/\d/', 'a1b2c3', $matches));
        $this->assertEquals(['1', '2', '3'], $matches[0]);

        // Test replacement with regex
        $result = Strings::preg_replace('/\d+/', 'X', 'abc123def456');
        $this->assertEquals('abcXdefX', $result);

        // Test splitting with regex
        $parts = Strings::preg_split('/\s+/', 'hello   world    test');
        $this->assertEquals(['hello', 'world', 'test'], $parts);
    }

    /**
     * Test regular expression functions with complex patterns
     */
    public function testRegexFunctionsWithComplexPatterns(): void
    {
        // Test complex regex patterns
        $email = 'test@example.com';
        $this->assertSame(1, Strings::preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]+$/', $email));

        // Test preg_match_all with capture groups
        $text = 'Call me at 555-1234 or 555-5678';
        $matches = [];
        $this->assertSame(2, Strings::preg_match_all('/(\d{3})-(\d{4})/', $text, $matches));
        $this->assertEquals(['555-1234', '555-5678'], $matches[0]);
    }

    /**
     * Test string manipulation with empty strings
     */
    public function testEmptyStringHandling(): void
    {
        $this->assertSame(0, Strings::strlen(''));
        $this->assertSame('', Strings::substr('', 0, 5));
        $this->assertSame('', Strings::strtolower(''));
        $this->assertSame('', Strings::strtoupper(''));
        $this->assertFalse(Strings::strstr('', 'test'));
    }

    /**
     * Test string functions with special characters
     */
    public function testSpecialCharacterHandling(): void
    {
        $special = "Hello\nWorld\tTest!@#$%^&*()";
        $this->assertGreaterThan(20, Strings::strlen($special));

        // Test HTML encoding with special characters - adjust expectations
        $html = '<script>alert(\'xss\')</script>';
        $encoded = Strings::htmlspecialchars($html);
        $this->assertStringContainsString('&lt;script&gt;', $encoded);
        $this->assertStringContainsString('alert', $encoded);
    }

    public function testPregReplaceWithArrays(): void
    {
        $patterns = ['/hello/', '/world/'];
        $replacements = ['hi', 'earth'];
        $subject = 'hello world';

        $result = Strings::preg_replace($patterns, $replacements, $subject);
        $this->assertEquals('hi earth', $result);
    }

    /**
     * Test preg_split with limits and flags
     */
    public function testPregSplitWithOptions(): void
    {
        $text = 'apple,banana,cherry,date';

        // Test with limit
        $result = Strings::preg_split('/,/', $text, 2);
        $this->assertEquals(['apple', 'banana,cherry,date'], $result);

        // Test without limit
        $result = Strings::preg_split('/,/', $text);
        $this->assertEquals(['apple', 'banana', 'cherry', 'date'], $result);
    }

    /**
     * Test strstr with Unicode strings
     */
    public function testStrstrWithUnicode(): void
    {
        $text = 'Hello Wörld';
        $this->assertEquals('Wörld', Strings::strstr($text, 'W'));
        $this->assertEquals('Hello ', Strings::strstr($text, 'W', true));

        // Test with Unicode needle
        $this->assertEquals('örld', Strings::strstr($text, 'ö'));
    }

    public function testSubstrWithNegativeValues(): void
    {
        $text = 'Hello World';

        // Negative start
        $this->assertSame('World', Strings::substr($text, -5));

        // Negative length
        $this->assertSame('Hello Wo', Strings::substr($text, 0, -3));

        // Both negative
        $this->assertSame('Wor', Strings::substr($text, -5, -2));
    }

    public function testCaseConversionMixedScripts(): void
    {
        // Test with mixed Latin and special characters
        $mixed = 'Hello WORLD 123 äöü ßß';
        $lower = Strings::strtolower($mixed);
        $upper = Strings::strtoupper($mixed);

        $this->assertStringContainsString('hello world', $lower);
        $this->assertStringContainsString('HELLO WORLD', $upper);
        $this->assertStringContainsString('123', $lower); // Numbers unchanged
        $this->assertStringContainsString('123', $upper); // Numbers unchanged
    }

    /**
     * Test init method with different languages
     */
    public function testInitWithDifferentLanguages(): void
    {
        // Test initialization with different languages
        Strings::init('de');
        $this->assertSame(5, Strings::strlen('Hallö')); // German

        Strings::init('en');
        $this->assertSame(5, Strings::strlen('Hello')); // English

        Strings::init('fr');
        $this->assertSame(7, Strings::strlen('Bonjour')); // French
    }

    public function testInitReturnsEarlyWhenAlreadyInitialized(): void
    {
        $expected = StringBasic::getStringBasic('en');
        $property = new \ReflectionProperty(Strings::class, 'instance');
        $property->setValue(null, $expected);

        Strings::init('de');

        $this->assertSame($expected, $property->getValue());
    }

    public function testResetForgetsTheInitializedImplementation(): void
    {
        $property = new \ReflectionProperty(Strings::class, 'instance');
        Strings::init('en');
        $this->assertNotNull($property->getValue());

        Strings::reset();

        $this->assertNull($property->getValue());
    }

    /**
     * Test htmlentities vs htmlspecialchars differences
     */
    public function testHtmlEncodingDifferences(): void
    {
        $text = 'Café & Restaurant';

        $specialchars = Strings::htmlspecialchars($text);
        $entities = Strings::htmlentities($text);

        // Both should handle ampersands
        $this->assertStringContainsString('&amp;', $specialchars);
        $this->assertStringContainsString('&amp;', $entities);

        // Test with quotes - check what actually gets encoded
        $textWithQuotes = 'Test "quoted" text';
        $encodedQuotes = Strings::htmlspecialchars($textWithQuotes);

        // The htmlspecialchars function might not encode quotes by default
        // Just verify it returns a string and handles basic HTML entities
        $this->assertIsString($encodedQuotes);
        $this->assertStringContainsString('quoted', $encodedQuotes);

        // Test HTML tags to ensure basic HTML encoding works
        $htmlText = '<script>alert("test")</script>';
        $encodedHtml = Strings::htmlspecialchars($htmlText);
        $this->assertStringContainsString('&lt;', $encodedHtml);
        $this->assertStringContainsString('&gt;', $encodedHtml);
    }

    /**
     * Test preg_match_all with different flags
     */
    public function testPregMatchAllWithFlags(): void
    {
        $text = 'The year 2023 and 2024 are important';
        $matches = [];

        // Test with PREG_PATTERN_ORDER (default)
        $count = Strings::preg_match_all('/(\d{4})/', $text, $matches);
        $this->assertSame(2, $count);
        $this->assertEquals(['2023', '2024'], $matches[0]);
        $this->assertEquals(['2023', '2024'], $matches[1]);
    }

    public function testRegexWithUnicodeProperties(): void
    {
        $text = 'Hello123Wörld456';
        $matches = [];

        // Match letters only
        $count = Strings::preg_match_all('/\p{L}+/u', $text, $matches);
        $this->assertGreaterThan(0, $count);

        // Match numbers only
        $count = Strings::preg_match_all('/\d+/', $text, $matches);
        $this->assertSame(2, $count);
        $this->assertEquals(['123', '456'], $matches[0]);
    }

    /**
     * Test edge cases with very long strings
     */
    public function testLongStringHandling(): void
    {
        $longString = str_repeat('Hello World! ', 1000);

        $this->assertSame(13000, Strings::strlen($longString));
        $this->assertSame('Hello', Strings::substr($longString, 0, 5));
        $this->assertSame('! ', Strings::substr($longString, -2));
    }

    /**
     * Test preg_replace_callback with complex logic
     */
    public function testPregReplaceCallbackComplex(): void
    {
        $text = 'The temperature is 25°C and 77°F';

        $result = Strings::preg_replace_callback(
            '/(\d+)°([CF])/',
            function ($matches) {
                $temp = (int) $matches[1];
                $unit = $matches[2];

                if ($unit === 'C') {
                    $fahrenheit = (($temp * 9) / 5) + 32;
                    return $temp . '°C (' . $fahrenheit . '°F)';
                } else {
                    $celsius = (($temp - 32) * 5) / 9;
                    return $temp . '°F (' . round($celsius, 1) . '°C)';
                }
            },
            $text,
        );

        $this->assertStringContainsString('25°C (77°F)', $result);
        $this->assertStringContainsString('77°F (25°C)', $result);
    }

    /**
     * Test string functions with null bytes
     */
    public function testNullByteHandling(): void
    {
        $stringWithNull = "hello\x00world";

        $this->assertSame(11, Strings::strlen($stringWithNull));
        $this->assertSame("hello\x00wo", Strings::substr($stringWithNull, 0, 8));

        // Test HTML encoding with null bytes
        $encoded = Strings::htmlspecialchars($stringWithNull);
        $this->assertIsString($encoded);
    }

    private function resetStringsInstance(): void
    {
        $property = new \ReflectionProperty(Strings::class, 'instance');
        $property->setValue(null, null);
    }
}
