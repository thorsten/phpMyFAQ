<?php

namespace phpMyFAQ\Setup\Installation;

use phpMyFAQ\Configuration;
use phpMyFAQ\Enums\PermissionType;
use PHPUnit\Framework\TestCase;

class DefaultDataSeederTest extends TestCase
{
    private DefaultDataSeeder $seeder;

    protected function setUp(): void
    {
        $this->seeder = new DefaultDataSeeder();
    }

    public function testGetMainConfigReturnsNonEmptyArray(): void
    {
        $config = $this->seeder->getMainConfig();
        $this->assertNotEmpty($config);
        $this->assertGreaterThan(60, count($config));
    }

    public function testTheWidgetIsSeededDisabledWithAnEmptyAllowList(): void
    {
        $config = $this->seeder->getMainConfig();

        $this->assertSame('false', $config['widget.enabled']);
        $this->assertSame('', $config['widget.allowedOrigins']);
    }

    public function testGetMainConfigContainsRequiredKeys(): void
    {
        $config = $this->seeder->getMainConfig();
        $this->assertArrayHasKey('main.currentVersion', $config);
        $this->assertArrayHasKey('main.currentApiVersion', $config);
        $this->assertArrayHasKey('main.language', $config);
        $this->assertArrayHasKey('main.phpMyFAQToken', $config);
        $this->assertArrayHasKey('security.permLevel', $config);
        $this->assertArrayHasKey('spam.enableCaptchaCode', $config);
        $this->assertArrayHasKey('session.handler', $config);
        $this->assertArrayHasKey('session.redisDsn', $config);
        $this->assertArrayHasKey('storage.useRedisForConfiguration', $config);
        $this->assertArrayHasKey('storage.redisDsn', $config);
        $this->assertArrayHasKey('storage.redisPrefix', $config);
        $this->assertArrayHasKey('storage.redisConnectTimeout', $config);
    }

    public function testGetMainConfigHasDynamicValues(): void
    {
        $config = $this->seeder->getMainConfig();
        // currentVersion should be set to an actual version, not null
        $this->assertNotNull($config['main.currentVersion']);
        // phpMyFAQToken should be a hex string
        $this->assertNotNull($config['main.phpMyFAQToken']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $config['main.phpMyFAQToken']);
    }

    public function testGetMainConfigDisablesMailQueueByDefault(): void
    {
        $config = $this->seeder->getMainConfig();

        $this->assertSame('false', $config['mail.useQueue']);
    }

    public function testGetMainConfigSeedsSymfonySafeCachePrefix(): void
    {
        $config = $this->seeder->getMainConfig();

        $this->assertSame('pmf_cache_', $config['storage.cacheRedisPrefix']);
    }

    public function testApplyPersonalSettings(): void
    {
        $this->seeder->applyPersonalSettings('John Doe', 'john@example.com', 'de', 'medium');
        $config = $this->seeder->getMainConfig();

        $this->assertEquals('John Doe', $config['main.metaPublisher']);
        $this->assertEquals('john@example.com', $config['main.administrationMail']);
        $this->assertEquals('de', $config['main.language']);
        $this->assertEquals('medium', $config['security.permLevel']);
    }

    public function testSeedConfigAddsEveryMainConfigEntry(): void
    {
        $added = [];
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('add')
            ->willReturnCallback(static function (string $name, mixed $value) use (&$added): bool {
                $added[$name] = $value;

                return true;
            });

        $this->seeder->applyPersonalSettings('Jane Doe', 'jane@example.com', 'en', 'basic');
        $this->seeder->seedConfig($configuration);

        $this->assertSame($this->seeder->getMainConfig(), $added);
        $this->assertSame('jane@example.com', $added['main.administrationMail']);
    }

    public function testGetMainRightsReturnsNonEmptyArray(): void
    {
        $rights = $this->seeder->getMainRights();
        $this->assertNotEmpty($rights);
        $this->assertEquals(52, count($rights));
    }

    public function testGetMainRightsHasTheFourRightsToManagePlugins(): void
    {
        $names = array_column($this->seeder->getMainRights(), 'name');

        foreach ([
            PermissionType::PLUGIN_INSTALL,
            PermissionType::PLUGIN_ACTIVATE,
            PermissionType::PLUGIN_UNINSTALL,
            PermissionType::PLUGIN_SETTINGS,
        ] as $right) {
            $this->assertContains($right->value, $names);
        }
        $this->assertSame(array_unique($names), $names, 'A right is listed twice.');
    }

    public function testGetMainRightsHasCorrectStructure(): void
    {
        $rights = $this->seeder->getMainRights();
        foreach ($rights as $right) {
            $this->assertArrayHasKey('name', $right);
            $this->assertArrayHasKey('description', $right);
            $this->assertNotEmpty($right['name']);
            $this->assertNotEmpty($right['description']);
        }
    }

    public function testGetFormInputsReturnsCorrectCount(): void
    {
        $inputs = $this->seeder->getFormInputs();
        $this->assertCount(15, $inputs);
    }

    public function testGetFormInputsHasCorrectStructure(): void
    {
        $inputs = $this->seeder->getFormInputs();
        foreach ($inputs as $input) {
            $this->assertArrayHasKey('form_id', $input);
            $this->assertArrayHasKey('input_id', $input);
            $this->assertArrayHasKey('input_type', $input);
            $this->assertArrayHasKey('input_label', $input);
            $this->assertArrayHasKey('input_active', $input);
            $this->assertArrayHasKey('input_required', $input);
            $this->assertArrayHasKey('input_lang', $input);
        }
    }

    public function testGetFormInputsHasTwoForms(): void
    {
        $inputs = $this->seeder->getFormInputs();
        $formIds = array_unique(array_column($inputs, 'form_id'));
        $this->assertCount(2, $formIds);
        $this->assertContains(1, $formIds);
        $this->assertContains(2, $formIds);
    }

    /**
     * A robots.txt needs real line breaks, and a new installation gets the text an updated
     * one received from the 4.1.0-alpha migration.
     */
    public function testRobotsTextHasRealLineBreaksAndMatchesTheMigration(): void
    {
        $robotsText = new DefaultDataSeeder()->getMainConfig()['seo.contentRobotsText'];

        $this->assertStringNotContainsString('\n', $robotsText);
        $this->assertStringContainsString("User-agent: *\nDisallow: /admin/\n\nSitemap: /sitemap.xml", $robotsText);

        $configuration = $this->createStub(\phpMyFAQ\Configuration::class);
        $recorder = new \phpMyFAQ\Setup\Migration\Operations\OperationRecorder($configuration);
        new \phpMyFAQ\Setup\Migration\Versions\Migration410Alpha($configuration)->up($recorder);
        $operations = array_values($recorder->getOperationsByType('config_add'));

        $this->assertSame('seo.contentRobotsText', $operations[0]->getKey());
        $this->assertSame($operations[0]->getValue(), $robotsText);
    }
}
