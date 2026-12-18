<?php

declare(strict_types=1);

namespace phpMyFAQ\FaqTemplate;

use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Strings;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(FaqTemplateRepository::class)]
#[UsesNamespace('phpMyFAQ')]
final class FaqTemplateRepositoryTest extends TestCase
{
    use TestDatabaseTrait;

    private Configuration $configuration;

    private FaqTemplateRepository $repository;

    protected function setUp(): void
    {
        Strings::init();
        $this->configuration = $this->createTestConfiguration();
        $this->configuration->getDb()->query('DELETE FROM faqtemplates');
        $this->repository = new FaqTemplateRepository($this->configuration);
    }

    public function testAnAddedTemplateGetsAnIdAndCanBeFetched(): void
    {
        $content = "<h2>It's \"quoted\"</h2>\n<p>Zutaten für 4 Personen: 250 g Mehl \\ ½ l Milch</p>";

        $first = $this->repository->add(FaqTemplate::unsaved('Recipe', $content));
        $second = $this->repository->add(FaqTemplate::unsaved('How-to', '<ol><li></li></ol>'));

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertSame(1, $first->id);
        $this->assertSame(2, $second->id);
        $this->assertEquals(new FaqTemplate(1, 'Recipe', $content), $this->repository->fetch(1));
    }

    public function testFetchAllSortsByName(): void
    {
        $this->repository->add(FaqTemplate::unsaved('Recipe', 'r'));
        $this->repository->add(FaqTemplate::unsaved('How-to', 'h'));

        $names = array_map(
            static fn(FaqTemplate $faqTemplate): string => $faqTemplate->name,
            $this->repository->fetchAll(),
        );

        $this->assertSame(['How-to', 'Recipe'], $names);
    }

    public function testAnUpdateReplacesNameAndContent(): void
    {
        $this->repository->add(FaqTemplate::unsaved('Recipe', 'old'));
        $this->repository->add(FaqTemplate::unsaved('How-to', 'untouched'));

        $this->assertTrue($this->repository->update(new FaqTemplate(1, 'Recipes', 'new')));

        $this->assertEquals(new FaqTemplate(1, 'Recipes', 'new'), $this->repository->fetch(1));
        $this->assertEquals(new FaqTemplate(2, 'How-to', 'untouched'), $this->repository->fetch(2));
    }

    public function testADeletedTemplateIsGone(): void
    {
        $this->repository->add(FaqTemplate::unsaved('Recipe', 'r'));
        $this->repository->add(FaqTemplate::unsaved('How-to', 'h'));

        $this->assertTrue($this->repository->delete(1));

        $this->assertNull($this->repository->fetch(1));
        $this->assertCount(1, $this->repository->fetchAll());
    }

    public function testAMissingTemplateIsNull(): void
    {
        $this->assertNull($this->repository->fetch(99));
        $this->assertSame([], $this->repository->fetchAll());
    }

    public function testATableThatCannotBeReadHasNoTemplates(): void
    {
        $this->configuration->getDb()->query('DROP TABLE faqtemplates');

        $this->assertSame([], $this->repository->fetchAll());
    }

    public function testATemplateThatCannotBeLookedUpIsNotReportedAsMissing(): void
    {
        $this->configuration->getDb()->query('DROP TABLE faqtemplates');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('The FAQ template 1 could not be read');
        $this->repository->fetch(1);
    }
}
