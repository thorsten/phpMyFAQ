<?php

/**
 * The Captcha Image Controller
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2024-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2024-03-12
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend\Api;

use phpMyFAQ\Captcha\BuiltinCaptcha;
use phpMyFAQ\Captcha\CaptchaInterface;
use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Security\Attribute\PublicAccess;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class CaptchaController extends AbstractController
{
    public function __construct(
        private readonly CaptchaInterface $captcha,
    ) {
        parent::__construct();
    }

    /**
     * @throws \JsonException|\Exception
     */
    #[Route(path: 'captcha', name: 'api.private.captcha', methods: ['GET'])]
    #[PublicAccess]
    public function renderImage(): Response
    {
        if (!$this->captcha instanceof BuiltinCaptcha) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        $response = new Response();
        $response->setStatusCode(Response::HTTP_OK);
        $response->headers->set('Content-Type', 'image/jpeg');

        // Set image content
        $response->setContent($this->captcha->getCaptchaImage());

        return $response;
    }
}
