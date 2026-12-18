<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(PluginNames::class)]
final class PluginNamesTest extends TestCase
{
    /**
     * @return array<string, array{string, bool}>
     */
    public static function commandNames(): array
    {
        return [
            'own' => ['demo-plugin:sync', true],
            'nested' => ['demo-plugin:sync:now', true],
            'bare namespace' => ['demo-plugin:', false],
            'foreign' => ['other:sync', false],
            'core' => ['phpmyfaq:update', false],
            'empty' => ['', false],
            'space' => ['demo-plugin:a b', false],
            'newline' => ["demo-plugin:a\n", false],
        ];
    }

    #[DataProvider('commandNames')]
    public function testCommandNames(string $name, bool $expected): void
    {
        self::assertSame($expected, PluginNames::isOwnCommandName('demo-plugin', $name));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function taskNames(): array
    {
        return [
            'own' => ['plugin.demo-plugin.sync', true],
            'foreign' => ['plugin.other.sync', false],
            'core' => ['backup', false],
            'bare prefix' => ['plugin.demo-plugin.', false],
            'newline' => ["plugin.demo-plugin.a\n", false],
        ];
    }

    #[DataProvider('taskNames')]
    public function testOwnNames(string $name, bool $expected): void
    {
        self::assertSame($expected, PluginNames::isOwnName('demo-plugin', $name));
    }
}
