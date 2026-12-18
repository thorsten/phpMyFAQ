<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\RoutedPlugin\AdminApi;

use phpMyFAQ\Plugin\PluginPermission;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Security\Attribute\PublicAccess;
use phpMyFAQ\Security\Attribute\SuperAdmin;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Admin API routes of the routed plugin.
 */
final class StatusController
{
    #[Route(path: '/plugins/routed-plugin/status', name: 'plugin.routed-plugin.admin-api.status', methods: ['GET'])]
    #[IsGranted(new PluginPermission('routed-plugin', 'manage'))]
    public function status(): Response
    {
        return new JsonResponse(['status' => 'ok']);
    }

    /** A public route under the admin API entry point. */
    #[Route(path: '/plugins/routed-plugin/open', name: 'plugin.routed-plugin.admin-api.open', methods: ['GET'])]
    #[PublicAccess]
    public function open(): Response
    {
        return new JsonResponse(['open' => true]);
    }

    #[Route(path: '/plugins/routed-plugin/super', name: 'plugin.routed-plugin.admin-api.super', methods: ['GET'])]
    #[SuperAdmin]
    public function superAdmin(): Response
    {
        return new Response('superAdmin');
    }
}
