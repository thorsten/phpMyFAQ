<?php

/**
 * News redirect Controller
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
 * @since     2026-12-14
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend;

use DateTime;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\CustomPage;
use phpMyFAQ\Security\Attribute\PublicAccess;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Error\LoaderError;

final class NewsRedirectController extends AbstractFrontController
{
    public function __construct(
        private readonly CustomPage $customPage,
    ) {
        parent::__construct();
    }

    /**
     * Sends an old news URL (/news/{newsId}/{newsLang}/{slug}.html) permanently to the custom page that
     * replaced the news entry. The slug of the old URL plays no part.
     *
     * @throws Exception|LoaderError|\Exception
     */
    #[Route(
        path: '/news/{newsId}/{newsLang}/{slug}.html',
        name: 'public.news',
        requirements: ['newsId' => '\d+', 'newsLang' => '[a-z\-_]+'],
        methods: ['GET'],
    )]
    #[PublicAccess]
    public function redirectToPage(Request $request): Response
    {
        $newsId = (int) $request->attributes->get('newsId', 0);
        $newsLang = (string) $request->attributes->get('newsLang', '');

        $page = $this->customPage->getByLegacyNewsId($newsId, $newsLang);

        if ($page === null || !$page->isVisibleAt(new DateTime())) {
            return $this->render(
                '404.twig',
                [
                    ...$this->getHeader($request),
                ],
                new Response(status: Response::HTTP_NOT_FOUND),
            );
        }

        return new RedirectResponse(
            $this->configuration->getDefaultUrl() . 'page/' . $page->getSlug() . '.html',
            Response::HTTP_MOVED_PERMANENTLY,
        );
    }
}
