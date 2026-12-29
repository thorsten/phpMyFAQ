<?php

namespace phpMyFAQ\Entity;

use PHPUnit\Framework\TestCase;

class TagTest extends TestCase
{
    private Tag $tag;

    protected function setUp(): void
    {
        $this->tag = new Tag();
    }

    /**
     * Test Tag entity instantiation
     */
    public function testTagInstantiation(): void
    {
        $this->assertInstanceOf(Tag::class, $this->tag);
    }

    public function testIdGetterAndSetter(): void
    {
        $id = 123;
        $result = $this->tag->setId($id);

        $this->assertInstanceOf(Tag::class, $result); // Test fluent interface
        $this->assertSame($id, $this->tag->getId());
    }

    public function testNameGetterAndSetter(): void
    {
        $name = 'php';
        $result = $this->tag->setName($name);

        $this->assertInstanceOf(Tag::class, $result); // Test fluent interface
        $this->assertSame($name, $this->tag->getName());
    }

    /**
     * Test fluent interface with method chaining
     */
    public function testFluentInterface(): void
    {
        $result = $this->tag->setId(7)->setName('faq');

        $this->assertInstanceOf(Tag::class, $result);
        $this->assertSame(7, $this->tag->getId());
        $this->assertSame('faq', $this->tag->getName());
    }

    /**
     * Test zero id value
     */
    public function testZeroId(): void
    {
        $this->tag->setId(0);
        $this->assertSame(0, $this->tag->getId());
    }

    /**
     * Test negative id value
     */
    public function testNegativeId(): void
    {
        $this->tag->setId(-5);
        $this->assertSame(-5, $this->tag->getId());
    }

    public function testIdValueBoundaries(): void
    {
        $this->tag->setId(PHP_INT_MIN);
        $this->assertSame(PHP_INT_MIN, $this->tag->getId());

        $this->tag->setId(PHP_INT_MAX);
        $this->assertSame(PHP_INT_MAX, $this->tag->getId());
    }

    public function testEmptyStringName(): void
    {
        $this->tag->setName('');
        $this->assertSame('', $this->tag->getName());
    }

    public function testNameWithVariousValues(): void
    {
        $names = [
            'php',
            'PHP & MySQL',
            'tag-with-dashes',
            'tag with spaces',
            'Ümläüt',
            '日本語',
        ];

        foreach ($names as $name) {
            $this->tag->setName($name);
            $this->assertSame($name, $this->tag->getName());
        }
    }

    /**
     * Test object state consistency and independence
     */
    public function testObjectStateConsistency(): void
    {
        $firstTag = new Tag();
        $firstTag->setId(1)->setName('first');

        $secondTag = new Tag();
        $secondTag->setId(2)->setName('second');

        $this->assertSame(1, $firstTag->getId());
        $this->assertSame('first', $firstTag->getName());
        $this->assertSame(2, $secondTag->getId());
        $this->assertSame('second', $secondTag->getName());
    }
}
