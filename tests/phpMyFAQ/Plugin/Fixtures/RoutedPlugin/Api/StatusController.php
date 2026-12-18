<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\RoutedPlugin\Api;

use phpMyFAQ\Plugin\PluginPermission;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Security\Attribute\SuperAdmin;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * API routes of the routed plugin.
 */
final class StatusController
{
    #[Route(path: '/plugin/routed-plugin/status', name: 'plugin.routed-plugin.api.status', methods: ['GET'])]
    #[IsGranted(new PluginPermission('routed-plugin', 'manage'))]
    public function status(): Response
    {
        return new JsonResponse(['status' => 'ok']);
    }

    #[Route(path: '/plugin/routed-plugin/super', name: 'plugin.routed-plugin.api.super', methods: ['GET'])]
    #[SuperAdmin]
    public function superAdmin(): Response
    {
        return new Response('superAdmin');
    }
}
