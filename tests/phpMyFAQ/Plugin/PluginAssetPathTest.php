<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(PluginAssetPath::class)]
final class PluginAssetPathTest extends TestCase
{
    public function testThePathPointsAtTheAssetRoute(): void
    {
        self::assertSame(
            'plugin/reading-time/assets/assets/css/style.css',
            PluginAssetPath::of('reading-time', 'assets/css/style.css'),
        );
    }

    public function testEachSegmentIsUrlEncoded(): void
    {
        self::assertSame('plugin/x/assets/my%20dir/a%23b.js', PluginAssetPath::of('x', 'my dir/a#b.js'));
    }

    public function testALeadingSlashOfTheFileIsDropped(): void
    {
        self::assertSame('plugin/x/assets/app.js', PluginAssetPath::of('x', '/app.js'));
    }

    public function testTheContentTypeComesFromTheExtensionOfAPlainPath(): void
    {
        self::assertSame('text/css; charset=utf-8', PluginAssetPath::contentTypeOf('assets/Style.CSS'));
        self::assertSame('font/woff2', PluginAssetPath::contentTypeOf('f/a-b_c.woff2'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unservedPaths(): iterable
    {
        yield 'php' => ['a.php'];
        yield 'json' => ['a.json'];
        yield 'no extension' => ['css'];
        yield 'leading dot' => ['.a.css'];
        yield 'leading dot segment' => ['x/.hidden/a.css'];
        yield 'traversal' => ['../a.css'];
        yield 'empty segment' => ['x//a.css'];
        yield 'backslash' => ['x\\a.css'];
        yield 'trailing slash' => ['a.css/'];
        yield 'space' => ['a b.css'];
        yield 'empty' => [''];
    }

    #[DataProvider('unservedPaths')]
    public function testNoContentTypeForAPathTheRouteWouldRefuse(string $path): void
    {
        self::assertNull(PluginAssetPath::contentTypeOf($path));
    }
}
