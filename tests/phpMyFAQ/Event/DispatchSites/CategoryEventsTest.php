<?php

declare(strict_types=1);

namespace phpMyFAQ\Event\DispatchSites;

use phpMyFAQ\Category;
use phpMyFAQ\Category\CategoryEvents;
use phpMyFAQ\Category\CategoryRepository;
use phpMyFAQ\Entity\CategoryEntity;
use phpMyFAQ\Event\Category\CategoryCreated;
use phpMyFAQ\Event\Category\CategoryDeleted;
use phpMyFAQ\Event\Category\CategoryUpdated;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;

#[CoversClass(Category::class)]
#[CoversClass(CategoryRepository::class)]
#[CoversClass(CategoryEvents::class)]
#[UsesNamespace('phpMyFAQ')]
final class CategoryEventsTest extends DispatchSiteTestCase
{
    private const int CATEGORY_ID = 4711;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->category = new Category($this->configuration, [], withPermission: false);
    }

    private function entity(string $name = 'Billing'): CategoryEntity
    {
        return new CategoryEntity()
            ->setId(self::CATEGORY_ID)
            ->setLang('en')
            ->setParentId(0)
            ->setName($name)
            ->setDescription('About invoices')
            ->setUserId(1)
            ->setGroupId(-1)
            ->setActive(true)
            ->setShowHome(true)
            ->setImage('');
    }

    public function testCreatingACategoryDispatchesCategoryCreated(): void
    {
        $this->assertSame(self::CATEGORY_ID, $this->category->create($this->entity()));

        $events = $this->events->of(CategoryCreated::class);
        $this->assertCount(1, $events);
        $this->assertSame(self::CATEGORY_ID, $events[0]->categoryId);
        $this->assertSame('en', $events[0]->language);
        $this->assertSame(0, $events[0]->parentId);
        $this->assertSame('Billing', $events[0]->name);
    }

    public function testAFailedInsertReturnsNullAndDispatchesNothing(): void
    {
        $this->breakColumn('faqcategories', 'description');

        $this->assertNull($this->category->create($this->entity()));

        $this->assertSame([], $this->events->all());
    }

    public function testUpdatingACategoryDispatchesCategoryUpdated(): void
    {
        $this->category->create($this->entity());

        $this->assertTrue($this->category->update($this->entity('Invoices')));

        $events = $this->events->of(CategoryUpdated::class);
        $this->assertCount(1, $events);
        $this->assertSame(self::CATEGORY_ID, $events[0]->categoryId);
        $this->assertSame('en', $events[0]->language);
        $this->assertSame('Invoices', $events[0]->name);
    }

    public function testAFailedUpdateDispatchesNothing(): void
    {
        $this->dropTable('faqcategories');

        $this->assertFalse($this->category->update($this->entity('Invoices')));

        $this->assertSame([], $this->events->all());
    }

    public function testDeletingACategoryDispatchesCategoryDeleted(): void
    {
        $this->category->create($this->entity());

        $this->assertTrue($this->category->delete(self::CATEGORY_ID, 'en'));

        $events = $this->events->of(CategoryDeleted::class);
        $this->assertCount(1, $events);
        $this->assertSame(self::CATEGORY_ID, $events[0]->categoryId);
        $this->assertSame('en', $events[0]->language);
    }

    public function testAFailedDeleteDispatchesNothing(): void
    {
        $this->dropTable('faqcategories');

        $this->assertFalse($this->category->delete(self::CATEGORY_ID, 'en'));

        $this->assertSame([], $this->events->all());
    }
}
