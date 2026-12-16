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

    public function testUrlOfAnImageOfTheMasterInstancePointsIntoTheSharedDirectory(): void
    {
        $imageDirectory = new ImageDirectory(self::CONTENT_DIR);

        self::assertSame('content/user/images/category-1-en.png', $imageDirectory->urlPathOf('category-1-en.png'));
    }

    public function testUrlOfAnImageOfAClientInstancePointsIntoItsOwnDirectory(): void
    {
        $imageDirectory = new ImageDirectory(self::CONTENT_DIR, '/srv/www/phpmyfaq/multisite/a.faq.test');

        self::assertSame(
            'content/user/images/multisite/a.faq.test/category-1-en.png',
            $imageDirectory->urlPathOf('category-1-en.png'),
        );
    }

    /**
     * Before the per-instance directories, a client stored its images in the shared directory.
     */
    public function testUrlOfAClientImageFromBeforeTheSplitStillPointsIntoTheSharedDirectory(): void
    {
        $contentDir = sys_get_temp_dir() . '/pmf-image-directory-' . uniqid();
        mkdir($contentDir . '/user/images', 0o755, true);
        file_put_contents($contentDir . '/user/images/category-1-en.png', 'legacy');
        $imageDirectory = new ImageDirectory($contentDir, '/srv/www/phpmyfaq/multisite/a.faq.test');

        try {
            self::assertSame('content/user/images/category-1-en.png', $imageDirectory->urlPathOf('category-1-en.png'));

            mkdir($imageDirectory->path, 0o755, true);
            file_put_contents($imageDirectory->path . '/category-1-en.png', 'own');

            self::assertSame(
                'content/user/images/multisite/a.faq.test/category-1-en.png',
                $imageDirectory->urlPathOf('category-1-en.png'),
            );
        } finally {
            @unlink($imageDirectory->path . '/category-1-en.png');
            @rmdir($imageDirectory->path);
            @rmdir($contentDir . '/user/images/multisite');
            @unlink($contentDir . '/user/images/category-1-en.png');
            @rmdir($contentDir . '/user/images');
            @rmdir($contentDir . '/user');
            @rmdir($contentDir);
        }
    }
}
