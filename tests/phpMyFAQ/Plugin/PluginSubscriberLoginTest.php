<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use Monolog\Handler\TestHandler;
use phpMyFAQ\Configuration;
use phpMyFAQ\Event\DispatchSites\DispatchSiteTestCase;
use phpMyFAQ\Strings;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use ReflectionProperty;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

#[CoversClass(CurrentUser::class)]
#[CoversClass(PluginSubscriberWiring::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginSubscriberLoginTest extends DispatchSiteTestCase
{
    use PluginRegistrationsTestTrait;

    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        parent::setUp();

        Strings::init();
        $this->configuration->set('security.loginWithEmailAddress', false);

        // The recorder of the parent is replaced by the dispatcher a request would build
        $config = new ReflectionProperty(Configuration::class, 'config');
        $values = $config->getValue($this->configuration);
        unset($values['core.domainEventDispatcher']);
        $values['core.pluginManager'] = $this->pluginManagerWith($this->throwingSubscriberOnLogin());
        $config->setValue($this->configuration, $values);
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }

        parent::tearDown();
    }

    private function throwingSubscriberOnLogin(): PluginRegistrations
    {
        $subscriber = new class implements EventSubscriberInterface {
            public static function getSubscribedEvents(): array
            {
                return ['user.logged_in' => 'onLogin'];
            }

            public function onLogin(object $event): void
            {
                echo 'output of a plugin in the middle of a login';

                throw new \TypeError('login subscriber exploded');
            }
        };

        return new PluginRegistrations(
            manifest: $this->manifest('LoginProbe', PluginCapability::Subscribers),
            subscribers: [$subscriber],
        );
    }

    public function testAPluginSubscriberThatThrowsOnLoginDoesNotChangeTheLoginResult(): void
    {
        $log = new TestHandler();
        $this->configuration->getLogger()->pushHandler($log);
        $currentUser = new CurrentUser($this->configuration);

        ob_start();
        $loggedIn = $currentUser->login('admin', 'password');
        $printed = (string) ob_get_clean();

        $this->assertTrue($loggedIn);
        $this->assertSame('', $printed);
        $this->assertTrue($currentUser->isLoggedIn());
        $this->assertTrue($log->hasErrorThatContains('A domain event listener failed.'), 'The subscriber must have run.');
    }
}
