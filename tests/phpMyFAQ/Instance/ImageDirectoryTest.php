<?php

declare(strict_types=1);

namespace phpMyFAQ\Instance;

use phpMyFAQ\Attachment\AttachmentDirectoryResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ImageDirectory::class)]
#[UsesClass(AttachmentDirectoryResolver::class)]
final class ImageDirectoryTest extends TestCase
{
    private const string CONTENT_DIR = '/srv/www/phpmyfaq/content';

    public function testMasterInstanceUsesTheSharedImageDirectory(): void
    {
        $imageDirectory = new ImageDirectory(self::CONTENT_DIR);

        self::assertSame(self::CONTENT_DIR . '/user/images', $imageDirectory->path);
        self::assertSame('content/user/images/', $imageDirectory->urlPath);
    }

    public function testClientInstanceGetsItsOwnSubDirectory(): void
    {
        $imageDirectory = new ImageDirectory(self::CONTENT_DIR, '/srv/www/phpmyfaq/multisite/a.faq.test');

        self::assertSame(self::CONTENT_DIR . '/user/images/multisite/a.faq.test', $imageDirectory->path);
        self::assertSame('content/user/images/multisite/a.faq.test/', $imageDirectory->urlPath);
    }

    public function testClientNamespaceIsLowerCasedAndIgnoresTrailingSlashes(): void
    {
        $imageDirectory = new ImageDirectory(self::CONTENT_DIR . '/', '/srv/www/phpmyfaq/multisite/A.Faq.Test/');

        self::assertSame(self::CONTENT_DIR . '/user/images/multisite/a.faq.test', $imageDirectory->path);
    }

    public function testTwoClientInstancesNeverShareADirectory(): void
    {
        $clientA = new ImageDirectory(self::CONTENT_DIR, '/srv/www/phpmyfaq/multisite/a.faq.test');
        $clientB = new ImageDirectory(self::CONTENT_DIR, '/srv/www/phpmyfaq/multisite/b.faq.test');

        self::assertNotSame($clientA->path, $clientB->path);
    }

    public function testRootPathIsTheSharedImageDirectoryForEveryInstance(): void
    {
        $client = new ImageDirectory(self::CONTENT_DIR, '/srv/www/phpmyfaq/multisite/a.faq.test');

        self::assertSame(self::CONTENT_DIR . '/user/images', $client->rootPath);
        self::assertSame($client->rootPath, new ImageDirectory(self::CONTENT_DIR)->rootPath);
    }

    public function testOfCurrentInstanceResolvesBelowTheContentDirectory(): void
    {
        self::assertSame(PMF_CONTENT_DIR . '/user/images', ImageDirectory::ofCurrentInstance()->rootPath);
    }
}
