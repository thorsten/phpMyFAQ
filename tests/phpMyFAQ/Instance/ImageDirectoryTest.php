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

    public function testMasterInstanceServesItsImagesFromTheSharedDirectory(): void
    {
        self::assertSame(
            'content/user/images/category-1-en.png',
            new ImageDirectory(self::CONTENT_DIR)->urlPathOf('category-1-en.png'),
        );
    }

    public function testClientInstanceServesAnImageFromItsOwnDirectory(): void
    {
        $contentDir = sys_get_temp_dir() . '/pmf-image-directory-' . uniqid();
        $client = new ImageDirectory($contentDir, '/srv/www/phpmyfaq/multisite/a.faq.test');
        mkdir($client->path, 0o755, recursive: true);
        file_put_contents($client->path . '/category-1-en.png', 'image');

        try {
            self::assertSame(
                'content/user/images/multisite/a.faq.test/category-1-en.png',
                $client->urlPathOf('category-1-en.png'),
            );
        } finally {
            unlink($client->path . '/category-1-en.png');
            rmdir($client->path);
            rmdir($client->rootPath . '/multisite');
            rmdir($client->rootPath);
            rmdir($contentDir . '/user');
            rmdir($contentDir);
        }
    }

    public function testClientInstanceServesAnImageStoredBeforeTheUpdateFromTheSharedDirectory(): void
    {
        $client = new ImageDirectory(self::CONTENT_DIR, '/srv/www/phpmyfaq/multisite/a.faq.test');

        self::assertSame('content/user/images/category-1-en.png', $client->urlPathOf('category-1-en.png'));
    }

    public function testOfCurrentInstanceResolvesBelowTheContentDirectory(): void
    {
        self::assertSame(PMF_CONTENT_DIR . '/user/images', ImageDirectory::ofCurrentInstance()->rootPath);
    }
}
