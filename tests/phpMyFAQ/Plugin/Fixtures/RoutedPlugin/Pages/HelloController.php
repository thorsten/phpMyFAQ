<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\RoutedPlugin\Pages;

use phpMyFAQ\Security\Attribute\Authenticated;
use phpMyFAQ\Security\Attribute\PublicAccess;
use phpMyFAQ\Security\Attribute\SuperAdmin;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public routes of the routed plugin.
 */
final class HelloController
{
    #[Route(path: '/plugin/routed-plugin/hello', name: 'plugin.routed-plugin.hello', methods: ['GET'])]
    #[PublicAccess]
    public function hello(): Response
    {
        return new Response('hello');
    }

    #[Route(path: '/plugin/routed-plugin/members', name: 'plugin.routed-plugin.members', methods: ['GET'])]
    #[Authenticated]
    public function members(): Response
    {
        return new Response('members');
    }

    /** The admin prefix is not the public prefix. */
    #[Route(path: '/plugins/routed-plugin/hello', name: 'plugin.routed-plugin.admin-prefix', methods: ['GET'])]
    #[PublicAccess]
    public function adminPrefix(): Response
    {
        return new Response('adminPrefix');
    }

    #[Route(path: '/plugin/routed-plugin/super', name: 'plugin.routed-plugin.super', methods: ['GET'])]
    #[SuperAdmin]
    public function superAdmin(): Response
    {
        return new Response('superAdmin');
    }
}
