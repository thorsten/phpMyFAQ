<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use phpMyFAQ\Administration\AdminLog;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Enums\AdminLogType;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\User;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(AdminLoggedPluginLifecycle::class)]
#[UsesNamespace('phpMyFAQ')]
final class AdminLoggedPluginLifecycleTest extends TestCase
{
    use TestDatabaseTrait;

    private Configuration $configuration;

    private PluginRepository $repository;

    private User $actor;

    private TestHandler $applicationLog;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configuration = $this->createTestConfiguration();
        $this->repository = new PluginRepository($this->configuration);
        $this->actor = $this->createStub(User::class);
        $this->applicationLog = new TestHandler();
    }

    /**
     * @return iterable<string, array{string, AdminLogType}>
     */
    public static function transitionProvider(): iterable
    {
        yield 'install' => ['install', AdminLogType::PLUGIN_INSTALL];
        yield 'activate' => ['activate', AdminLogType::PLUGIN_ACTIVATE];
        yield 'deactivate' => ['deactivate', AdminLogType::PLUGIN_DEACTIVATE];
        yield 'update' => ['update', AdminLogType::PLUGIN_UPDATE];
        yield 'uninstall' => ['uninstall', AdminLogType::PLUGIN_UNINSTALL];
    }

    #[DataProvider('transitionProvider')]
    public function testEveryTransitionIsForwardedOnceAndLoggedWithTheActor(string $method, AdminLogType $type): void
    {
        $this->repository->add('Sample', '1.0.0', 'hash');

        $inner = $this->createMock(PluginLifecycleActions::class);
        $inner->expects($this->once())->method($method)->with('Sample')->willReturn(LifecycleOutcome::done());

        $adminLog = $this->createMock(AdminLog::class);
        $adminLog
            ->expects($this->once())
            ->method('log')
            ->with($this->actor, $type->value . ':Sample version=1.0.0->1.0.0 outcome=done')
            ->willReturn(true);

        $outcome = $this->lifecycle($inner, $adminLog)->{$method}('Sample');

        self::assertTrue($outcome->succeeded());
    }

    public function testAnInstallLogsThatThereWasNoVersionBefore(): void
    {
        $inner = $this->createStub(PluginLifecycleActions::class);
        $inner
            ->method('install')
            ->willReturnCallback(function (string $name): LifecycleOutcome {
                $this->repository->add($name, '2.0.0', 'hash');

                return LifecycleOutcome::done();
            });

        $adminLog = $this->createMock(AdminLog::class);
        $adminLog
            ->expects($this->once())
            ->method('log')
            ->with($this->actor, 'plugin-install:Sample version=-->2.0.0 outcome=done');

        $this->lifecycle($inner, $adminLog)->install('Sample');
    }

    public function testAnUpdateLogsBothVersions(): void
    {
        $this->repository->add('Sample', '1.0.0', 'hash');

        $inner = $this->createStub(PluginLifecycleActions::class);
        $inner
            ->method('update')
            ->willReturnCallback(function (string $name): LifecycleOutcome {
                $this->repository->changeVersion($name, '1.1.0', 'hash2');

                return LifecycleOutcome::done();
            });

        $adminLog = $this->createMock(AdminLog::class);
        $adminLog
            ->expects($this->once())
            ->method('log')
            ->with($this->actor, 'plugin-update:Sample version=1.0.0->1.1.0 outcome=done');

        $this->lifecycle($inner, $adminLog)->update('Sample');
    }

    public function testAnUninstallLogsThatNoVersionIsLeft(): void
    {
        $this->repository->add('Sample', '1.0.0', 'hash');

        $inner = $this->createStub(PluginLifecycleActions::class);
        $inner
            ->method('uninstall')
            ->willReturnCallback(function (string $name): LifecycleOutcome {
                $this->repository->remove($name);

                return LifecycleOutcome::done();
            });

        $adminLog = $this->createMock(AdminLog::class);
        $adminLog
            ->expects($this->once())
            ->method('log')
            ->with($this->actor, 'plugin-uninstall:Sample version=1.0.0->- outcome=done');

        $this->lifecycle($inner, $adminLog)->uninstall('Sample');
    }

    public function testARefusalIsLoggedWithItsStepAndReturnedUnchanged(): void
    {
        $refused = LifecycleOutcome::refused(LifecycleStep::Integrity, 'The file "a.css" does not match its hash.');
        $inner = $this->createStub(PluginLifecycleActions::class);
        $inner->method('activate')->willReturn($refused);

        $adminLog = $this->createMock(AdminLog::class);
        $adminLog
            ->expects($this->once())
            ->method('log')
            ->with($this->actor, 'plugin-activate:Sample version=-->- outcome=refused:integrity');

        self::assertSame($refused, $this->lifecycle($inner, $adminLog)->activate('Sample'));
    }

    public function testTheDeactivationReasonIsForwarded(): void
    {
        $inner = $this->createMock(PluginLifecycleActions::class);
        $inner
            ->expects($this->once())
            ->method('deactivate')
            ->with('Sample', 'Deactivated by an administrator.')
            ->willReturn(LifecycleOutcome::done());

        $this->lifecycle($inner, $this->createStub(AdminLog::class))->deactivate(
            'Sample',
            'Deactivated by an administrator.',
        );
    }

    /**
     * The transition already happened: a log that cannot be written must not turn it into a failure.
     */
    public function testAFailingAdminLogDoesNotChangeTheOutcomeAndIsRecordedInTheApplicationLog(): void
    {
        $inner = $this->createStub(PluginLifecycleActions::class);
        $inner->method('activate')->willReturn(LifecycleOutcome::done());

        $adminLog = $this->createStub(AdminLog::class);
        $adminLog->method('log')->willThrowException(new RuntimeException('log table is locked'));

        self::assertTrue($this->lifecycle($inner, $adminLog)->activate('Sample')->succeeded());

        self::assertTrue($this->applicationLog->hasErrorThatContains(
            'plugin-activate:Sample version=-->- outcome=done',
        ));
        self::assertTrue($this->applicationLog->hasErrorThatContains('could not be written'));
    }

    public function testAnAdminLogThatDeclinesTheEntryIsNotAnError(): void
    {
        $inner = $this->createStub(PluginLifecycleActions::class);
        $inner->method('activate')->willReturn(LifecycleOutcome::done());

        $adminLog = $this->createStub(AdminLog::class);
        $adminLog->method('log')->willReturn(false);

        self::assertTrue($this->lifecycle($inner, $adminLog)->activate('Sample')->succeeded());
        self::assertSame([], $this->applicationLog->getRecords());
    }

    public function testAnUnreadableRegistryLogsAnUnknownVersionAndKeepsTheOutcome(): void
    {
        $this->configuration->getDb()->query('DROP TABLE ' . Database::getTablePrefix() . 'faqplugins');

        $inner = $this->createStub(PluginLifecycleActions::class);
        $inner->method('update')->willReturn(LifecycleOutcome::done());

        $adminLog = $this->createMock(AdminLog::class);
        $adminLog
            ->expects($this->once())
            ->method('log')
            ->with($this->actor, 'plugin-update:Sample version=-->- outcome=done');

        self::assertTrue($this->lifecycle($inner, $adminLog)->update('Sample')->succeeded());
    }

    #[DataProvider('transitionProvider')]
    public function testAnInvalidNameIsNeverWrittenToTheLogButStillForwarded(string $method, AdminLogType $type): void
    {
        $name = "../x\n<script>";
        $refused = LifecycleOutcome::refused(LifecycleStep::Unknown, 'No such plugin.');

        $inner = $this->createMock(PluginLifecycleActions::class);
        $inner->expects($this->once())->method($method)->with($name)->willReturn($refused);

        $adminLog = $this->createMock(AdminLog::class);
        $adminLog
            ->expects($this->once())
            ->method('log')
            ->with($this->actor, $type->value . ':(invalid name) version=-->- outcome=refused:unknown-plugin');

        self::assertSame($refused, $this->lifecycle($inner, $adminLog)->{$method}($name));
    }

    #[DataProvider('transitionProvider')]
    public function testAnExceptionFromTheInnerCallIsLoggedAsFailedAndRethrownUnchanged(
        string $method,
        AdminLogType $type,
    ): void {
        $exception = new PluginRegistryUnreadable('secret /var/www/path');
        $inner = $this->createMock(PluginLifecycleActions::class);
        $inner->expects($this->once())->method($method)->willThrowException($exception);

        $adminLog = $this->createMock(AdminLog::class);
        $adminLog
            ->expects($this->once())
            ->method('log')
            ->with($this->actor, $this->callback(static function (string $text) use ($type): bool {
                self::assertSame($type->value . ':Sample version=-->- outcome=failed:PluginRegistryUnreadable', $text);
                return true;
            }));

        try {
            $this->lifecycle($inner, $adminLog)->{$method}('Sample');
            self::fail('The exception must reach the caller.');
        } catch (PluginRegistryUnreadable $caught) {
            self::assertSame($exception, $caught);
        }
    }

    public function testTheExceptionMessageIsNeverWrittenToTheAdminLog(): void
    {
        $inner = $this->createStub(PluginLifecycleActions::class);
        $inner->method('activate')->willThrowException(new RuntimeException('secret /var/www/path'));

        $adminLog = $this->createMock(AdminLog::class);
        $adminLog
            ->expects($this->once())
            ->method('log')
            ->with($this->actor, $this->logicalNot($this->stringContains('secret')));

        $this->expectException(RuntimeException::class);
        $this->lifecycle($inner, $adminLog)->activate('Sample');
    }

    public function testAFailingAdminLogNeverReplacesTheExceptionOfTheInnerCall(): void
    {
        $exception = new RuntimeException('inner failed');
        $inner = $this->createStub(PluginLifecycleActions::class);
        $inner->method('update')->willThrowException($exception);

        $adminLog = $this->createStub(AdminLog::class);
        $adminLog->method('log')->willThrowException(new RuntimeException('log table is locked'));

        try {
            $this->lifecycle($inner, $adminLog)->update('Sample');
            self::fail('The exception must reach the caller.');
        } catch (RuntimeException $caught) {
            self::assertSame($exception, $caught);
        }

        self::assertTrue($this->applicationLog->hasErrorThatContains(
            'plugin-update:Sample version=-->- outcome=failed:RuntimeException',
        ));
    }

    private function lifecycle(PluginLifecycleActions $inner, AdminLog $adminLog): AdminLoggedPluginLifecycle
    {
        return new AdminLoggedPluginLifecycle(
            $inner,
            $this->repository,
            $adminLog,
            $this->actor,
            new Logger('plugin-test', [$this->applicationLog]),
        );
    }
}
