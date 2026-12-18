<?php

declare(strict_types=1);

namespace phpMyFAQ\Security;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The shipped Apache and nginx configurations refuse the server-side directories below content/
 * in every spelling: on a file system that ignores case (macOS, Windows, SMB or NFS mounts)
 * /content/Core/config/database.php names the configuration with the database credentials.
 * IIS matches case-insensitively by default, and so does the path matcher of Caddy.
 */
#[CoversNothing]
final class ContentDirectoryWebAccessTest extends TestCase
{
    private const string NGINX_RULE = 'location ~* ^/content/(core|upgrades|plugins|user/attachments)(/|$) {';

    #[DataProvider('ruleProvider')]
    public function testTheRuleIgnoresCase(string $file, string $rule, int $occurrences): void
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
    public static function ruleProvider(): iterable
    {
        yield 'Apache, core' => ['phpmyfaq/.htaccess', 'RewriteRule ^content/core/ - [F,NC,L]', 1];
        yield 'Apache, upgrades' => ['phpmyfaq/.htaccess', 'RewriteRule ^content/upgrades/ - [F,NC,L]', 1];
        yield 'Apache, attachments' => [
            'phpmyfaq/.htaccess',
            'RewriteRule ^content/user/attachments/ - [F,NC,L]',
            1,
        ];
        yield 'Apache, archives' => ['phpmyfaq/.htaccess', 'RewriteRule ^content/.*\.zip$ - [F,NC,L]', 1];
        yield 'nginx' => ['nginx.conf', self::NGINX_RULE, 1];
        yield 'nginx, archives' => ['nginx.conf', 'location ~* ^/content/.*\.zip$ {', 1];
        yield 'nginx, upgrades' => ['nginx.conf', 'location ^~ /content/upgrades/ {', 1];
        yield 'nginx, Docker, both server blocks' => ['.docker/nginx/default.conf', self::NGINX_RULE, 2];
        yield 'nginx, Docker, archives, both server blocks' => [
            '.docker/nginx/default.conf',
            'location ~* ^/content/.*\.zip$ {',
            2,
        ];
    }

    /**
     * A rewrite rule without the NC flag is the gap this test guards: no rule that forbids a path
     * below content/ may be case-sensitive.
     */
    public function testNoApacheDenyRuleBelowContentIsCaseSensitive(): void
    {
        $content = (string) file_get_contents(dirname(PMF_ROOT_DIR) . '/phpmyfaq/.htaccess');

        self::assertSame(0, preg_match('/^\s*RewriteRule \^content\S* - \[F,L\]/m', $content));
        self::assertSame(5, preg_match_all('/^\s*RewriteRule \^content\S* - \[F,NC,L\]/m', $content));
    }

    #[DataProvider('deniedPathProvider')]
    public function testTheNginxRuleMatchesEverySpellingOfADeniedDirectory(string $path): void
    {
        self::assertSame(1, preg_match(self::nginxExpression(), $path), $path . ' has to be denied.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function deniedPathProvider(): iterable
    {
        yield 'configuration' => ['/content/core/config/database.php'];
        yield 'configuration, other case' => ['/content/Core/config/database.php'];
        yield 'configuration, upper case' => ['/CONTENT/CORE/CONFIG/DATABASE.PHP'];
        yield 'upgrades, other case' => ['/content/Upgrades/backup.zip'];
        yield 'attachments, other case' => ['/content/user/Attachments/1/file.pdf'];
        yield 'attachments, parent in other case' => ['/content/User/attachments/1/file.pdf'];
        yield 'plugins, other case' => ['/content/Plugins/HelloWorld/HelloWorldPlugin.php'];
        yield 'directory itself' => ['/content/CORE'];
    }

    #[DataProvider('servedPathProvider')]
    public function testTheNginxRuleLeavesPublicPathsAlone(string $path): void
    {
        self::assertSame(0, preg_match(self::nginxExpression(), $path), $path . ' must stay reachable.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function servedPathProvider(): iterable
    {
        yield 'uploaded image' => ['/content/user/images/logo.png'];
        yield 'name that only starts like a denied directory' => ['/content/corelation.html'];
        yield 'plugin asset route' => ['/plugin/hello-world/assets/app.css'];
    }

    /**
     * The expression of the shipped rule, as nginx applies it: PCRE, case-insensitive.
     */
    private static function nginxExpression(): string
    {
        self::assertSame(1, preg_match('/^location ~\* (\S+) \{$/', self::NGINX_RULE, $match));

        return '~' . $match[1] . '~i';
    }
}
