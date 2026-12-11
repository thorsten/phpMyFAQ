<?php

declare(strict_types=1);

namespace phpMyFAQ\FaqTemplate;

use InvalidArgumentException;
use phpMyFAQ\Strings;
use phpMyFAQ\Strings\Mbstring;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(FaqTemplate::class)]
#[UsesClass(Strings::class)]
#[UsesClass(Mbstring::class)]
final class FaqTemplateTest extends TestCase
{
    protected function setUp(): void
    {
        Strings::init();
    }

    public function testATemplateKeepsItsContentAndTrimsItsName(): void
    {
        $faqTemplate = new FaqTemplate(7, '  Recipe ', "<h2>Ingredients</h2>\n");

        $this->assertSame(7, $faqTemplate->id);
        $this->assertSame('Recipe', $faqTemplate->name);
        $this->assertSame("<h2>Ingredients</h2>\n", $faqTemplate->content);
    }

    public function testAnUnsavedTemplateHasNoId(): void
    {
        $this->assertSame(0, FaqTemplate::unsaved('Recipe', '<h2>Ingredients</h2>')->id);
    }

    public function testANameOfTheMaximumLengthIsAccepted(): void
    {
        $name = str_repeat('ä', FaqTemplate::NAME_MAX_LENGTH);

        $this->assertSame($name, FaqTemplate::unsaved($name, 'content')->name);
    }

    /** @return iterable<string, array{int, string, string}> */
    public static function invalidTemplates(): iterable
    {
        yield 'negative id' => [-1, 'Recipe', 'content'];
        yield 'empty name' => [1, '', 'content'];
        yield 'blank name' => [1, " \t", 'content'];
        yield 'name too long' => [1, str_repeat('a', FaqTemplate::NAME_MAX_LENGTH + 1), 'content'];
        yield 'empty content' => [1, 'Recipe', ''];
        yield 'blank content' => [1, 'Recipe', " \n"];
    }

    #[DataProvider('invalidTemplates')]
    public function testAnInvalidTemplateCannotExist(int $id, string $name, string $content): void
    {
        $this->expectException(InvalidArgumentException::class);
        new FaqTemplate($id, $name, $content);
    }
}
