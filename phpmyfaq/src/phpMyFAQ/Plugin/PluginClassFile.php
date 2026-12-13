<?php

/**
 * Decides from its text alone whether a plugin file is a plain class file.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use PhpToken;
use Throwable;

/**
 * Decides, before a file of a controller directory is included, whether it is a plain class file:
 * it parses, declares exactly the expected namespace, and holds nothing at the top level but
 * declare statements, the namespace statement, use statements and one class (with its attributes
 * and modifiers) whose short name equals the file name. Including such a file only declares the
 * class; a view or a helper script with top-level code (an exit, an echo, a function call) is
 * never included by route discovery.
 */
final readonly class PluginClassFile
{
    /** The largest file route discovery reads; the limit of plugin.json. */
    public const int MAX_BYTES = PluginManifest::MAX_FILE_BYTES;

    private const array IGNORED = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG];

    private const array CLASS_MODIFIERS = [T_FINAL, T_ABSTRACT, T_READONLY];

    /** The tokens of a declare value: an integer or a string literal. */
    private const array DECLARE_VALUES = [T_LNUMBER, T_CONSTANT_ENCAPSED_STRING];

    /** The tokens between "use" and ";" of an import, grouped ones included. */
    private const array USE_PARTS = [
        T_STRING,
        T_NAME_QUALIFIED,
        T_NAME_FULLY_QUALIFIED,
        T_NS_SEPARATOR,
        T_AS,
        T_FUNCTION,
        T_CONST,
        44, // ","
        123, // "{"
        125, // "}"
    ];

    private const array CLASS_HEADER = [
        T_EXTENDS,
        T_IMPLEMENTS,
        T_STRING,
        T_NAME_QUALIFIED,
        T_NAME_FULLY_QUALIFIED,
        T_NAME_RELATIVE,
    ];

    /** @var list<PhpToken> the tokens that are neither whitespace nor comments */
    private array $tokens;

    private function __construct(
        private string $namespace,
        private string $class,
        PhpToken ...$parsed,
    ) {
        $this->tokens = array_values(array_filter(
            $parsed,
            static fn(PhpToken $element): bool => !$element->is(self::IGNORED),
        ));
    }

    /**
     * @param string $namespace the namespace the file must declare
     * @param string $class the short name of the class the file must declare
     * @return string|null why the file is no plain class file, or null when it is one
     */
    public static function violation(string $code, string $namespace, string $class): ?string
    {
        if (strlen($code) > self::MAX_BYTES) {
            return sprintf('it is larger than %d bytes', self::MAX_BYTES);
        }

        try {
            $tokens = PhpToken::tokenize($code, TOKEN_PARSE);
        } catch (Throwable $throwable) {
            return sprintf('it does not parse: %s', $throwable->getMessage());
        }

        return new self($namespace, $class, ...$tokens)->check();
    }

    private function check(): ?string
    {
        $position = $this->skipDeclares(0);
        if (is_string($position)) {
            return $position;
        }

        $position = $this->expectNamespace($position);
        if (is_string($position)) {
            return $position;
        }

        $position = $this->skipUses($position);
        if (is_string($position)) {
            return $position;
        }

        $position = $this->expectClass($position);
        if (is_string($position)) {
            return $position;
        }

        $rest = array_slice($this->tokens, $position);
        if ($rest === [] || $rest === [$rest[0]] && $rest[0]->is(T_CLOSE_TAG)) {
            return null;
        }

        return self::unexpected($rest[0], 'after the class');
    }

    /**
     * Accepts only "declare(name=literal, ...);". Any other form has a body: a statement, a block or
     * the alternative syntax up to enddeclare, and that body is code.
     */
    private function skipDeclares(int $position): int|string
    {
        while ($this->at($position)?->is(T_DECLARE) === true) {
            $index = $position + 1;
            $shape = $this->id($index) === ord('(');
            while ($shape) {
                $shape =
                    $this->at($index + 1)?->is(T_STRING) === true
                    && $this->id($index + 2) === ord('=')
                    && $this->at($index + 3)?->is(self::DECLARE_VALUES) === true;
                $index += 4;
                if ($this->id($index) !== ord(',')) {
                    break;
                }
            }

            if (!$shape || $this->id($index) !== ord(')') || $this->id($index + 1) !== ord(';')) {
                return sprintf(
                    'its declare statement on line %d is not of the form "declare(name=literal);"',
                    $this->tokens[$position]->line,
                );
            }

            $position = $index + 2;
        }

        return $position;
    }

    private function expectNamespace(int $position): int|string
    {
        $name = $this->at($position + 1);
        if (
            $this->at($position)?->is(T_NAMESPACE) !== true
            || $name?->is([T_STRING, T_NAME_QUALIFIED]) !== true
            || $this->id($position + 2) !== ord(';')
        ) {
            return sprintf('it does not declare the namespace "%s" as its first statement', $this->namespace);
        }

        if ($name->text !== $this->namespace) {
            return sprintf('it declares the namespace "%s" instead of "%s"', $name->text, $this->namespace);
        }

        return $position + 3;
    }

    /**
     * Accepts only imports: between "use" and ";" nothing but names, "as", "function", "const",
     * commas and the braces of a grouped import. A close tag also ends a statement, so code could
     * follow it before the next ";".
     */
    private function skipUses(int $position): int|string
    {
        while ($this->at($position)?->is(T_USE) === true) {
            $index = $position + 1;
            while ($this->at($index)?->is(self::USE_PARTS) === true) {
                $index++;
            }

            if ($this->id($index) !== ord(';')) {
                return sprintf(
                    'its use statement on line %d holds something other than names',
                    $this->tokens[$position]->line,
                );
            }

            $position = $index + 1;
        }

        return $position;
    }

    private function expectClass(int $position): int|string
    {
        while ($this->at($position)?->is(T_ATTRIBUTE) === true) {
            $end = $this->closing($position, '[', ']');
            if ($end === null) {
                return 'an attribute is not closed';
            }

            $position = $end + 1;
        }

        while ($this->at($position)?->is(self::CLASS_MODIFIERS) === true) {
            $position++;
        }

        $keyword = $this->at($position);
        if ($keyword?->is(T_CLASS) !== true) {
            return $keyword instanceof PhpToken
                ? self::unexpected($keyword, sprintf('where the class "%s" was expected', $this->class))
                : sprintf('it declares no class "%s"', $this->class);
        }

        $name = $this->at($position + 1);
        if ($name?->text !== $this->class) {
            return sprintf('it declares the class "%s" instead of "%s"', $name->text ?? '', $this->class);
        }

        $position += 2;
        while ($this->at($position)?->is(self::CLASS_HEADER) === true || $this->id($position) === ord(',')) {
            $position++;
        }

        $end = $this->id($position) === ord('{') ? $this->closing($position, '{', '}') : null;

        return $end === null ? sprintf('the body of the class "%s" is not closed', $this->class) : $end + 1;
    }

    private function at(int $position): ?PhpToken
    {
        return $this->tokens[$position] ?? null;
    }

    /**
     * The token id at the position, or 0 past the end. A one-character token has the code of its
     * character as id; a token that merely holds such a character (inline HTML "}", a string
     * part "{") has another id, so it is never taken for it.
     */
    private function id(int $position): int
    {
        return $this->at($position)->id ?? 0;
    }

    /**
     * The position of the token that closes the bracket opened at $position. "#[" opens a square
     * bracket, "{$" and "${" in strings open a curly one. Brackets are matched by token id only.
     */
    private function closing(int $position, string $open, string $close): ?int
    {
        $opening = match ($open) {
            '[' => [ord('['), T_ATTRIBUTE],
            default => [ord('{'), T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES],
        };
        $depth = 0;
        $count = count($this->tokens);
        for ($index = $position; $index < $count; $index++) {
            $id = $this->tokens[$index]->id;
            if (in_array($id, $opening, strict: true)) {
                $depth++;
            }

            if ($id === ord($close) && --$depth === 0) {
                return $index;
            }
        }

        return null;
    }

    private static function unexpected(PhpToken $found, string $where): string
    {
        return sprintf(
            'it has code outside the class declaration: "%s" on line %d %s',
            substr($found->text, offset: 0, length: 40),
            $found->line,
            $where,
        );
    }
}
