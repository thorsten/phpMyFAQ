<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;

#[CoversClass(PluginConsoleLoading::class)]
final class PluginConsoleLoadingTest extends TestCase
{
    private function coreApplication(): Application
    {
        $application = new Application();
        $update = new Command('phpmyfaq:update');
        $update->setAliases(['upd']);
        $application->addCommand($update);
        $application->addCommand(new Command('phpmyfaq:backup:create'));
        $application->addCommand(new Command('phpmyfaq:plugin:list'));
        $application->addCommand(new Command('phpmyfaq:plugin:create'));
        $application->addCommand(new Command('phpmyfaq:plugin:activate'));
        $application->addCommand(new Command('phpmyfaq:plugin:deactivate'));

        return $application;
    }

    /**
     * @return array<string, array{list<string>, bool}>
     */
    public static function invocations(): array
    {
        return [
            'empty argv' => [[], true],
            'no command' => [['bin/console'], true],
            'only options' => [['bin/console', '--ansi', '-v'], true],
            'list' => [['bin/console', 'list'], true],
            'upper-case list' => [['bin/console', 'LIST'], true],
            'abbreviated list' => [['bin/console', 'li'], true],
            'help' => [['bin/console', 'help', 'phpmyfaq:update'], true],
            'completion' => [['bin/console', 'completion', 'bash'], true],
            'complete' => [['bin/console', '_complete', '-sbash'], true],
            'unknown name' => [['bin/console', 'demo-plugin:sync'], true],
            'abbreviation of another core command' => [['bin/console', 'phpmyfaq:upd'], true],
            'ambiguous abbreviation' => [['bin/console', 'phpmyfaq:p'], true],
            'namespace only' => [['bin/console', 'phpmyfaq:plugin'], true],
            'core command' => [['bin/console', 'phpmyfaq:update'], false],
            'core command after options' => [['bin/console', '-n', '--ansi', 'phpmyfaq:update', '--help'], false],
            'core command after -vvv and double dash' => [['bin/console', '-vvv', '--', 'phpmyfaq:update'], false],
            'core alias' => [['bin/console', 'upd'], false],
            'upper-case core command' => [['bin/console', 'PHPMYFAQ:UPDATE'], false],
            'plugin generator' => [['bin/console', 'phpmyfaq:plugin:create', 'FaqBadges', '--dir', 'x'], false],
            'recovery command' => [['bin/console', 'phpmyfaq:plugin:deactivate', 'DemoPlugin'], false],
            'recovery command after double dash' => [['bin/console', '--', 'phpmyfaq:plugin:deactivate', 'Foo'], false],
            'upper-case recovery command' => [['bin/console', 'PHPMYFAQ:PLUGIN:DEACTIVATE', 'Foo'], false],
            'mixed-case recovery command' => [['bin/console', 'PhpMyFaq:Plugin:List'], false],
            'abbreviated recovery command' => [['bin/console', 'phpmyfaq:p:d', 'Foo'], false],
            'longer abbreviated recovery command' => [['bin/console', 'phpmyfaq:pl:deact', 'Foo'], false],
            'recovery namespace, unknown name' => [['bin/console', 'phpmyfaq:plugin:unheard'], false],
            'option value that looks like a command' => [
                ['bin/console', '--env', 'phpmyfaq:plugin:list', 'demo:sync'],
                false,
            ],
            'option value that looks like a core command' => [['bin/console', '--env', 'phpmyfaq:update'], false],
        ];
    }

    /**
     * @param list<string> $argv
     */
    #[DataProvider('invocations')]
    public function testDecision(array $argv, bool $expected): void
    {
        self::assertSame($expected, PluginConsoleLoading::isNeeded($this->coreApplication(), $argv));
    }

    public function testTheDecisionDoesNotChangeTheApplication(): void
    {
        $application = $this->coreApplication();
        $before = array_keys($application->all());

        PluginConsoleLoading::isNeeded($application, ['bin/console', 'phpmyfaq:p:d']);

        self::assertSame($before, array_keys($application->all()));
    }
}
