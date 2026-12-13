<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(VersionConstraint::class)]
final class VersionConstraintTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function versions(): iterable
    {
        yield 'range, lower bound' => ['>=4.3 <5.0', '4.3.0', true];
        yield 'range, development version of the lower bound' => ['>=4.3 <5.0', '4.3.0-dev', true];
        yield 'range, inside' => ['>=4.3 <5.0', '4.9.12', true];
        yield 'range, below' => ['>=4.3 <5.0', '4.2.9', false];
        yield 'range, upper bound is excluded' => ['>=4.3 <5.0', '5.0.0', false];
        yield 'range, release candidate of the excluded version' => ['>=4.3 <5.0', '5.0.0-RC.1', false];
        yield 'caret, same minor' => ['^1.2', '1.2.0', true];
        yield 'caret, later minor' => ['^1.2', '1.9.4', true];
        yield 'caret, earlier minor' => ['^1.2', '1.1.9', false];
        yield 'caret, next major' => ['^1.2', '2.0.0', false];
        yield 'caret below 1.0 pins the minor' => ['^0.2', '0.2.5', true];
        yield 'caret below 1.0 excludes the next minor' => ['^0.2', '0.3.0', false];
        yield 'tilde, patch' => ['~1.2.3', '1.2.9', true];
        yield 'tilde, below' => ['~1.2.3', '1.2.2', false];
        yield 'tilde, next minor' => ['~1.2.3', '1.3.0', false];
        yield 'exact with operator' => ['=1.0', '1.0.0', true];
        yield 'exact without operator' => ['1.0.0', '1.0.1', false];
        yield 'greater than' => ['>1.0', '1.0.0', false];
        yield 'less than or equal' => ['<=2.0', '2.0.0', true];
        yield 'a version that is no version' => ['>=1.0', 'latest', false];
    }

    #[DataProvider('versions')]
    public function testAVersionIsCheckedAgainstTheConstraint(string $expression, string $version, bool $expected): void
    {
        $this->assertSame($expected, VersionConstraint::fromString($expression)->isSatisfiedBy($version));
    }

    public function testOnlyTheNumericPartOfAVersionCounts(): void
    {
        $constraint = VersionConstraint::fromString('=4.3.0');

        $this->assertTrue($constraint->isSatisfiedBy('4.3.0-dev'));
        $this->assertTrue($constraint->isSatisfiedBy('4.3'));
        $this->assertFalse($constraint->isSatisfiedBy('4.3.1-dev'));
        $this->assertFalse($constraint->isSatisfiedBy(''));
    }

    public function testBlanksOfAnyKindSeparateComparisons(): void
    {
        $constraint = VersionConstraint::fromString(">=4.3\t<5.0\n");

        $this->assertSame('>=4.3 <5.0', $constraint->expression);
        $this->assertTrue($constraint->isSatisfiedBy('4.5.0'));
    }

    public function testALongerSegmentIsNotTruncatedIntoAMatch(): void
    {
        $this->assertFalse(VersionConstraint::fromString('=1.123456789')->isSatisfiedBy('1.1234567890.0'));
        $this->assertFalse(VersionConstraint::fromString('=1.0')->isSatisfiedBy('1.0123456789'));
        $this->assertFalse(VersionConstraint::fromString('>=1.0')->isSatisfiedBy('12345678901.0.0'));
        $this->assertTrue(VersionConstraint::fromString('=1.123456789')->isSatisfiedBy('1.123456789.0'));
    }

    public function testTheRulesDifferFromComposerWhereTheDocblockSaysSo(): void
    {
        $this->assertTrue(VersionConstraint::fromString('^0.0.3')->isSatisfiedBy('0.0.9'));
        $this->assertFalse(VersionConstraint::fromString('~1.2')->isSatisfiedBy('1.5.0'));
        $this->assertTrue(VersionConstraint::fromString('~1.2')->isSatisfiedBy('1.2.7'));
    }

    public function testANewlineBetweenComparisonsIsNormalisedToABlank(): void
    {
        $this->assertSame('>=4.3 <5.0', VersionConstraint::fromString(">=4.3\n<5.0")->expression);
    }

    public function testTheExpressionIsKept(): void
    {
        $this->assertSame('>=4.3 <5.0', VersionConstraint::fromString('  >=4.3   <5.0 ')->expression);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidExpressions(): iterable
    {
        yield 'empty' => [''];
        yield 'only blanks' => ['   '];
        yield 'a word' => ['latest'];
        yield 'an operator alone' => ['>='];
        yield 'a blank between operator and version' => ['>= 4.3'];
        yield 'four segments' => ['>=1.2.3.4'];
        yield 'a wildcard' => ['4.*'];
        yield 'an or' => ['^1.0 || ^2.0'];
        yield 'a trailing newline glued to a word' => [">=1.0\nlatest"];
        yield 'a segment too large to compare' => ['^99999999999999999999'];
        yield 'a NUL byte' => ["\0>=1.0"];
    }

    #[DataProvider('invalidExpressions')]
    public function testAnExpressionItCannotEvaluateIsRefused(string $expression): void
    {
        $this->expectException(InvalidArgumentException::class);

        VersionConstraint::fromString($expression);
    }
}
