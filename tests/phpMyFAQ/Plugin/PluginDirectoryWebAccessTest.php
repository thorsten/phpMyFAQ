<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every shipped web server configuration refuses direct requests for plugin files. Plugin assets
 * are delivered by PluginAssetController, which serves declared files of active plugins only.
 */
#[CoversNothing]
final class PluginDirectoryWebAccessTest extends TestCase
{
    #[DataProvider('configurationProvider')]
    public function testThePluginDirectoryIsDenied(string $file, string $rule, int $occurrences): void
    {
        $content = file_get_contents(dirname(PMF_ROOT_DIR) . '/' . $file);
        self::assertIsString($content, $file . ' is missing.');

        self::assertSame(
            $occurrences,
            substr_count($content, $rule),
            sprintf('%s has to contain the rule "%s" %d time(s).', $file, $rule, $occurrences),
        );
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function configurationProvider(): iterable
    {
        // NC: on a case-insensitive file system /content/Plugins/ names the same directory
        yield 'Apache .htaccess' => ['phpmyfaq/.htaccess', 'RewriteRule ^content/plugins/ - [F,NC,L]', 1];
        yield 'Apache, directory of the plugins' => ['phpmyfaq/content/plugins/.htaccess', 'Require all denied', 1];
        yield 'IIS' => ['phpmyfaq/web.config', '<match url="^content/+plugins(/|$)" ignoreCase="true" />', 1];
        yield 'IIS, directory of the plugins' => [
            'phpmyfaq/content/plugins/web.config',
            '<add accessType="Deny" users="*" />',
            1,
        ];
        yield 'IIS, directory of the plugins, no handlers' => ['phpmyfaq/content/plugins/web.config', '<handlers>', 1];
        yield 'nginx' => ['nginx.conf', 'location ^~ /content/plugins/ {', 1];
        yield 'nginx, any case' => ['nginx.conf', 'location ~* ^/content/(core|upgrades|plugins|user/attachments)(/|$) {', 1];
        yield 'nginx, Docker, any case, both server blocks' => [
            '.docker/nginx/default.conf',
            'location ~* ^/content/(core|upgrades|plugins|user/attachments)(/|$) {',
            2,
        ];
        yield 'nginx, Docker, both server blocks' => [
            '.docker/nginx/default.conf',
            'location ^~ /content/plugins/ {',
            2,
        ];
        yield 'Apache, production image' => [
            '.docker/production/apache.conf',
            '<DirectoryMatch "^/var/www/html/content/plugins/">',
            1,
        ];
        yield 'FrankenPHP, production image' => ['.docker/production/Caddyfile', '/content/plugins/*', 1];
        yield 'FrankenPHP, development, both server blocks' => ['.docker/frankenphp/Caddyfile', '/content/plugins/*', 2];
        yield 'smoke test, source file' => [
            '.docker/production/smoke-test.sh',
            'expect_status "/content/plugins/HelloWorld/HelloWorldPlugin.php" 403',
            1,
        ];
        yield 'smoke test, manifest' => [
            '.docker/production/smoke-test.sh',
            'expect_status "/content/plugins/EnhancedExample/assets/style.css" 403',
            1,
        ];
    }

    /**
     * nginx takes the first regular expression location that matches, in file order, and a ^~ prefix
     * location is case-sensitive: /content/Plugins/x/shell.php on a case-insensitive file system
     * would reach the PHP or the static asset locations. The case-insensitive rule therefore has to
     * be the first regular expression location of every server block.
     */
    #[DataProvider('nginxProvider')]
    public function testTheCaseInsensitivePluginRuleIsTheFirstRegularExpressionLocation(
        string $file,
        int $serverBlocks,
    ): void {
        $blocks = preg_split('/^server \{/m', (string) file_get_contents(dirname(PMF_ROOT_DIR) . '/' . $file));
        self::assertIsArray($blocks);
        $blocks = array_slice($blocks, 1);

        self::assertCount($serverBlocks, $blocks);
        foreach ($blocks as $block) {
            self::assertSame(1, preg_match('/^\s*location ~\*? [^\n]*/m', $block, $first));
            self::assertSame('location ~* ^/content/(core|upgrades|plugins|user/attachments)(/|$) {', trim($first[0]));
            self::assertStringContainsString('return 403;', substr($block, (int) strpos($block, $first[0]), 120));
        }
    }

    /**
     * nginx serves *.css and *.js from regular expression locations that never reach PHP, so the
     * asset route needs a prefix location that wins over them.
     */
    #[DataProvider('nginxProvider')]
    public function testNginxRoutesPluginUrlsToTheFrontController(string $file, int $occurrences): void
    {
        $content = (string) file_get_contents(dirname(PMF_ROOT_DIR) . '/' . $file);

        self::assertSame($occurrences, substr_count($content, 'location ^~ /plugin/ {'));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function nginxProvider(): iterable
    {
        yield 'nginx' => ['nginx.conf', 1];
        yield 'nginx, Docker, both server blocks' => ['.docker/nginx/default.conf', 2];
    }
}
