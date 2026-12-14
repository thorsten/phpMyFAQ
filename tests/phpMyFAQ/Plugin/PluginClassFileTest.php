<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Every shape a statement could hide in between the tokens the scanner accepts. The namespace is
 * A\B, the class Foo.
 */
#[CoversClass(PluginClassFile::class)]
#[UsesClass(PluginManifest::class)]
#[UsesClass(Utf8Text::class)]
final class PluginClassFileTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function plainClassFiles(): iterable
    {
        yield 'minimal' => ['<?php namespace A\B; class Foo {}'];
        yield 'strict types' => ['<?php declare(strict_types=1); namespace A\B; class Foo {}'];
        yield 'two directives' => ['<?php declare(strict_types=1, ticks=1); namespace A\B; class Foo {}'];
        yield 'two declares' => [
            "<?php declare(strict_types=1); declare(ticks=1); namespace A\\B; class Foo {}",
        ];
        yield 'every kind of use' => [
            '<?php namespace A\B; use C\D; use C\E as F, G\H; use C\{I, J as K}; use function L\m; '
                . 'use const N\O; use function P\{q, r}; class Foo {}',
        ];
        yield 'attributes, modifiers, extends, implements' => [
            '<?php namespace A\B; #[X(["a" => "]"])] #[Y] final readonly class Foo extends \Bar implements Baz, \Q\R {}',
        ];
        yield 'braces in strings of the body' => [
            '<?php namespace A\B; class Foo { public function f(string $y): string { return "{$y}{" . "${y}}" . \'}\'; } }',
        ];
        yield 'close tag with its newline' => ["<?php namespace A\\B; class Foo {}\n?>\n"];
        yield 'comments everywhere' => [
            "<?php // a\n/* b */ namespace A\\B; /** c */ use C\\D; # d\nclass Foo {} // e\n",
        ];
    }

    #[DataProvider('plainClassFiles')]
    public function testAPlainClassFileIsAccepted(string $code): void
    {
        self::assertNull(PluginClassFile::violation($code, 'A\B', 'Foo'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function hiddenStatements(): iterable
    {
        // declare
        yield 'declare with an exit as its body' => [
            '<?php declare(ticks=1) exit("X\n"); namespace A\B; class Foo {}',
            'declare',
        ];
        yield 'declare with an echo as its body' => [
            "<?php declare(ticks=1) echo 'x'; namespace A\\B; class Foo {}",
            'declare',
        ];
        yield 'declare block' => ['<?php declare(strict_types=1) { } namespace A\B; class Foo {}', 'declare'];
        yield 'declare block with code' => [
            "<?php declare(ticks=1) { echo 'x'; } namespace A\\B; class Foo {}",
            'declare',
        ];
        yield 'alternative declare syntax' => [
            "<?php declare(ticks=1): echo 'x'; enddeclare; namespace A\\B; class Foo {}",
            'declare',
        ];
        yield 'declare with a call as its value' => [
            '<?php declare(ticks=strlen("ab")); namespace A\B; class Foo {}',
            'declare',
        ];
        yield 'declare with nested parentheses' => ['<?php declare(ticks=(1)); namespace A\B; class Foo {}', 'declare'];
        yield 'declare with a constant as its value' => [
            '<?php declare(ticks=PHP_INT_SIZE); namespace A\B; class Foo {}',
            'declare',
        ];
        yield 'declare after the namespace with a statement' => [
            "<?php namespace A\\B; declare(ticks=1) echo 'x'; class Foo {}",
            'code outside the class declaration: "declare"',
        ];
        // namespace
        yield 'close tag after the namespace' => [
            '<?php namespace A\B ?>X<?php class Foo {}',
            'does not declare the namespace',
        ];
        yield 'statement after the namespace' => [
            "<?php namespace A\\B; echo 'x'; class Foo {}",
            'code outside the class declaration: "echo"',
        ];
        yield 'braced namespace' => ['<?php namespace A\B { class Foo {} }', 'does not declare the namespace'];
        // use
        yield 'close tag ending a use, then code' => [
            '<?php namespace A\B; use C\D ?><?php exit; class Foo {}',
            'use statement',
        ];
        yield 'close tag ending a use, then output' => [
            '<?php namespace A\B; use C\D ?>X<?php ; class Foo {}',
            'use statement',
        ];
        yield 'statement between two uses' => [
            "<?php namespace A\\B; use C\\D; echo 'x'; use E\\F; class Foo {}",
            'code outside the class declaration: "echo"',
        ];
        // attributes and modifiers: the parser refuses a statement or a close tag here
        yield 'statement between an attribute and the class' => [
            "<?php namespace A\\B; #[X] echo 'x'; class Foo {}",
            'does not parse',
        ];
        yield 'attribute on a function' => [
            '<?php namespace A\B; #[X] function f() {} class Foo {}',
            'code outside the class declaration: "function"',
        ];
        yield 'close tag between an attribute and the class' => [
            '<?php namespace A\B; #[X] ?>X<?php class Foo {}',
            'does not parse',
        ];
        // after the class
        yield 'statement after the class' => ['<?php namespace A\B; class Foo {} exit;', 'after the class'];
        yield 'output after the close tag' => ["<?php namespace A\\B; class Foo {} ?>\nX", 'after the class'];
        yield 'code after the close tag' => ['<?php namespace A\B; class Foo {} ?><?php exit;', 'after the class'];
        yield 'brace in output closes a body opened in a string' => [
            '<?php namespace A\B; class Foo { function f() { return "{$y}{"; } } exit(); ?>}',
            'after the class',
        ];
        yield 'halt compiler after the class' => [
            '<?php namespace A\B; class Foo {} __halt_compiler(); X',
            'after the class',
        ];
        yield 'short echo tag' => ['<?php namespace A\B; class Foo {} ?><?= 1 ?>', 'after the class'];
        // before everything
        yield 'output before the open tag' => ['X<?php namespace A\B; class Foo {}', 'does not declare the namespace'];
    }

    #[DataProvider('hiddenStatements')]
    public function testAStatementHiddenBetweenAcceptedTokensIsRefused(string $code, string $reason): void
    {
        $violation = PluginClassFile::violation($code, 'A\B', 'Foo');

        self::assertNotNull($violation);
        self::assertStringContainsString($reason, $violation);
    }

    public function testTheQuotedCodeIsValidUtf8AndNotCutInsideACharacter(): void
    {
        // The quote and 38 letters, then a two-byte character across the cut at 40 bytes
        $violation = PluginClassFile::violation(
            "<?php namespace A\\B; '" . str_repeat('x', 38) . "\u{00E4}tail'; class Foo {}",
            'A\B',
            'Foo',
        );

        self::assertNotNull($violation);
        self::assertTrue(mb_check_encoding($violation, 'UTF-8'));
        self::assertStringContainsString('"\'' . str_repeat('x', 38) . '"', $violation);
    }

    public function testInvalidUtf8InTheQuotedCodeIsReplaced(): void
    {
        $violation = PluginClassFile::violation("<?php namespace A\\B; '\xFF'; class Foo {}", 'A\B', 'Foo');

        self::assertNotNull($violation);
        self::assertTrue(mb_check_encoding($violation, 'UTF-8'));
        self::assertStringContainsString("\"'\u{FFFD}'\"", $violation);
    }
}
