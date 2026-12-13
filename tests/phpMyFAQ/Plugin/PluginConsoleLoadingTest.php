<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(PluginConsoleLoading::class)]
final class PluginConsoleLoadingTest extends TestCase
{
    private const array CORE = ['phpmyfaq:update', 'phpmyfaq:backup:create', 'phpmyfaq:plugin:list', 'upd'];

    /**
     * @return array<string, array{list<string>, bool}>
     */
    public static function invocations(): array
    {
        return [
            'no command' => [['bin/console'], true],
            'only options' => [['bin/console', '--ansi', '-v'], true],
            'list' => [['bin/console', 'list'], true],
            'help' => [['bin/console', 'help', 'phpmyfaq:update'], true],
            'completion' => [['bin/console', 'completion', 'bash'], true],
            'complete' => [['bin/console', '_complete', '-sbash'], true],
            'unknown name' => [['bin/console', 'demo-plugin:sync'], true],
            'abbreviated core name' => [['bin/console', 'phpmyfaq:upd'], true],
            'core command' => [['bin/console', 'phpmyfaq:update'], false],
            'core command after options' => [['bin/console', '-n', '--ansi', 'phpmyfaq:update', '--help'], false],
            'core alias' => [['bin/console', 'upd'], false],
            'plugin recovery command' => [['bin/console', 'phpmyfaq:plugin:deactivate', 'DemoPlugin'], false],
            'plugin namespace not listed by core' => [['bin/console', 'phpmyfaq:plugin:unheard'], false],
            'plugin namespace only' => [['bin/console', 'phpmyfaq:plugin'], true],
            'name after double dash is an argument' => [['bin/console', 'phpmyfaq:update', '--', 'list'], false],
            'empty argv' => [[], true],
        ];
    }

    /**
     * @param list<string> $argv
     */
    #[DataProvider('invocations')]
    public function testDecision(array $argv, bool $expected): void
    {
        self::assertSame($expected, PluginConsoleLoading::isNeeded($argv, self::CORE));
    }
}
