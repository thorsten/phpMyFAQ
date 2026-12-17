<?php

declare(strict_types=1);

namespace phpMyFAQ\Widget;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The embed snippet loads widget.js from a fixed URL. Every shipped web server configuration that
 * caches *.js for a year has to make browsers revalidate widget.js instead, or an update of
 * phpMyFAQ would not reach the visitors of an embedding page.
 */
#[CoversNothing]
final class WidgetScriptCachingTest extends TestCase
{
    public function testApacheRevalidatesWidgetJsAfterTheGenericCacheRule(): void
    {
        $content = $this->read('phpmyfaq/.htaccess');

        $genericRule = strpos($content, 'Header set Cache-Control "max-age=31536000, public"');
        $widgetBlock = strpos($content, '<Files "widget.js">');
        self::assertIsInt($genericRule);
        self::assertIsInt($widgetBlock, 'phpmyfaq/.htaccess needs a <Files "widget.js"> block.');
        self::assertGreaterThan($genericRule, $widgetBlock, 'The widget.js block has to follow the generic rule.');

        $block = substr($content, $widgetBlock, (int) strpos($content, '</Files>', $widgetBlock) - $widgetBlock);
        self::assertStringContainsString('ExpiresActive Off', $block);
        self::assertStringContainsString('Header set Cache-Control "no-cache"', $block);
    }

    #[DataProvider('nginxProvider')]
    public function testNginxRevalidatesWidgetJs(string $file, int $serverBlocks): void
    {
        $content = $this->read($file);

        self::assertSame(
            $serverBlocks,
            preg_match_all(
                '#location = /assets/public/widget\.js \{\s*add_header Cache-Control "no-cache";\s*\}#',
                $content,
            ),
            sprintf(
                '%s needs a no-cache location for widget.js in each of its %d server block(s).',
                $file,
                $serverBlocks,
            ),
        );
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function nginxProvider(): iterable
    {
        yield 'nginx' => ['nginx.conf', 1];
        yield 'nginx, Docker, both server blocks' => ['.docker/nginx/default.conf', 2];
    }

    private function read(string $file): string
    {
        $content = file_get_contents(dirname(PMF_ROOT_DIR) . '/' . $file);
        self::assertIsString($content, $file . ' is missing.');

        return $content;
    }
}
