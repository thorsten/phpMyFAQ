<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Administration\AdminLog;
use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Plugin\LifecycleOutcome;
use phpMyFAQ\Plugin\LifecycleStep;
use phpMyFAQ\Plugin\PluginLifecycleActions;
use phpMyFAQ\Plugin\PluginManager;
use phpMyFAQ\Plugin\PluginManifest;
use phpMyFAQ\Plugin\PluginRegistrations;
use phpMyFAQ\Plugin\PluginRegistryUnreadable;
use phpMyFAQ\Plugin\PluginRepository;
use phpMyFAQ\Plugin\PluginRootPath;
use phpMyFAQ\Plugin\PluginSetting;
use phpMyFAQ\Plugin\PluginSettings;
use phpMyFAQ\Plugin\PluginSettingType;
use phpMyFAQ\Plugin\PluginState;
use phpMyFAQ\Plugin\PluginTransition;
use phpMyFAQ\Security\AccessControlTestTrait;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(PluginController::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginControllerTest extends TestCase
{
    use AccessControlTestTrait;
    use TestDatabaseTrait;

    private const string PAGE = 'plugin-management';

    private Configuration $configuration;

    private Session $session;

    protected function setUp(): void
    {
        parent::setUp();

        Token::resetInstanceForTests();
        Strings::init();
        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();

        $this->configuration = $this->createTestConfiguration();
        $this->session = new Session(new MockArraySessionStorage());
    }

    protected function tearDown(): void
    {
        Token::resetInstanceForTests();
        unset($_COOKIE['pmf-csrf-token-' . substr(md5(self::PAGE), 0, 10)]);

        parent::tearDown();
    }

    #[DataProvider('methodProvider')]
    public function testAGuestIsRefused(string $method): void
    {
        $this->expectException(UnauthorizedHttpException::class);

        $this->enforceAccessControl(
            $this->controller(),
            $method,
            $this->createGuestContainer(),
            $this->jsonRequest(['name' => 'Sample', 'csrf' => 'x']),
        );
    }

    #[DataProvider('methodProvider')]
    public function testAUserWithoutAnyRightIsRefused(string $method): void
    {
        $this->expectException(ForbiddenException::class);

        $this->enforceAccessControl(
            $this->controller(),
            $method,
            $this->container(superAdmin: false, rights: []),
            $this->jsonRequest(['name' => 'Sample', 'csrf' => 'x']),
        );
    }

    /**
     * The three transition routes and the settings route each name one right; the other three
     * do not open them.
     */
    #[DataProvider('routeProvider')]
    public function testAUserHoldingEveryOtherPluginRightIsRefused(string $method, PermissionType $right): void
    {
        $others = array_values(array_filter(
            self::pluginRights(),
            static fn(PermissionType $candidate): bool => $candidate !== $right,
        ));

        $this->expectException(ForbiddenException::class);

        $this->enforceAccessControl(
            $this->controller(),
            $method,
            $this->container(superAdmin: false, rights: $others),
            $this->jsonRequest(['name' => 'Sample', 'csrf' => 'x']),
        );
    }

    /**
     * No super admin flag is needed: the one right of the route is enough.
     */
    #[DataProvider('routeProvider')]
    public function testAUserHoldingOnlyTheRightOfTheRouteIsLetThrough(string $method, PermissionType $right): void
    {
        $this->enforceAccessControl(
            $this->controller(),
            $method,
            $this->container(superAdmin: false, rights: [$right]),
            $this->jsonRequest(['name' => 'Sample', 'csrf' => 'x']),
        );

        $this->addToAssertionCount(1);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function methodProvider(): iterable
    {
        foreach (self::routeProvider() as $name => [$method]) {
            yield $name => [$method];
        }
    }

    /**
     * @return iterable<string, array{string, PermissionType}>
     */
    public static function routeProvider(): iterable
    {
        yield 'install' => ['install', PermissionType::PLUGIN_INSTALL];
        yield 'activate' => ['activate', PermissionType::PLUGIN_ACTIVATE];
        yield 'uninstall' => ['uninstall', PermissionType::PLUGIN_UNINSTALL];
        yield 'settings' => ['saveSettings', PermissionType::PLUGIN_SETTINGS];
    }

    /**
     * @return list<PermissionType>
     */
    private static function pluginRights(): array
    {
        return [
            PermissionType::PLUGIN_INSTALL,
            PermissionType::PLUGIN_ACTIVATE,
            PermissionType::PLUGIN_UNINSTALL,
            PermissionType::PLUGIN_SETTINGS,
        ];
    }

    public function testAnInvalidCsrfTokenIsRefusedBeforeAnythingRuns(): void
    {
        $lifecycle = $this->createMock(PluginLifecycleActions::class);
        $lifecycle->expects($this->never())->method($this->anything());

        $response = $this->transition($this->controller($lifecycle), 
            $this->jsonRequest(['name' => 'Sample', 'csrf' => 'forged']),
            'install',
        );

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(['error' => 'You are not authorized.'], $this->payload($response));
    }

    /**
     * A body that is no JSON object carries no token: it is refused like a forged one, never
     * with an exception.
     */
    public function testABodyThatIsNoJsonObjectIsRefusedWithoutAnException(): void
    {
        $lifecycle = $this->createMock(PluginLifecycleActions::class);
        $lifecycle->expects($this->never())->method($this->anything());

        $response = $this->transition($this->controller($lifecycle), 
            new Request([], [], [], [], [], [], '{"name": "Sample", '),
            'install',
        );

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    #[DataProvider('invalidNameProvider')]
    public function testAnInvalidPluginNameIsRefusedBeforeAnythingRuns(mixed $name): void
    {
        $lifecycle = $this->createMock(PluginLifecycleActions::class);
        $lifecycle->expects($this->never())->method($this->anything());

        $response = $this->transition($this->controller($lifecycle), 
            $this->jsonRequest(['name' => $name, 'csrf' => $this->validToken()]),
            'install',
        );

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(['error' => 'The plugin name is not valid.'], $this->payload($response));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidNameProvider(): iterable
    {
        yield 'missing' => [null];
        yield 'empty' => [''];
        yield 'traversal' => ['../Sample'];
        yield 'path' => ['Sample/Other'];
        yield 'lower case' => ['sample'];
        yield 'array' => [['Sample']];
        yield 'number' => [42];
        yield 'too long' => [str_repeat('A', 65)];
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function transitionProvider(): iterable
    {
        yield 'install' => ['install', 'install', 'The plugin was installed.'];
        yield 'activate' => ['activate', 'activate', 'The plugin was activated.'];
        yield 'deactivate' => ['deactivate', 'deactivate', 'The plugin was deactivated.'];
        yield 'update' => ['update', 'update', 'The plugin was updated.'];
        yield 'uninstall' => ['uninstall', 'uninstall', 'The plugin was uninstalled.'];
    }

    #[DataProvider('transitionProvider')]
    public function testATransitionCallsItsLifecycleOperationOnce(
        string $transition,
        string $method,
        string $message,
    ): void {
        $lifecycle = $this->createMock(PluginLifecycleActions::class);
        $lifecycle
            ->expects($this->once())
            ->method($method)
            ->with('Sample')
            ->willReturn(LifecycleOutcome::done());

        $response = $this->transition($this->controller($lifecycle), 
            $this->jsonRequest(['name' => 'Sample', 'csrf' => $this->validToken()]),
            $transition,
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(['success' => $message], $this->payload($response));
    }

    public function testDeactivatingStoresWhoDidIt(): void
    {
        $lifecycle = $this->createMock(PluginLifecycleActions::class);
        $lifecycle
            ->expects($this->once())
            ->method('deactivate')
            ->with('Sample', 'Deactivated by an administrator.')
            ->willReturn(LifecycleOutcome::done());

        $this->transition($this->controller($lifecycle), 
            $this->jsonRequest(['name' => 'Sample', 'csrf' => $this->validToken()]),
            'deactivate',
        );
    }

    /**
     * @return iterable<string, array{LifecycleStep, int, string}>
     */
    public static function refusalProvider(): iterable
    {
        $conflict = Response::HTTP_CONFLICT;

        yield 'integrity' => [
            LifecycleStep::Integrity,
            $conflict,
            'The plugin files do not match the hashes in plugin.json.',
        ];
        yield 'compatibility' => [
            LifecycleStep::Compatibility,
            $conflict,
            'The plugin does not support this phpMyFAQ version.',
        ];
        yield 'dependencies' => [
            LifecycleStep::Dependencies,
            $conflict,
            'A plugin this plugin requires is missing or not active.',
        ];
        yield 'dependants' => [LifecycleStep::Dependants, $conflict, 'Another installed plugin requires this plugin.'];
        yield 'migrations' => [LifecycleStep::Migrations, $conflict, 'A database migration of the plugin failed.'];
        yield 'permissions' => [
            LifecycleStep::Permissions,
            $conflict,
            'The permissions of the plugin could not be written.',
        ];
        yield 'settings' => [LifecycleStep::Settings, $conflict, 'The settings of the plugin could not be removed.'];
        yield 'hook' => [LifecycleStep::Hook, $conflict, 'The plugin reported an error.'];
        yield 'state' => [
            LifecycleStep::State,
            $conflict,
            'The state of the plugin does not allow this, or it could not be saved.',
        ];
        yield 'files' => [LifecycleStep::Files, $conflict, 'The plugin files could not be removed.'];
        yield 'unknown' => [LifecycleStep::Unknown, Response::HTTP_NOT_FOUND, 'This plugin does not exist.'];
    }

    #[DataProvider('refusalProvider')]
    public function testARefusalBecomesATranslatedErrorWithTheDetail(
        LifecycleStep $step,
        int $status,
        string $message,
    ): void {
        $lifecycle = $this->createStub(PluginLifecycleActions::class);
        $lifecycle->method('install')->willReturn(LifecycleOutcome::refused($step, 'detail of the step'));

        $response = $this->transition($this->controller($lifecycle), 
            $this->jsonRequest(['name' => 'Sample', 'csrf' => $this->validToken()]),
            'install',
        );

        self::assertSame($status, $response->getStatusCode());
        self::assertSame(['error' => $message, 'detail' => 'detail of the step'], $this->payload($response));
    }

    public function testEveryLifecycleStepHasAMessage(): void
    {
        $covered = array_map(
            static fn(array $row): LifecycleStep => $row[0],
            array_values(iterator_to_array(self::refusalProvider())),
        );

        self::assertSame(LifecycleStep::cases(), $covered);
    }

    /**
     * A refused deactivation at the hook still leaves the plugin deactivated: the answer says so.
     */
    public function testARefusedDeactivationThatSwitchedThePluginOffSaysTheHookDidNotRun(): void
    {
        $repository = $this->repositoryWith('Sample', PluginState::Active);
        $lifecycle = $this->createStub(PluginLifecycleActions::class);
        $lifecycle
            ->method('deactivate')
            ->willReturnCallback(static function () use ($repository): LifecycleOutcome {
                $repository->changeState('Sample', PluginState::Deactivated, 'Deactivated by an administrator.');

                return LifecycleOutcome::refused(LifecycleStep::Hook, 'deactivate() threw.');
            });

        $response = $this->transition($this->controller($lifecycle, repository: $repository), 
            $this->jsonRequest(['name' => 'Sample', 'csrf' => $this->validToken()]),
            'deactivate',
        );

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        self::assertSame([
            'error' => 'The plugin reported an error.',
            'detail' => 'deactivate() threw.',
            'state' => 'The plugin is deactivated, but its deactivation code did not run.',
        ], $this->payload($response));
    }

    public function testARefusedUpdateThatSwitchedThePluginOffNamesTheNewState(): void
    {
        $repository = $this->repositoryWith('Sample', PluginState::Active);
        $lifecycle = $this->createStub(PluginLifecycleActions::class);
        $lifecycle
            ->method('update')
            ->willReturnCallback(static function () use ($repository): LifecycleOutcome {
                $repository->changeState('Sample', PluginState::Deactivated, 'Updating.');

                return LifecycleOutcome::refused(LifecycleStep::Migrations, 'A migration failed.');
            });

        $payload = $this->payload($this->transition($this->controller($lifecycle, repository: $repository), 
            $this->jsonRequest(['name' => 'Sample', 'csrf' => $this->validToken()]),
            'update',
        ));

        self::assertSame('The plugin is now: Deactivated', $payload['state']);
    }

    /**
     * An uninstallation refused at the files step removed the plugin from the database; its
     * directory has to be removed by hand. The detail names it relative to the installation.
     */
    public function testAnUninstallRefusedAtTheFilesSaysToRemoveTheDirectoryByHand(): void
    {
        $repository = $this->repositoryWith('Sample', PluginState::Deactivated);
        $lifecycle = $this->createStub(PluginLifecycleActions::class);
        $lifecycle
            ->method('uninstall')
            ->willReturnCallback(static function () use ($repository): LifecycleOutcome {
                $repository->remove('Sample');

                return LifecycleOutcome::refused(LifecycleStep::Files, sprintf(
                    'Plugin "Sample" is uninstalled, but its directory was not removed: %s/Sample is not writable',
                    PMF_CONTENT_DIR . '/plugins',
                ));
            });

        $response = $this->transition($this->controller($lifecycle, repository: $repository), 
            $this->jsonRequest(['name' => 'Sample', 'csrf' => $this->validToken()]),
            'uninstall',
        );

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        self::assertSame([
            'error' => 'The plugin files could not be removed.',
            'detail' => 'Plugin "Sample" is uninstalled, but its directory was not removed: content/plugins/Sample is not writable',
            'state' => 'The plugin is uninstalled, but its directory was not removed. Remove the directory by hand.',
        ], $this->payload($response));
    }

    /**
     * A file name or an exception message with invalid UTF-8 must not cost the administrator the
     * answer: a refused uninstall can already have deactivated the plugin.
     */
    public function testARefusalDetailWithInvalidUtf8IsAnsweredWithTheScrubbedDetailAndTheState(): void
    {
        $repository = $this->repositoryWith('Sample', PluginState::Active);
        $detail = "The file \"\xff\xfe.php\" is not listed in plugin.json.";
        $lifecycle = $this->createStub(PluginLifecycleActions::class);
        $lifecycle
            ->method('uninstall')
            ->willReturnCallback(static function () use ($repository, $detail): LifecycleOutcome {
                $repository->changeState('Sample', PluginState::Deactivated, 'Uninstalling.');

                return LifecycleOutcome::refused(LifecycleStep::Integrity, $detail);
            });

        $response = $this->transition($this->controller($lifecycle, repository: $repository), 
            $this->jsonRequest(['name' => 'Sample', 'csrf' => $this->validToken()]),
            'uninstall',
        );

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        self::assertSame([
            'error' => 'The plugin files do not match the hashes in plugin.json.',
            'detail' => mb_scrub($detail, 'UTF-8'),
            'state' => 'The plugin is now: Deactivated',
        ], $this->payload($response));
    }

    /**
     * @return iterable<string, array{\Throwable, string}>
     */
    public static function throwableProvider(): iterable
    {
        yield 'unreadable registry' => [
            new PluginRegistryUnreadable('SELECT on faqplugins failed'),
            'The list of installed plugins could not be read (table faqplugins). If phpMyFAQ was just updated, run the database update; otherwise check the error log.',
        ];
        yield 'error' => [new \TypeError('boom'), 'The plugin could not be handled. The error log has the details.'];
    }

    /**
     * The lifecycle manager never throws; whatever stands in for it must not turn the answer
     * into an error page with a stack trace either.
     */
    #[DataProvider('throwableProvider')]
    public function testAThrownErrorBecomesAJsonAnswer(\Throwable $throwable, string $message): void
    {
        $lifecycle = $this->createStub(PluginLifecycleActions::class);
        $lifecycle->method('activate')->willThrowException($throwable);

        $response = $this->transition($this->controller($lifecycle), 
            $this->jsonRequest(['name' => 'Sample', 'csrf' => $this->validToken()]),
            'activate',
        );

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertSame(['error' => $message], $this->payload($response));
    }

    public function testSettingsAreSavedUnderThePrefixedKey(): void
    {
        $response = $this->controller(registrations: $this->registrations())->saveSettings($this->jsonRequest([
            'name' => 'ReadingTime',
            'csrf' => $this->validToken(),
            'values' => ['wordsPerMinute' => '250', 'label' => 'min', 'showIcon' => 'false'],
        ]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(['success' => 'The plugin settings were saved.'], $this->payload($response));
        self::assertSame('250', $this->settings()->get('reading-time', 'wordsPerMinute'));
        self::assertSame('min', $this->settings()->get('reading-time', 'label'));
        self::assertSame('false', $this->settings()->get('reading-time', 'showIcon'));
        self::assertSame('plugin.reading-time.label', PluginSettings::storageKey('reading-time', 'label'));
    }

    public function testASettingThatCannotBeStoredIsReportedWithItsKeyAndNothingIsClaimedAsSaved(): void
    {
        $failing = $this->createStub(Configuration::class);
        $failing->method('get')->willReturn(null);
        $failing->method('add')->willReturn(false);

        $response = $this->controller(registrations: $this->registrations(), settings: new PluginSettings($failing))
            ->saveSettings($this->jsonRequest([
                'name' => 'ReadingTime',
                'csrf' => $this->validToken(),
                'values' => ['label' => 'min'],
            ]));

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertArrayHasKey('error', $this->payload($response));
        self::assertStringContainsString('label', $this->payload($response)['error']);
        self::assertArrayNotHasKey('success', $this->payload($response));
    }

    public function testASettingThatExistsIsUpdatedNotDuplicated(): void
    {
        self::assertTrue($this->settings()->save('reading-time', 'label', 'old'));

        $this->controller(registrations: $this->registrations())->saveSettings($this->jsonRequest([
            'name' => 'ReadingTime',
            'csrf' => $this->validToken(),
            'values' => ['label' => 'new'],
        ]));

        self::assertSame('new', $this->settings()->get('reading-time', 'label'));
    }

    public function testAKeyThePluginDidNotRegisterIsIgnored(): void
    {
        $response = $this->controller(registrations: $this->registrations())->saveSettings($this->jsonRequest([
            'name' => 'ReadingTime',
            'csrf' => $this->validToken(),
            'values' => ['label' => 'min', 'main.referenceURL' => 'https://evil.example', '../x' => '1'],
        ]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertNull($this->settings()->get('reading-time', 'main.referenceURL'));
        self::assertNull($this->settings()->get('reading-time', '../x'));
        self::assertNotSame('https://evil.example', $this->configuration->get('main.referenceURL'));
    }

    /**
     * The plugin name of the request selects the registrations; a key of another plugin or of
     * the core never reaches the store, also not spelled with its full storage key.
     */
    public function testARequestCannotWriteASettingOfAnotherPluginOrOfTheCore(): void
    {
        $registrations = [...$this->registrations(), 'Other' => $this->otherRegistrations()];
        $this->settings()->save('other', 'label', 'untouched');
        $referenceUrl = $this->configuration->get('main.referenceURL');

        $response = $this->controller(registrations: $registrations)->saveSettings($this->jsonRequest([
            'name' => 'ReadingTime',
            'csrf' => $this->validToken(),
            'values' => [
                'label' => 'mine',
                'plugin.other.label' => 'hijacked',
                'other.label' => 'hijacked',
                'main.referenceURL' => 'https://evil.example',
                'plugin.reading-time.label' => 'twice',
            ],
        ]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('mine', $this->settings()->get('reading-time', 'label'));
        self::assertSame('untouched', $this->settings()->get('other', 'label'));
        self::assertSame($referenceUrl, $this->configuration->get('main.referenceURL'));
        self::assertNull($this->configuration->get('plugin.reading-time.plugin.other.label'));
        self::assertNull($this->configuration->get('plugin.reading-time.main.referenceURL'));
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function invalidValueProvider(): iterable
    {
        yield 'number that is text' => ['wordsPerMinute', 'fast'];
        yield 'empty number' => ['wordsPerMinute', ''];
        yield 'number with an exponent' => ['wordsPerMinute', '1e9'];
        yield 'toggle that is not true or false' => ['showIcon', 'yes'];
        yield 'array instead of text' => ['label', ['a']];
        yield 'object instead of text' => ['label', ['key' => 'value']];
        yield 'text that is too long' => ['label', str_repeat('a', 2049)];
        yield 'text with a control character' => ['label', "min\x00read"];
    }

    #[DataProvider('invalidValueProvider')]
    public function testAnInvalidValueSavesNothing(string $key, mixed $value): void
    {
        $response = $this->controller(registrations: $this->registrations())->saveSettings($this->jsonRequest([
            'name' => 'ReadingTime',
            'csrf' => $this->validToken(),
            'values' => ['label' => 'would be saved', $key => $value],
        ]));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(['error' => sprintf('The value of "%s" is not valid.', $key)], $this->payload($response));
        foreach (['wordsPerMinute', 'label', 'showIcon'] as $registered) {
            self::assertNull($this->settings()->get('reading-time', $registered), $registered);
        }
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidValuesProvider(): iterable
    {
        yield 'missing' => [null];
        yield 'list' => [['250']];
        yield 'text' => ['label=min'];
    }

    #[DataProvider('invalidValuesProvider')]
    public function testValuesThatAreNoObjectAreRefused(mixed $values): void
    {
        $response = $this->controller(registrations: $this->registrations())->saveSettings($this->jsonRequest([
            'name' => 'ReadingTime',
            'csrf' => $this->validToken(),
            'values' => $values,
        ]));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(['error' => 'The request is not valid.'], $this->payload($response));
    }

    public function testSettingsOfAPluginThatIsNotActiveAreNotFound(): void
    {
        $response = $this->controller()->saveSettings($this->jsonRequest([
            'name' => 'ReadingTime',
            'csrf' => $this->validToken(),
            'values' => ['label' => 'min'],
        ]));

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame(['error' => 'This plugin does not exist.'], $this->payload($response));
    }

    public function testSettingsWithAnInvalidCsrfTokenAreRefused(): void
    {
        $response = $this->controller(registrations: $this->registrations())->saveSettings($this->jsonRequest([
            'name' => 'ReadingTime',
            'csrf' => 'forged',
            'values' => ['label' => 'min'],
        ]));

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertNull($this->settings()->get('reading-time', 'label'));
    }

    /**
     * The route that owns the transition: the three routes share the URL plugin/{transition}.
     */
    private function transition(PluginController $controller, Request $request, string $transition): JsonResponse
    {
        return match (PluginTransition::from($transition)->permission()) {
            PermissionType::PLUGIN_INSTALL => $controller->install($request, $transition),
            PermissionType::PLUGIN_ACTIVATE => $controller->activate($request, $transition),
            default => $controller->uninstall($request, $transition),
        };
    }

    /**
     * What the plugin manager returns for the loaded, that is the active, plugins.
     *
     * @return array<string, PluginRegistrations>
     */
    private function registrations(): array
    {
        return [
            'ReadingTime' => new PluginRegistrations(
                manifest: PluginManifest::fromArray([
                    'name' => 'ReadingTime',
                    'version' => '2.0.0',
                    'phpmyfaq' => '>=4.3',
                    'entry' => 'phpMyFAQ\\Plugin\\ReadingTime\\ReadingTimePlugin',
                    'capabilities' => ['settings'],
                ], '/srv/plugins/ReadingTime'),
                settings: [
                    new PluginSetting('wordsPerMinute', '200', 'msgPluginName', PluginSettingType::Number),
                    new PluginSetting('label', 'min read', 'msgPluginAuthor'),
                    new PluginSetting('showIcon', 'true', 'msgPluginVersion', PluginSettingType::Toggle),
                ],
            ),
        ];
    }

    private function otherRegistrations(): PluginRegistrations
    {
        return new PluginRegistrations(
            manifest: PluginManifest::fromArray([
                'name' => 'Other',
                'version' => '1.0.0',
                'phpmyfaq' => '>=4.3',
                'entry' => 'phpMyFAQ\\Plugin\\Other\\OtherPlugin',
                'capabilities' => ['settings'],
            ], '/srv/plugins/Other'),
            settings: [new PluginSetting('label', 'other', 'msgPluginAuthor')],
        );
    }

    private function settings(): PluginSettings
    {
        return new PluginSettings($this->configuration);
    }

    private function repositoryWith(string $name, PluginState $state): PluginRepository
    {
        $repository = new PluginRepository($this->configuration);
        $repository->add($name, '1.0.0', str_repeat('a', 64));
        $repository->changeState($name, $state);

        return $repository;
    }

    /**
     * @param array<string, PluginRegistrations> $registrations
     */
    private function controller(
        ?PluginLifecycleActions $lifecycle = null,
        array $registrations = [],
        ?PluginRepository $repository = null,
        ?PluginSettings $settings = null,
    ): PluginController {
        $pluginManager = $this->createStub(PluginManager::class);
        $pluginManager->method('registrations')->willReturn($registrations);

        $controller = new PluginController(
            $lifecycle ?? $this->createStub(PluginLifecycleActions::class),
            $pluginManager,
            $settings ?? $this->settings(),
            $repository ?? new PluginRepository($this->configuration),
            new PluginRootPath(PMF_CONTENT_DIR . '/plugins'),
        );
        $controller->setContainer($this->container(superAdmin: true));

        return $controller;
    }

    /**
     * @param list<PermissionType>|null $rights the rights the user holds; null: every right
     */
    private function container(bool $superAdmin, ?array $rights = null): ContainerInterface
    {
        $permission = $this->createStub(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(static fn(int $userId, string $right): bool => $rights === null || in_array(
                $right,
                array_map(static fn(PermissionType $held): string => $held->value, $rights),
                true,
            ));

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(true);
        $currentUser->method('isSuperAdmin')->willReturn($superAdmin);
        $currentUser->method('getUserId')->willReturn(42);

        $adminLog = $this->createStub(AdminLog::class);

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(fn(string $id): ?object => match ($id) {
                'phpmyfaq.configuration' => $this->configuration,
                'phpmyfaq.user.current_user' => $currentUser,
                'session' => $this->session,
                'phpmyfaq.admin.admin-log' => $adminLog,
                default => null,
            });

        return $container;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function jsonRequest(array $body): Request
    {
        return new Request([], [], [], [], [], [], json_encode($body, JSON_THROW_ON_ERROR));
    }

    private function validToken(): string
    {
        Token::resetInstanceForTests();
        $token = Token::getInstance($this->session)->getTokenString(self::PAGE);
        $_COOKIE['pmf-csrf-token-' . substr(md5(self::PAGE), 0, 10)] = $token;

        return $token;
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Response $response): array
    {
        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
