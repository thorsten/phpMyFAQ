<?php

declare(strict_types=1);

namespace phpMyFAQ\Instance;

use PHPUnit\Framework\TestCase;

class ImageDirectoryResolverTest extends TestCase
{
    private const string CONTENT = '/var/www/phpmyfaq/content';

    public function testMasterInstanceKeepsSharedDirectory(): void
    {
        $this->assertSame(self::CONTENT . '/user/images', ImageDirectoryResolver::directory(self::CONTENT));
        $this->assertSame('content/user/images/', ImageDirectoryResolver::urlPath());
    }

    public function testClientInstanceGetsOwnDirectory(): void
    {
        $this->assertSame(self::CONTENT . '/user/images/multisite/a.faq.test', ImageDirectoryResolver::directory(
            self::CONTENT . '/',
            '/var/www/phpmyfaq/multisite/a.faq.test/',
        ));
    }

    public function testClientInstanceGetsOwnUrlPath(): void
    {
        $this->assertSame(
            'content/user/images/multisite/a.faq.test/',
            ImageDirectoryResolver::urlPath('/var/www/phpmyfaq/multisite/A.FAQ.Test'),
        );
    }

    public function testTwoClientsNeverShareADirectory(): void
    {
        $a = ImageDirectoryResolver::directory(self::CONTENT, '/x/multisite/a.faq.test');
        $b = ImageDirectoryResolver::directory(self::CONTENT, '/x/multisite/b.faq.test');
        $master = ImageDirectoryResolver::directory(self::CONTENT);

        $this->assertNotSame($a, $b);
        $this->assertNotSame($a, $master);
        $this->assertNotSame($b, $master);
    }

    public function testClientDirectoriesRootIsTheMultisiteFolder(): void
    {
        $this->assertSame(
            self::CONTENT . '/user/images/multisite',
            ImageDirectoryResolver::clientDirectoriesRoot(self::CONTENT),
        );
    }
}
