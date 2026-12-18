<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\AcceptanceCompanion\Controller;

use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Security\Attribute\PublicAccess;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class CompanionController extends AbstractController
{
    #[Route(path: '/plugin/acceptance-companion/ping', name: 'plugin.acceptance-companion.ping', methods: ['GET'])]
    #[PublicAccess]
    public function ping(): Response
    {
        return new Response('companion');
    }
}
