<?php

namespace phpMyFAQ\Queue\Runner;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(PostResponseCapability::class)]
class PostResponseCapabilityTest extends TestCase
{
    /**
     * @return array<string, array{list<string>, bool}>
     */
    public static function environments(): array
    {
        return [
            'php-fpm' => [['fastcgi_finish_request'], true],
            'litespeed' => [['litespeed_finish_request'], true],
            'frankenphp alias' => [['fastcgi_finish_request'], true],
            'frankenphp native only' => [['frankenphp_finish_request'], false],
            'mod_php' => [[], false],
        ];
    }

    /**
     * @param list<string> $available
     */
    #[DataProvider('environments')]
    public function testDetectsWhetherTheConnectionCanBeClosedEarly(array $available, bool $expected): void
    {
        $capability = new PostResponseCapability(static fn(string $function): bool => in_array(
            $function,
            $available,
            strict: true,
        ));

        $this->assertSame($expected, $capability->isAvailable());
    }
}
