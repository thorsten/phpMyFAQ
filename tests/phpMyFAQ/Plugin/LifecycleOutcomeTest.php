<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(LifecycleOutcome::class)]
#[CoversClass(Refusal::class)]
#[CoversClass(LifecycleStep::class)]
#[CoversClass(IntegrityResult::class)]
#[CoversClass(ManifestPresenceCheck::class)]
#[UsesNamespace('phpMyFAQ')]
final class LifecycleOutcomeTest extends TestCase
{
    public function testADoneOutcomeHasNoRefusal(): void
    {
        $outcome = LifecycleOutcome::done();

        $this->assertTrue($outcome->succeeded());
        $this->assertNull($outcome->refusal());
    }

    public function testARefusedOutcomeNamesTheStepAndTheDetail(): void
    {
        $outcome = LifecycleOutcome::refused(LifecycleStep::Migrations, 'Migration "1.0.0" failed.');

        $this->assertFalse($outcome->succeeded());
        $this->assertSame(LifecycleStep::Migrations, $outcome->refusal()?->step);
        $this->assertSame('Migration "1.0.0" failed.', $outcome->refusal()?->detail);
    }

    public function testAnIntegrityResultIsIntactOrListsItsViolations(): void
    {
        $this->assertTrue(IntegrityResult::intact()->passed());
        $this->assertSame([], IntegrityResult::intact()->violations());

        $violated = IntegrityResult::violated('a.php was modified', 'b.php is not listed');
        $this->assertFalse($violated->passed());
        $this->assertSame(['a.php was modified', 'b.php is not listed'], $violated->violations());
    }

    public function testThePresenceCheckOnlyAsksForTheManifestAndTheEntryFile(): void
    {
        $root = sys_get_temp_dir() . '/pmf-presence-' . bin2hex(random_bytes(6));
        mkdir($root . '/ReadingTime', 0o777, true);
        $manifest = PluginManifest::fromArray([
            'name' => 'ReadingTime',
            'version' => '2.0.0',
            'phpmyfaq' => '>=4.3',
            'entry' => 'phpMyFAQ\\Plugin\\ReadingTime\\ReadingTimePlugin',
        ], $root . '/ReadingTime');
        $check = new ManifestPresenceCheck();

        try {
            $this->assertSame(
                ['plugin.json is missing', 'ReadingTimePlugin.php is missing'],
                $check->verify($manifest)->violations(),
            );

            file_put_contents($root . '/ReadingTime/plugin.json', '{}');
            file_put_contents($root . '/ReadingTime/ReadingTimePlugin.php', '<?php');

            $this->assertTrue($check->verify($manifest)->passed());
        } finally {
            new Filesystem()->remove($root);
        }
    }
}
