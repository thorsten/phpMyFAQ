<?php

/**
 * News archive Controller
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

use phpMyFAQ\Core\Exception;
use phpMyFAQ\CustomPage\NewsList;
use phpMyFAQ\Filter;
use phpMyFAQ\Pagination;
use phpMyFAQ\Pagination\UrlConfig;
use phpMyFAQ\Security\Attribute\PublicAccess;
use phpMyFAQ\Translation;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Error\LoaderError;

final class NewsArchiveController extends AbstractFrontController
{
    private const int ITEMS_PER_PAGE = 10;

    public function __construct(
        private readonly NewsList $newsList,
    ) {
        parent::__construct();
    }

    /**
     * Lists all visible news pages, newest first, ten per page.
     *
     * @throws Exception|LoaderError|\Exception
     */
    #[Route(path: '/news.html', name: 'public.news.archive', methods: ['GET'])]
    #[PublicAccess]
    public function index(Request $request): Response
    {
        $page = max(1, (int) Filter::filterVar($request->query->get(key: 'page'), FILTER_VALIDATE_INT, 1));
        $total = $this->newsList->total();

        $pagination = new Pagination(
            baseUrl: sprintf('%snews.html?page=%d', $this->configuration->getDefaultUrl(), $page),
            total: $total,
            perPage: self::ITEMS_PER_PAGE,
            urlConfig: new UrlConfig(pageParamName: 'page'),
        );

        return $this->render('news-archive.twig', [
            ...$this->getHeader($request),
            'msgNewsHeader' => Translation::get(key: 'newsArchive'),
            'msgNewsArchiveEmpty' => Translation::get(key: 'msgNewsArchiveEmpty'),
            'newsList' => $this->newsList->page(self::ITEMS_PER_PAGE, ($page - 1) * self::ITEMS_PER_PAGE),
            'pagination' => $total > self::ITEMS_PER_PAGE ? $pagination->render() : '',
        ]);
    }
}
