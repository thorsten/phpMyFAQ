<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\AcceptanceFixture\Controller;

use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Plugin\PluginSettings;
use phpMyFAQ\Security\Attribute\PublicAccess;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class PingController extends AbstractController
{
    #[Route(path: '/plugin/acceptance-fixture/ping', name: 'plugin.acceptance-fixture.ping', methods: ['GET'])]
    #[PublicAccess]
    public function ping(): Response
    {
        $greeting = new PluginSettings($this->configuration)->get('acceptance-fixture', 'greeting');

        return $this->render('@plugin_acceptance-fixture/ping.twig', ['greeting' => $greeting ?? '']);
    }
}
