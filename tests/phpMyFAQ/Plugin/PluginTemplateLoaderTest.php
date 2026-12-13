<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Twig\Environment;
use Twig\Error\LoaderError;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;

/**
 * Plugin templates are code: Twig outside a sandbox calls PHP functions ("|filter('system')").
 * A plugin template is compiled only from the bytes plugin.json lists with their hash, and a
 * compiled template of other bytes is never served. Each test proves that a refused template did
 * not run with a marker file that only the template's code creates.
 */
#[CoversClass(PluginTemplateLoader::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginTemplateLoaderTest extends TestCase
{
    use SealedPluginFixtures;

    private TestHandler $log;

    private string $cacheDirectory = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->log = new TestHandler();
        $this->cacheDirectory = sys_get_temp_dir() . '/pmf-twig-cache-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->cacheDirectory);

        parent::tearDown();
    }

    /**
     * A template that creates the marker file when it runs.
     */
    private function running(string $marker, string $text = 'ran'): string
    {
        return sprintf("{{ ['%s']|filter('touch') ? '' : '' }}%s", $marker, $text);
    }

    /**
     * @param array<string, string> $templates file name below templates/ => contents
     */
    private function plugin(array $templates): PluginManifest
    {
        $files = [];
        foreach ($templates as $file => $contents) {
            $files['templates/' . $file] = $contents;
        }

        $directory = $this->writeSealedPlugin('Themed', $files, ['capabilities' => ['templates']]);

        return PluginManifest::fromFile($directory . '/plugin.json');
    }

    /**
     * A new environment is what the next request gets: it shares only the compiled cache.
     */
    private function twig(PluginManifest $manifest, bool $cache = false): Environment
    {
        $loader = new PluginTemplateLoader(new Logger('test', [$this->log]));
        $loader->addDirectory($manifest, $manifest->directory . '/templates');

        return new Environment(new ChainLoader([new ArrayLoader(['core.twig' => 'core']), $loader]), [
            'cache' => $cache ? $this->cacheDirectory : false,
            'auto_reload' => true,
        ]);
    }

    private function assertRefused(Environment $twig, string $name, string $marker): void
    {
        try {
            $twig->render($name);
            $this->fail('The template was rendered.');
        } catch (LoaderError) {
            $this->addToAssertionCount(1);
        }

        $this->assertFileDoesNotExist($marker);
    }

    public function testAListedTemplateRenders(): void
    {
        $marker = $this->pluginRoot . '/marker';
        $manifest = $this->plugin(['hello.twig' => $this->running($marker, 'Hello')]);

        $this->assertSame('Hello', $this->twig($manifest)->render('@plugin_themed/hello.twig'));
        $this->assertFileExists($marker);
        $this->assertSame('core', $this->twig($manifest)->render('core.twig'));
    }

    public function testAnEditedTemplateIsRefusedAndNeverRuns(): void
    {
        $marker = $this->pluginRoot . '/marker';
        $manifest = $this->plugin(['hello.twig' => 'Hello']);
        file_put_contents($manifest->directory . '/templates/hello.twig', $this->running($marker));

        $this->assertRefused($this->twig($manifest), '@plugin_themed/hello.twig', $marker);
        $this->assertTrue($this->log->hasErrorThatContains('templates/hello.twig'));
        $this->assertSame('Themed', $this->log->getRecords()[0]->context['plugin'] ?? null);
    }

    public function testAnUnlistedTemplateIsNotFoundAndNeverRuns(): void
    {
        $marker = $this->pluginRoot . '/marker';
        $manifest = $this->plugin(['hello.twig' => 'Hello']);
        file_put_contents($manifest->directory . '/templates/dropped.twig', $this->running($marker));

        $this->assertRefused($this->twig($manifest), '@plugin_themed/dropped.twig', $marker);
        $this->assertTrue($this->log->hasErrorThatContains('not listed'));
    }

    public function testASymlinkedTemplateIsRefusedEvenWhenItsTargetMatchesTheListedHash(): void
    {
        $marker = $this->pluginRoot . '/marker';
        $manifest = $this->plugin(['hello.twig' => $this->running($marker)]);
        rename($manifest->directory . '/templates/hello.twig', $this->pluginRoot . '/outside.twig');
        symlink($this->pluginRoot . '/outside.twig', $manifest->directory . '/templates/hello.twig');

        $this->assertRefused($this->twig($manifest), '@plugin_themed/hello.twig', $marker);
        $this->assertTrue($this->log->hasErrorThatContains('symbolic link'));
    }

    public function testAnIncludedPartialThatWasEditedIsRefused(): void
    {
        $marker = $this->pluginRoot . '/marker';
        $manifest = $this->plugin([
            'page.twig' => "Page {% include '@plugin_themed/partial.twig' %}",
            'partial.twig' => 'partial',
        ]);
        file_put_contents($manifest->directory . '/templates/partial.twig', $this->running($marker));

        $this->assertRefused($this->twig($manifest), '@plugin_themed/page.twig', $marker);
    }

    public function testEverySourceOfAnotherPluginTemplateGoesThroughTheCheck(): void
    {
        $marker = $this->pluginRoot . '/marker';
        $manifest = $this->plugin([
            'extends.twig' => "{% extends '@plugin_themed/base.twig' %}",
            'embed.twig' => "{% embed '@plugin_themed/base.twig' %}{% endembed %}",
            'import.twig' => "{% import '@plugin_themed/base.twig' as base %}x",
            'source.twig' => "{{ source('@plugin_themed/base.twig') }}",
            'base.twig' => 'base',
        ]);
        file_put_contents($manifest->directory . '/templates/base.twig', $this->running($marker) . "{{ source('x') }}");

        foreach (['extends', 'embed', 'import', 'source'] as $template) {
            try {
                $this->twig($manifest)->render('@plugin_themed/' . $template . '.twig');
                $this->fail($template . ' rendered the edited base template.');
            } catch (\Twig\Error\Error) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertFileDoesNotExist($marker);
    }

    /**
     * Renders a plugin template in a new PHP process, as the next request does: it shares nothing
     * with this one but the compiled-template cache.
     */
    private function renderInAnotherProcess(PluginManifest $manifest, string $name): string
    {
        $script = $this->pluginRoot . '/render.php';
        file_put_contents($script, <<<'PHP'
            <?php
            require $argv[1];
            $manifest = phpMyFAQ\Plugin\PluginManifest::fromFile($argv[2]);
            $loader = new phpMyFAQ\Plugin\PluginTemplateLoader(new Psr\Log\NullLogger());
            $loader->addDirectory($manifest, $manifest->directory . '/templates');
            $twig = new Twig\Environment($loader, ['cache' => $argv[3], 'auto_reload' => true]);
            try {
                echo $twig->render($argv[4]);
            } catch (Twig\Error\LoaderError) {
                echo 'REFUSED';
            }
            PHP);

        $output = [];
        exec(implode(' ', array_map(escapeshellarg(...), [
            PHP_BINARY,
            $script,
            PMF_ROOT_DIR . '/src/libs/autoload.php',
            $manifest->directory . '/plugin.json',
            $this->cacheDirectory,
            $name,
        ])), $output);

        return implode("\n", $output);
    }

    public function testACompiledTemplateIsNotServedOnceTheFileWasEdited(): void
    {
        $marker = $this->pluginRoot . '/marker';
        $manifest = $this->plugin(['hello.twig' => 'Hello']);
        $this->assertSame('Hello', $this->renderInAnotherProcess($manifest, '@plugin_themed/hello.twig'));
        $this->assertNotSame([], glob($this->cacheDirectory . '/*/*.php'), 'Nothing was compiled into the cache.');

        file_put_contents($manifest->directory . '/templates/hello.twig', $this->running($marker));

        $this->assertSame('REFUSED', $this->renderInAnotherProcess($manifest, '@plugin_themed/hello.twig'));
        $this->assertFileDoesNotExist($marker);
    }

    /**
     * In a long-running worker the class compiled from the listed bytes stays declared: it keeps
     * serving those bytes, never the edited file.
     */
    public function testAWorkerKeepsServingTheListedBytesAfterAnEdit(): void
    {
        $marker = $this->pluginRoot . '/marker';
        $manifest = $this->plugin(['hello.twig' => 'Hello']);
        $this->assertSame('Hello', $this->twig($manifest, cache: true)->render('@plugin_themed/hello.twig'));

        file_put_contents($manifest->directory . '/templates/hello.twig', $this->running($marker, 'Edited'));

        $this->assertSame('Hello', $this->twig($manifest, cache: true)->render('@plugin_themed/hello.twig'));
        $this->assertFileDoesNotExist($marker);
    }

    /**
     * plugin.json of a new version lists other bytes: their compiled template has another key, so
     * the one compiled from the earlier bytes is never served for them.
     */
    public function testTheCompiledTemplateDependsOnTheListedHash(): void
    {
        $manifest = $this->plugin(['hello.twig' => 'Old']);
        $this->assertSame('Old', $this->twig($manifest, cache: true)->render('@plugin_themed/hello.twig'));

        file_put_contents($manifest->directory . '/templates/hello.twig', 'New');
        $this->seal('Themed', ['capabilities' => ['templates']]);
        $updated = PluginManifest::fromFile($manifest->directory . '/plugin.json');

        $this->assertSame('New', $this->twig($updated, cache: true)->render('@plugin_themed/hello.twig'));
        $this->assertNotSame(
            $this->twig($manifest)->getLoader()->getCacheKey('@plugin_themed/hello.twig'),
            $this->twig($updated)->getLoader()->getCacheKey('@plugin_themed/hello.twig'),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function escapingNameProvider(): iterable
    {
        yield 'parent directory' => ['@plugin_themed/../plugin.json'];
        yield 'parent of the plugin' => ['@plugin_themed/../../outside.twig'];
        yield 'empty segment' => ['@plugin_themed//hello.twig'];
        yield 'backslash' => ['@plugin_themed/..\\outside.twig'];
        yield 'absolute' => ['@plugin_themed//etc/passwd'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('escapingNameProvider')]
    public function testANameThatLeavesTheTemplateDirectoryIsNotFound(string $name): void
    {
        $manifest = $this->plugin(['hello.twig' => 'Hello']);
        file_put_contents($this->pluginRoot . '/outside.twig', 'outside');

        $this->expectException(LoaderError::class);
        $this->twig($manifest)->render($name);
    }

    public function testCoreNamesAreNeverAnsweredByThePluginLoader(): void
    {
        $manifest = $this->plugin(['index.twig' => 'plugin']);
        $loader = new PluginTemplateLoader(new Logger('test', [$this->log]));
        $loader->addDirectory($manifest, $manifest->directory . '/templates');

        $this->assertFalse($loader->exists('index.twig'));
        $this->assertFalse($loader->exists('@admin/index.twig'));
        $this->assertFalse($loader->exists('@plugin_other/index.twig'));
        $this->assertTrue($loader->exists('@plugin_themed/index.twig'));
        $this->assertSame([], $this->log->getRecords());
    }

    public function testADirectoryOutsideThePluginIsRefused(): void
    {
        $manifest = $this->plugin(['hello.twig' => 'Hello']);

        $this->expectException(PluginException::class);
        new PluginTemplateLoader(new Logger('test'))->addDirectory($manifest, sys_get_temp_dir());
    }
}
