<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use phpMyFAQ\Plugin\Testing\PluginTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * The bundled plugins live outside the measured source directory, so they are no coverage target.
 */
#[CoversNothing]
final class HelloWorldPluginTest extends PluginTestCase
{
    protected function manifestFile(): string
    {
        return PMF_ROOT_DIR . '/content/plugins/HelloWorld/plugin.json';
    }

    public function testTheManifestDeclaresOnlySubscribers(): void
    {
        $this->assertSame([PluginCapability::Subscribers], $this->manifest()->capabilities);
        $this->assertTrue($this->manifest()->supports('4.3.0'));
    }

    public function testItRegistersOneSubscriberAndNothingElse(): void
    {
        $registrations = $this->registrations();

        $this->assertCount(1, $registrations->subscribers);
        $this->assertSame([], $registrations->settings);
        $this->assertSame([], $registrations->stylesheets);
    }

    public function testTheTemplatePointGreets(): void
    {
        $this->assertSame('phpMyFAQ says World<br>', $this->triggerTemplatePoint('hello.world', 'World'));
    }

    public function testMarkupInTheDataIsEscaped(): void
    {
        $this->assertSame(
            'phpMyFAQ says &lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt; &amp; &apos;y&apos;<br>',
            $this->triggerTemplatePoint('hello.world', '<script>alert("x")</script> & \'y\''),
        );
    }

    public function testDataThatIsNoScalarRendersNothingAndDoesNotThrow(): void
    {
        $this->assertSame('', $this->triggerTemplatePoint('hello.world', ['<b>']));
        $this->assertSame('', $this->triggerTemplatePoint('hello.world', new \stdClass()));
        $this->assertSame('', $this->triggerTemplatePoint('hello.world', null));
    }

    public function testEveryFileOfThePluginIsListedInTheManifest(): void
    {
        $this->assertSame(['HelloWorldPlugin.php'], array_keys($this->manifest()->files));
    }
}
