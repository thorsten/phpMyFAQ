<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\RoutedPlugin\Admin;

use phpMyFAQ\Plugin\PluginPermission;
use phpMyFAQ\Security\Attribute\IsGranted;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A controller that fails while it is instantiated.
 */
final class BrokenController
{
    public function __construct()
    {
        throw new RuntimeException('Plugin secret at /srv/secret/path');
    }

    #[Route(path: '/plugins/routed-plugin/broken', name: 'plugin.routed-plugin.broken', methods: ['GET'])]
    #[IsGranted(new PluginPermission('routed-plugin', 'manage'))]
    public function broken(): Response
    {
        return new Response('broken');
    }
}
