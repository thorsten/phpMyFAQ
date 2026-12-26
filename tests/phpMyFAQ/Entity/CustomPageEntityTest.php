<?php

/**
 * Test case for CustomPage Entity
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 */

namespace phpMyFAQ\Entity;

use DateTime;
use phpMyFAQ\CustomPage\ExternalLink;
use phpMyFAQ\Enums\PageType;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class CustomPageEntityTest extends TestCase
{
    private CustomPageEntity $customPage;

    protected function setUp(): void
    {
        $this->customPage = new CustomPageEntity();
    }

    /**
     * Test CustomPageEntity instantiation
     */
    public function testCustomPageInstantiation(): void
    {
        $this->assertInstanceOf(CustomPageEntity::class, $this->customPage);
    }

    public function testIdGetterAndSetter(): void
    {
        $id = 123;
        $result = $this->customPage->setId($id);

        $this->assertInstanceOf(CustomPageEntity::class, $result); // Test fluent interface
        $this->assertEquals($id, $this->customPage->getId());
    }

    public function testLanguageGetterAndSetter(): void
    {
        $language = 'en';
        $result = $this->customPage->setLanguage($language);

        $this->assertInstanceOf(CustomPageEntity::class, $result);
        $this->assertEquals($language, $this->customPage->getLanguage());
    }

    public function testPageTitleGetterAndSetter(): void
    {
        $title = 'Privacy Policy';
        $result = $this->customPage->setPageTitle($title);

        $this->assertInstanceOf(CustomPageEntity::class, $result);
        $this->assertEquals($title, $this->customPage->getPageTitle());
    }

    public function testSlugGetterAndSetter(): void
    {
        $slug = 'privacy-policy';
        $result = $this->customPage->setSlug($slug);

        $this->assertInstanceOf(CustomPageEntity::class, $result);
        $this->assertEquals($slug, $this->customPage->getSlug());
    }

    public function testContentGetterAndSetter(): void
    {
        $content = '<p>This is the privacy policy content.</p>';
        $result = $this->customPage->setContent($content);

        $this->assertInstanceOf(CustomPageEntity::class, $result);
        $this->assertEquals($content, $this->customPage->getContent());
    }

    public function testAuthorNameGetterAndSetter(): void
    {
        $authorName = 'John Doe';
        $result = $this->customPage->setAuthorName($authorName);

        $this->assertInstanceOf(CustomPageEntity::class, $result);
        $this->assertEquals($authorName, $this->customPage->getAuthorName());
    }

    public function testAuthorEmailGetterAndSetter(): void
    {
        $email = 'john@example.com';
        $result = $this->customPage->setAuthorEmail($email);

        $this->assertInstanceOf(CustomPageEntity::class, $result);
        $this->assertEquals($email, $this->customPage->getAuthorEmail());
    }

    public function testActiveGetterAndSetter(): void
    {
        $result = $this->customPage->setActive(true);

        $this->assertInstanceOf(CustomPageEntity::class, $result);
        $this->assertTrue($this->customPage->isActive());

        $this->customPage->setActive(false);
        $this->assertFalse($this->customPage->isActive());
    }

    public function testCreatedGetterAndSetter(): void
    {
        $date = new DateTime('2026-01-12 12:00:00');
        $result = $this->customPage->setCreated($date);

        $this->assertInstanceOf(CustomPageEntity::class, $result);
        $this->assertEquals($date, $this->customPage->getCreated());
    }

    public function testUpdatedGetterAndSetter(): void
    {
        $date = new DateTime('2026-01-13 12:00:00');
        $result = $this->customPage->setUpdated($date);

        $this->assertInstanceOf(CustomPageEntity::class, $result);
        $this->assertEquals($date, $this->customPage->getUpdated());
    }

    public function testUpdatedReturnsNullWhenNotSet(): void
    {
        $this->assertNull($this->customPage->getUpdated());
    }

    public function testSeoTitleGetterAndSetter(): void
    {
        $seoTitle = 'SEO Title for Test Page';
        $result = $this->customPage->setSeoTitle($seoTitle);

        $this->assertInstanceOf(CustomPageEntity::class, $result);
        $this->assertEquals($seoTitle, $this->customPage->getSeoTitle());
    }

    public function testSeoTitleReturnsNullWhenNotSet(): void
    {
        $this->assertNull($this->customPage->getSeoTitle());
    }

    public function testSeoDescriptionGetterAndSetter(): void
    {
        $seoDescription = 'SEO Description for Test Page';
        $result = $this->customPage->setSeoDescription($seoDescription);

        $this->assertInstanceOf(CustomPageEntity::class, $result);
        $this->assertEquals($seoDescription, $this->customPage->getSeoDescription());
    }

    public function testSeoDescriptionReturnsNullWhenNotSet(): void
    {
        $this->assertNull($this->customPage->getSeoDescription());
    }

    public function testSeoRobotsGetterAndSetter(): void
    {
        $seoRobots = 'noindex,nofollow';
        $result = $this->customPage->setSeoRobots($seoRobots);

        $this->assertInstanceOf(CustomPageEntity::class, $result);
        $this->assertEquals($seoRobots, $this->customPage->getSeoRobots());
    }

    public function testSeoRobotsHasDefaultValue(): void
    {
        $this->assertEquals('index,follow', $this->customPage->getSeoRobots());
    }

    /**
     * Test fluent interface with method chaining
     */
    public function testFluentInterface(): void
    {
        $result = $this->customPage
            ->setId(1)
            ->setLanguage('en')
            ->setPageTitle('Test Page')
            ->setSlug('test-page')
            ->setContent('<p>Test content</p>')
            ->setAuthorName('Test Author')
            ->setAuthorEmail('test@example.com')
            ->setActive(true)
            ->setSeoTitle('SEO Title')
            ->setSeoDescription('SEO Description')
            ->setSeoRobots('index,nofollow')
            ->setCreated(new DateTime());

        $this->assertInstanceOf(CustomPageEntity::class, $result);
        $this->assertEquals(1, $this->customPage->getId());
        $this->assertEquals('en', $this->customPage->getLanguage());
        $this->assertEquals('Test Page', $this->customPage->getPageTitle());
        $this->assertEquals('test-page', $this->customPage->getSlug());
        $this->assertEquals('SEO Title', $this->customPage->getSeoTitle());
        $this->assertEquals('SEO Description', $this->customPage->getSeoDescription());
        $this->assertEquals('index,nofollow', $this->customPage->getSeoRobots());
    }

    public function testThePublicationDateFallsBackToTheCreationDate(): void
    {
        $page = (new CustomPageEntity())->setCreated(new DateTime('2026-01-01'));
        $this->assertEquals(new DateTime('2026-01-01'), $page->getPublicationDate());

        $page->setPublished(new DateTime('2026-05-05'));
        $this->assertEquals(new DateTime('2026-05-05'), $page->getPublicationDate());
    }

    public function testVisibility(): void
    {
        $now = new DateTime('2026-06-01 12:00:00');
        $page = (new CustomPageEntity())->setActive(true);

        $this->assertTrue($page->isVisibleAt($now));
        $this->assertFalse($page->setExpires(new DateTime('2026-06-01 12:00:00'))->isVisibleAt($now));
        $this->assertTrue($page->setExpires(new DateTime('2026-06-01 12:00:01'))->isVisibleAt($now));
        $this->assertFalse($page->setActive(false)->isVisibleAt($now));
    }

    public function testNewsDefaultsAndSetters(): void
    {
        $page = new CustomPageEntity();
        $this->assertSame(PageType::Page, $page->getPageType());
        $this->assertFalse($page->allowsComments());
        $this->assertNull($page->getPublished());
        $this->assertNull($page->getExpires());
        $this->assertNull($page->getExternalLink());

        $link = ExternalLink::fromStrings('https://example.org', 'More', 'blank');
        $page->setPageType(PageType::News)->setAllowComments(true)->setExternalLink($link);
        $this->assertSame(PageType::News, $page->getPageType());
        $this->assertTrue($page->allowsComments());
        $this->assertSame($link, $page->getExternalLink());
    }
}
