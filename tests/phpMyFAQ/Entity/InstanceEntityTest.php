<?php

namespace phpMyFAQ\Entity;

use PHPUnit\Framework\TestCase;

class InstanceEntityTest extends TestCase
{
    private InstanceEntity $instanceEntity;

    protected function setUp(): void
    {
        $this->instanceEntity = new InstanceEntity();
    }

    public function testInstanceEntityInstantiation(): void
    {
        $this->assertInstanceOf(InstanceEntity::class, $this->instanceEntity);
    }

    public function testUrlGetterAndSetter(): void
    {
        $url = 'https://www.example.com';
        $result = $this->instanceEntity->setUrl($url);

        $this->assertInstanceOf(InstanceEntity::class, $result); // Test fluent interface
        $this->assertSame($url, $this->instanceEntity->getUrl());
    }

    public function testInstanceGetterAndSetter(): void
    {
        $instance = 'my-instance';
        $result = $this->instanceEntity->setInstance($instance);

        $this->assertInstanceOf(InstanceEntity::class, $result); // Test fluent interface
        $this->assertSame($instance, $this->instanceEntity->getInstance());
    }

    public function testCommentGetterAndSetter(): void
    {
        $comment = 'This is a comment.';
        $result = $this->instanceEntity->setComment($comment);

        $this->assertInstanceOf(InstanceEntity::class, $result); // Test fluent interface
        $this->assertSame($comment, $this->instanceEntity->getComment());
    }

    /**
     * Test fluent interface with method chaining
     */
    public function testFluentInterface(): void
    {
        $result = $this->instanceEntity
            ->setUrl('https://faq.example.org')
            ->setInstance('production')
            ->setComment('Primary instance');

        $this->assertInstanceOf(InstanceEntity::class, $result);
        $this->assertSame('https://faq.example.org', $this->instanceEntity->getUrl());
        $this->assertSame('production', $this->instanceEntity->getInstance());
        $this->assertSame('Primary instance', $this->instanceEntity->getComment());
    }

    public function testEmptyStringValues(): void
    {
        $this->instanceEntity->setUrl('')->setInstance('')->setComment('');

        $this->assertSame('', $this->instanceEntity->getUrl());
        $this->assertSame('', $this->instanceEntity->getInstance());
        $this->assertSame('', $this->instanceEntity->getComment());
    }

    /**
     * Test values containing special characters
     */
    public function testSpecialCharacterValues(): void
    {
        $url = 'https://example.com/path?query=1&value=äöü';
        $instance = 'instance-#1_ÄÖÜ';
        $comment = "Multi-line\ncomment with \"quotes\" & <tags>";

        $this->instanceEntity->setUrl($url)->setInstance($instance)->setComment($comment);

        $this->assertSame($url, $this->instanceEntity->getUrl());
        $this->assertSame($instance, $this->instanceEntity->getInstance());
        $this->assertSame($comment, $this->instanceEntity->getComment());
    }

    /**
     * Test object state independence between instances
     */
    public function testObjectStateIndependence(): void
    {
        $first = new InstanceEntity();
        $first->setInstance('first');

        $second = new InstanceEntity();
        $second->setInstance('second');

        $this->assertSame('first', $first->getInstance());
        $this->assertSame('second', $second->getInstance());
    }
}
