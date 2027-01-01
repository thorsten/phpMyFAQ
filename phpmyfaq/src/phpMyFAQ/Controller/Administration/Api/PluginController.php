<?php

/**
 * The Admin Plugin Controller: lifecycle transitions and settings of plugins.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Controller\Administration\PluginController as PluginPageController;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Plugin\InstalledPlugin;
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
use phpMyFAQ\Plugin\PluginTransition;
use phpMyFAQ\Plugin\Refusal;
use phpMyFAQ\Plugin\RefusalAftermath;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Translation;
use stdClass;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

/**
 * Every answer is JSON: a transition runs plugin code, and whatever it throws is logged and
 * answered with a message, never with an error page. The texts in an answer can contain names
 * and paths taken from plugin.json; the page shows them as text.
 */
final class PluginController extends AbstractAdministrationApiController
{
    /** Longest value a text setting accepts, in characters. */
    private const int MAX_VALUE_LENGTH = 2048;

    /** A number as an input of type "number" sends it: no exponent, no blanks. */
    private const string NUMBER_PATTERN = '/^-?\d{1,18}(\.\d{1,18})?$/D';

    /** Control characters but tab, line feed and carriage return. */
    private const string CONTROL_CHARACTER_PATTERN = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/';

    public function __construct(
        private readonly PluginLifecycleActions $pluginLifecycle,
        private readonly PluginManager $pluginManager,
        private readonly PluginSettings $pluginSettings,
        private readonly PluginRepository $pluginRepository,
        private readonly PluginRootPath $rootPath,
    ) {
        parent::__construct();
    }

    /**
     * The three routes share the URL plugin/{transition} and differ in the transitions they accept:
     * each right of PluginTransition::permission() has its route, so the access attribute decides.
     *
     * @throws \Exception
     */
    #[Route(
        path: 'plugin/{transition}',
        name: 'admin.api.plugin.install',
        requirements: ['transition' => 'install|update'],
        methods: ['POST'],
    )]
    #[IsGranted(PermissionType::PLUGIN_INSTALL)]
    public function install(Request $request, string $transition): JsonResponse
    {
        return $this->transition($request, $transition);
    }

    /**
     * @throws \Exception
     */
    #[Route(
        path: 'plugin/{transition}',
        name: 'admin.api.plugin.activate',
        requirements: ['transition' => 'activate|deactivate'],
        methods: ['POST'],
    )]
    #[IsGranted(PermissionType::PLUGIN_ACTIVATE)]
    public function activate(Request $request, string $transition): JsonResponse
    {
        return $this->transition($request, $transition);
    }

    /**
     * @throws \Exception
     */
    #[Route(
        path: 'plugin/{transition}',
        name: 'admin.api.plugin.uninstall',
        requirements: ['transition' => 'uninstall'],
        methods: ['POST'],
    )]
    #[IsGranted(PermissionType::PLUGIN_UNINSTALL)]
    public function uninstall(Request $request, string $transition): JsonResponse
    {
        return $this->transition($request, $transition);
    }

    /**
     * @throws \Exception
     */
    private function transition(Request $request, string $transition): JsonResponse
    {
        $data = $this->decodeJsonObject($request) ?? new stdClass();

        $refused = $this->refuseUnlessValid($data);
        if ($refused instanceof JsonResponse) {
            return $refused;
        }

        $requested = PluginTransition::tryFrom($transition);
        if (!$requested instanceof PluginTransition) {
            return $this->answer([
                'error' => Translation::getString('msgPluginInvalidRequest'),
            ], Response::HTTP_BAD_REQUEST);
        }

        return $this->apply($requested, (string) $data->name);
    }

    /**
     * @throws \Exception
     */
    #[Route(path: 'plugin/settings', name: 'admin.api.plugin.settings', methods: ['POST'])]
    #[IsGranted(PermissionType::PLUGIN_SETTINGS)]
    public function saveSettings(Request $request): JsonResponse
    {
        $data = $this->decodeJsonObject($request) ?? new stdClass();

        $refused = $this->refuseUnlessValid($data);
        if ($refused instanceof JsonResponse) {
            return $refused;
        }

        // Only a loaded, that is an active, plugin has registrations.
        $registrations = $this->pluginManager->registrations()[(string) $data->name] ?? null;
        if (!$registrations instanceof PluginRegistrations) {
            return $this->answer([
                'error' => Translation::getString('msgPluginRefusedUnknown'),
            ], Response::HTTP_NOT_FOUND);
        }

        $values = ($data->values ?? null) instanceof stdClass ? $data->values : null;
        if ($values === null) {
            return $this->answer([
                'error' => Translation::getString('msgPluginInvalidRequest'),
            ], Response::HTTP_BAD_REQUEST);
        }

        /** @var array<string, mixed> $submitted JSON object keys are strings */
        $submitted = get_object_vars($values);
        $accepted = $this->acceptedValues($registrations, $submitted);
        if (is_string($accepted)) {
            return $this->answer([
                'error' => sprintf(Translation::getString('msgPluginSettingsInvalid'), $accepted),
            ], Response::HTTP_BAD_REQUEST);
        }

        // No transaction before phpMyFAQ 5.0: every value saved so far is a valid one, so a
        // failure in the middle leaves valid settings and is reported with the key that failed.
        $slug = $registrations->manifest->slug();
        foreach ($accepted as $key => $value) {
            if (!$this->pluginSettings->save($slug, $key, $value)) {
                return $this->answer([
                    'error' => sprintf(Translation::getString('msgPluginSettingsFailed'), $key),
                ], Response::HTTP_INTERNAL_SERVER_ERROR);
            }
        }

        return $this->answer(['success' => Translation::getString('msgPluginSettingsSaved')], Response::HTTP_OK);
    }

    /**
     * Every answer of this controller goes through here. Texts can come from plugin.json, file
     * names or exceptions of plugin code and may hold invalid UTF-8, which json_encode() refuses:
     * they are scrubbed, and an answer that still cannot be encoded becomes a 500, never an
     * exception after a transition that may already have changed the plugin.
     *
     * @param array<string, string> $payload
     */
    private function answer(array $payload, int $status): JsonResponse
    {
        try {
            return $this->json(self::scrubbed($payload), $status);
        } catch (Throwable $throwable) {
            $this->configuration->getLogger()->error('A plugin answer could not be encoded.', [
                'exception' => $throwable,
            ]);

            return new JsonResponse(['error' => mb_scrub(
                Translation::getString('msgPluginTransitionFailed'),
                encoding: 'UTF-8',
            )], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * @param array<string, string> $payload
     * @return array<string, string>
     */
    private static function scrubbed(array $payload): array
    {
        return array_map(static fn(string $value): string => mb_scrub($value, encoding: 'UTF-8'), $payload);
    }

    /**
     * The CSRF token and the plugin name every plugin request carries.
     */
    private function refuseUnlessValid(stdClass $data): ?JsonResponse
    {
        $csrfToken = is_string($data->csrf ?? null) ? $data->csrf : '';
        if (!Token::getInstance($this->session)->verifyToken(PluginPageController::CSRF_PAGE, $csrfToken)) {
            return $this->answer(['error' => Translation::getString('msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        if (!is_string($data->name ?? null) || preg_match(PluginManifest::NAME_PATTERN, $data->name) !== 1) {
            return $this->answer([
                'error' => Translation::getString('msgPluginInvalidName'),
            ], Response::HTTP_BAD_REQUEST);
        }

        return null;
    }

    /**
     * Runs the transition and reads the row of the plugin before and after it: a refused
     * transition may have changed the stored state anyway.
     */
    private function apply(PluginTransition $transition, string $name): JsonResponse
    {
        try {
            $before = $this->stored($name);
            // The reason is only stored by a deactivation; the other transitions ignore it.
            $outcome = $transition->apply(
                $this->pluginLifecycle,
                $name,
                Translation::getString('msgPluginDeactivatedByAdmin'),
            );
            $after = $this->stored($name);
        } catch (Throwable $throwable) {
            $this->configuration->getLogger()->error('A plugin transition in the administration failed.', [
                'plugin' => $name,
                'transition' => $transition->value,
                'exception' => $throwable,
            ]);

            return $this->answer([
                'error' => Translation::getString(
                    $throwable instanceof PluginRegistryUnreadable
                        ? 'msgPluginRegistryUnreadable'
                        : 'msgPluginTransitionFailed',
                ),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $refusal = $outcome->refusal();
        if (!$refusal instanceof Refusal) {
            return $this->answer(['success' => Translation::getString(self::doneKey($transition))], Response::HTTP_OK);
        }

        return $this->answer(
            [
                'error' => Translation::getString(self::refusalKey($refusal->step)),
                'detail' => $this->rootPath->shorten($refusal->detail),
                ...$this->stateAfter(RefusalAftermath::of($transition, $refusal, $before, $after), $after),
            ],
            $refusal->step === LifecycleStep::Unknown ? Response::HTTP_NOT_FOUND : Response::HTTP_CONFLICT,
        );
    }

    private function stored(string $name): InstalledPlugin|PluginRegistryUnreadable|null
    {
        try {
            return $this->pluginRepository->find($name);
        } catch (PluginRegistryUnreadable $pluginRegistryUnreadable) {
            return $pluginRegistryUnreadable;
        }
    }

    /**
     * @return array{state?: string} nothing when the refusal left the stored state as it was
     */
    private function stateAfter(
        RefusalAftermath $aftermath,
        InstalledPlugin|PluginRegistryUnreadable|null $after,
    ): array {
        $state = match ($aftermath) {
            RefusalAftermath::Unchanged => null,
            RefusalAftermath::StateUnknown => Translation::getString('msgPluginStateUnknown'),
            RefusalAftermath::DeactivatedWithoutHook => Translation::getString('msgPluginDeactivatedWithoutHook'),
            RefusalAftermath::UninstalledFilesLeft => Translation::getString('msgPluginUninstalledFilesLeft'),
            RefusalAftermath::StateChanged => $after instanceof InstalledPlugin
                ? sprintf(
                    Translation::getString('msgPluginStateNow'),
                    Translation::getString('msgPluginStatus' . $after->state->name),
                )
                : null,
        };

        return $state === null ? [] : ['state' => $state];
    }

    /**
     * Decides every submitted value before anything is written: one invalid value saves nothing.
     * Keys the plugin did not register are ignored, so no request reaches a key of another
     * plugin or of the core.
     *
     * @param array<string, mixed> $submitted
     * @return array<string, string>|string the values to store by key, or the key of the first invalid value
     */
    private function acceptedValues(PluginRegistrations $registrations, array $submitted): array|string
    {
        $accepted = [];
        foreach ($registrations->settings as $setting) {
            if (!array_key_exists($setting->key, $submitted)) {
                continue;
            }

            $value = self::validValue($setting, $submitted[$setting->key]);
            if ($value === null) {
                return $setting->key;
            }

            $accepted[$setting->key] = $value;
        }

        return $accepted;
    }

    /**
     * @return string|null the value as it is stored, or null when it does not fit the setting's type
     */
    private static function validValue(PluginSetting $setting, mixed $value): ?string
    {
        $text = match (true) {
            is_string($value) => $value,
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value) => (string) $value,
            default => null,
        };

        if (
            $text === null
            || mb_strlen($text) > self::MAX_VALUE_LENGTH
            || preg_match(self::CONTROL_CHARACTER_PATTERN, $text) === 1
        ) {
            return null;
        }

        return match ($setting->type) {
            PluginSettingType::Text => $text,
            PluginSettingType::Number => preg_match(self::NUMBER_PATTERN, $text) === 1 ? $text : null,
            PluginSettingType::Toggle => in_array($text, ['true', 'false'], strict: true) ? $text : null,
        };
    }

    private static function doneKey(PluginTransition $transition): string
    {
        return match ($transition) {
            PluginTransition::Install => 'msgPluginDoneInstall',
            PluginTransition::Activate => 'msgPluginDoneActivate',
            PluginTransition::Deactivate => 'msgPluginDoneDeactivate',
            PluginTransition::Update => 'msgPluginDoneUpdate',
            PluginTransition::Uninstall => 'msgPluginDoneUninstall',
        };
    }

    private static function refusalKey(LifecycleStep $step): string
    {
        return match ($step) {
            LifecycleStep::Integrity => 'msgPluginRefusedIntegrity',
            LifecycleStep::Compatibility => 'msgPluginRefusedCompatibility',
            LifecycleStep::Dependencies => 'msgPluginRefusedDependencies',
            LifecycleStep::Dependants => 'msgPluginRefusedDependants',
            LifecycleStep::Migrations => 'msgPluginRefusedMigrations',
            LifecycleStep::Permissions => 'msgPluginRefusedPermissions',
            LifecycleStep::Settings => 'msgPluginRefusedSettings',
            LifecycleStep::Hook => 'msgPluginRefusedHook',
            LifecycleStep::State => 'msgPluginRefusedState',
            LifecycleStep::Files => 'msgPluginRefusedFiles',
            LifecycleStep::Unknown => 'msgPluginRefusedUnknown',
        };
    }
}
