<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend;

use phpMyFAQ\Configuration;
use phpMyFAQ\Functional\ControllerWebTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;

#[CoversClass(NewsRedirectController::class)]
#[UsesNamespace('phpMyFAQ')]
final class NewsRedirectControllerWebTest extends ControllerWebTestCase
{
    public function testAnOldNewsUrlRedirectsPermanentlyToThePage(): void
    {
        $configuration = $this->getConfiguration('public');
        self::assertInstanceOf(Configuration::class, $configuration);

        $db = $configuration->getDb();
        $db->query("DELETE FROM faqcustompages WHERE id = 903 AND lang = 'en'");
        $db->query(
            "INSERT INTO faqcustompages (id, lang, page_title, slug, content, author_name, author_email, active, created, seo_robots, page_type, published, legacy_news_id)
             VALUES (903, 'en', 'Old news', 'old-news', 'Content', 'Author', 'a@example.org', 'y', '2026-03-03 10:00:00', 'index,follow', 'news', '2026-03-03 10:00:00', 3)",
        );

        $response = $this->requestPublic('GET', '/news/3/en/anything.html');

        self::assertSame(301, $response->getStatusCode());
        self::assertRedirectLocationContains('page/old-news.html', $response);
    }

    public function testAnUnknownNewsIdIsNotFound(): void
    {
        $response = $this->requestPublic('GET', '/news/999/en/missing-news.html');

        self::assertSame(404, $response->getStatusCode());
    }
}
