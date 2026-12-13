<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(PluginCatalogue::class)]
#[CoversClass(PluginCatalogueEntry::class)]
#[CoversClass(PluginStatus::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginCatalogueTest extends TestCase
{
    use PluginFixtures;
    use TestDatabaseTrait;

    public function testEveryDirectoryAndEveryRowIsListedOnceWithItsStatus(): void
    {
        $repository = new PluginRepository($this->createTestConfiguration());
        $suffix = bin2hex(random_bytes(4));
        $names = [
            'active' => 'Aa' . $suffix,
            'available' => 'Bb' . $suffix,
            'deactivated' => 'Cc' . $suffix,
            'installed' => 'Dd' . $suffix,
            'invalid' => 'Ee' . $suffix,
            'missing' => 'Ff' . $suffix,
            'v1' => 'Gg' . $suffix,
        ];
        foreach (['active', 'available', 'deactivated', 'installed'] as $key) {
            $this->writePlugin($names[$key], ['version' => '1.2.3', 'author' => 'Author of ' . $key]);
        }
        mkdir($this->pluginRoot . '/' . $names['invalid']);
        file_put_contents($this->pluginRoot . '/' . $names['invalid'] . '/plugin.json', '[]');
        mkdir($this->pluginRoot . '/' . $names['v1']);
        foreach (['active', 'deactivated', 'installed', 'missing'] as $key) {
            $repository->add($names[$key], '1.0.0', str_repeat('a', 64));
        }
        $repository->changeState($names['active'], PluginState::Active);
        $repository->changeState($names['deactivated'], PluginState::Deactivated, 'Requires phpMyFAQ >=9.0');

        $entries = new PluginCatalogue(new PluginDiscovery($this->pluginRoot), $repository)->entries();

        $this->assertSame(array_values($names), array_map(
            static fn(PluginCatalogueEntry $entry): string => $entry->name,
            $entries,
        ));
        $this->assertSame(
            [
                PluginStatus::Active,
                PluginStatus::Available,
                PluginStatus::Deactivated,
                PluginStatus::Installed,
                PluginStatus::Invalid,
                PluginStatus::MissingFiles,
                PluginStatus::NeedsMigration,
            ],
            array_map(static fn(PluginCatalogueEntry $entry): PluginStatus => $entry->status, $entries),
        );

        [$active, $available, $deactivated, , $invalid, $missing, $v1] = $entries;
        $this->assertSame('1.2.3', $active->version());
        $this->assertSame('Author of active', $active->manifest?->author);
        $this->assertSame(PluginState::Active, $active->installed?->state);
        $this->assertNull($available->installed);
        $this->assertSame('Requires phpMyFAQ >=9.0', $deactivated->problem);
        $this->assertNull($invalid->manifest);
        $this->assertStringContainsString('JSON object', $invalid->problem);
        $this->assertSame('1.0.0', $missing->version());
        $this->assertNull($missing->manifest);
        $this->assertSame('', $v1->version());
    }

    public function testAnEmptyInstallationHasNoEntries(): void
    {
        $catalogue = new PluginCatalogue(
            new PluginDiscovery($this->pluginRoot),
            new PluginRepository($this->createTestConfiguration()),
        );

        $this->assertSame([], $catalogue->entries());
    }
}
