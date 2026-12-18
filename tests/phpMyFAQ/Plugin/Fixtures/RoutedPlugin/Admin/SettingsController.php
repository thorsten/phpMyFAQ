<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\RoutedPlugin\Admin;

use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Plugin\PluginPermission;
use phpMyFAQ\Security\Attribute\Authenticated;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Security\Attribute\IsGrantedAny;
use phpMyFAQ\Security\Attribute\PublicAccess;
use phpMyFAQ\Security\Attribute\SuperAdmin;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Admin routes a plugin may add, and routes it may not. Every refused route names its rule.
 */
final class SettingsController
{
    #[Route(path: '/plugins/routed-plugin/settings', name: 'plugin.routed-plugin.settings', methods: ['GET'])]
    #[IsGranted(new PluginPermission('routed-plugin', 'manage'))]
    public function settings(): Response
    {
        return new Response('settings');
    }

    #[Route(path: '/plugins/routed-plugin', name: 'plugin.routed-plugin.home', methods: ['GET'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT, new PluginPermission('routed-plugin', 'manage'))]
    public function home(): Response
    {
        return new Response('home');
    }

    #[Route(
        path: '/plugins/routed-plugin/files/{anything}',
        name: 'plugin.routed-plugin.files',
        requirements: ['anything' => '.+'],
        methods: ['GET'],
    )]
    #[IsGrantedAny(PermissionType::CONFIGURATION_EDIT, new PluginPermission('routed-plugin', 'manage'))]
    public function files(string $anything): Response
    {
        return new Response('files:' . $anything);
    }

    /** A priority cannot move a plugin route before the core routes. */
    #[Route(path: '/plugins/routed-plugin/first', name: 'plugin.routed-plugin.first', methods: ['POST'], priority: 100)]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function first(): Response
    {
        return new Response('first');
    }

    /** Wrong name: pretends to be a core route. */
    #[Route(path: '/plugins/routed-plugin/hijack', name: 'admin.configuration.plugins', methods: ['GET'])]
    #[IsGranted(new PluginPermission('routed-plugin', 'manage'))]
    public function wrongName(): Response
    {
        return new Response('wrongName');
    }

    /** No name at all. */
    #[Route(path: '/plugins/routed-plugin/unnamed', methods: ['GET'])]
    #[IsGranted(new PluginPermission('routed-plugin', 'manage'))]
    public function unnamed(): Response
    {
        return new Response('unnamed');
    }

    /** A name with characters outside the allowed set. */
    #[Route(path: '/plugins/routed-plugin/spaced', name: 'plugin.routed-plugin.a b', methods: ['GET'])]
    #[IsGranted(new PluginPermission('routed-plugin', 'manage'))]
    public function spacedName(): Response
    {
        return new Response('spacedName');
    }

    /** The name of the settings route again. */
    #[Route(path: '/plugins/routed-plugin/again', name: 'plugin.routed-plugin.settings', methods: ['GET'])]
    #[IsGranted(new PluginPermission('routed-plugin', 'manage'))]
    public function duplicateName(): Response
    {
        return new Response('duplicateName');
    }

    /** Wrong path: shadows a core path. */
    #[Route(path: '/configuration', name: 'plugin.routed-plugin.shadow', methods: ['GET'])]
    #[IsGranted(new PluginPermission('routed-plugin', 'manage'))]
    public function wrongPath(): Response
    {
        return new Response('wrongPath');
    }

    #[Route(path: '/admin/plugins/routed-plugin/x', name: 'plugin.routed-plugin.admin-path', methods: ['GET'])]
    #[IsGranted(new PluginPermission('routed-plugin', 'manage'))]
    public function adminPath(): Response
    {
        return new Response('adminPath');
    }

    #[Route(path: '/api/plugins/routed-plugin/x', name: 'plugin.routed-plugin.api-path', methods: ['GET'])]
    #[IsGranted(new PluginPermission('routed-plugin', 'manage'))]
    public function apiPath(): Response
    {
        return new Response('apiPath');
    }

    #[Route(path: '/', name: 'plugin.routed-plugin.root', methods: ['GET'])]
    #[IsGranted(new PluginPermission('routed-plugin', 'manage'))]
    public function root(): Response
    {
        return new Response('root');
    }

    /** A catch-all outside the prefix. */
    #[Route(path: '/{anything}', name: 'plugin.routed-plugin.everything', requirements: ['anything' => '.+'])]
    #[IsGranted(new PluginPermission('routed-plugin', 'manage'))]
    public function everything(): Response
    {
        return new Response('everything');
    }

    /** Wrong path: the prefix of another plugin. */
    #[Route(path: '/plugins/other-plugin/page', name: 'plugin.routed-plugin.foreign', methods: ['GET'])]
    #[IsGranted(new PluginPermission('routed-plugin', 'manage'))]
    public function foreignPrefix(): Response
    {
        return new Response('foreignPrefix');
    }

    /** Wrong path: the prefix of a plugin whose name starts with this one. */
    #[Route(path: '/plugins/routed-plugin-pro/page', name: 'plugin.routed-plugin.glued', methods: ['GET'])]
    #[IsGranted(new PluginPermission('routed-plugin', 'manage'))]
    public function gluedPrefix(): Response
    {
        return new Response('gluedPrefix');
    }

    #[Route(path: '/plugins/routed-plugin/../configuration', name: 'plugin.routed-plugin.dots', methods: ['GET'])]
    #[IsGranted(new PluginPermission('routed-plugin', 'manage'))]
    public function dotSegment(): Response
    {
        return new Response('dotSegment');
    }

    #[Route(path: '/plugins/routed-plugin//x', name: 'plugin.routed-plugin.empty-segment', methods: ['GET'])]
    #[IsGranted(new PluginPermission('routed-plugin', 'manage'))]
    public function emptySegment(): Response
    {
        return new Response('emptySegment');
    }

    #[Route(
        path: '/plugins/routed-plugin/host',
        name: 'plugin.routed-plugin.host',
        host: 'evil.example',
        methods: ['GET'],
    )]
    #[IsGranted(new PluginPermission('routed-plugin', 'manage'))]
    public function host(): Response
    {
        return new Response('host');
    }

    #[Route(
        path: '/plugins/routed-plugin/schemes',
        name: 'plugin.routed-plugin.schemes',
        methods: ['GET'],
        schemes: ['https'],
    )]
    #[IsGranted(new PluginPermission('routed-plugin', 'manage'))]
    public function schemes(): Response
    {
        return new Response('schemes');
    }

    #[Route(
        path: '/plugins/routed-plugin/condition',
        name: 'plugin.routed-plugin.condition',
        methods: ['GET'],
        condition: "request.headers.get('X-Plugin') == 'yes'",
    )]
    #[IsGranted(new PluginPermission('routed-plugin', 'manage'))]
    public function condition(): Response
    {
        return new Response('condition');
    }

    #[Route(
        path: '/plugins/routed-plugin/controller',
        name: 'plugin.routed-plugin.controller-default',
        defaults: ['_controller' => 'phpMyFAQ\Controller\Administration\ConfigurationController::index'],
        methods: ['GET'],
    )]
    #[IsGranted(new PluginPermission('routed-plugin', 'manage'))]
    public function controllerDefault(): Response
    {
        return new Response('controllerDefault');
    }

    #[Route(path: '/plugins/routed-plugin/locale', name: 'plugin.routed-plugin.locale', methods: ['GET'], locale: 'de')]
    #[IsGranted(new PluginPermission('routed-plugin', 'manage'))]
    public function locale(): Response
    {
        return new Response('locale');
    }

    /** A placeholder named like a reserved attribute would let the URL choose the controller. */
    #[Route(path: '/plugins/routed-plugin/run/{_controller}', name: 'plugin.routed-plugin.run', methods: ['GET'])]
    #[IsGranted(new PluginPermission('routed-plugin', 'manage'))]
    public function controllerPlaceholder(): Response
    {
        return new Response('controllerPlaceholder');
    }

    #[Route(
        path: '/plugins/routed-plugin/compiler',
        name: 'plugin.routed-plugin.compiler',
        options: ['compiler_class' => SettingsController::class],
        methods: ['GET'],
    )]
    #[IsGranted(new PluginPermission('routed-plugin', 'manage'))]
    public function compilerOption(): Response
    {
        return new Response('compilerOption');
    }

    #[Route(
        path: '/plugins/routed-plugin/array-default',
        name: 'plugin.routed-plugin.array-default',
        defaults: ['page' => [1, 2]],
        methods: ['GET'],
    )]
    #[IsGranted(new PluginPermission('routed-plugin', 'manage'))]
    public function arrayDefault(): Response
    {
        return new Response('arrayDefault');
    }

    #[Route(
        path: '/plugins/routed-plugin/broken-requirement/{x}',
        name: 'plugin.routed-plugin.broken-requirement',
        requirements: ['x' => '('],
        methods: ['GET'],
    )]
    #[IsGranted(new PluginPermission('routed-plugin', 'manage'))]
    public function brokenRequirement(): Response
    {
        return new Response('brokenRequirement');
    }

    /** A public route under the admin entry point. */
    #[Route(path: '/plugins/routed-plugin/open', name: 'plugin.routed-plugin.open', methods: ['GET'])]
    #[PublicAccess]
    public function publicInAdmin(): Response
    {
        return new Response('publicInAdmin');
    }

    #[Route(path: '/plugins/routed-plugin/foreign-right', name: 'plugin.routed-plugin.foreign-right')]
    #[IsGranted(new PluginPermission('other-plugin', 'manage'))]
    public function foreignRight(): Response
    {
        return new Response('foreignRight');
    }

    #[Route(path: '/plugins/routed-plugin/unregistered-right', name: 'plugin.routed-plugin.unregistered-right')]
    #[IsGranted(new PluginPermission('routed-plugin', 'unknown'))]
    public function unregisteredRight(): Response
    {
        return new Response('unregisteredRight');
    }

    #[Route(path: '/plugins/routed-plugin/undeclared', name: 'plugin.routed-plugin.undeclared', methods: ['GET'])]
    public function undeclared(): Response
    {
        return new Response('undeclared');
    }

    #[Route(path: '/plugins/routed-plugin/twice', name: 'plugin.routed-plugin.twice', methods: ['GET'])]
    #[IsGranted(new PluginPermission('routed-plugin', 'manage'))]
    #[Authenticated]
    public function declaredTwice(): Response
    {
        return new Response('declaredTwice');
    }

    /** The attribute names a class that does not exist: instantiating it throws an Error. */
    #[Route(path: MissingRoutes::PATH, name: 'plugin.routed-plugin.broken-attribute', methods: ['GET'])]
    #[IsGranted(new PluginPermission('routed-plugin', 'manage'))]
    public function brokenAttribute(): Response
    {
        return new Response('brokenAttribute');
    }

    /** No route: a public method without #[Route] is no route. */
    public function helper(): string
    {
        return 'helper';
    }

    #[Route(path: '/plugins/routed-plugin/super', name: 'plugin.routed-plugin.super', methods: ['GET'])]
    #[SuperAdmin]
    public function superAdmin(): Response
    {
        return new Response('superAdmin');
    }
}
