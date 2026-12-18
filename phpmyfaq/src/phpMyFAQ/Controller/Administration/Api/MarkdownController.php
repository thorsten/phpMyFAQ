<?php

/**
 * The Admin Markdown Controller
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2023-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2023-10-25
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use Exception;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Exception\CommonMarkException;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\MarkdownConverter;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Filter;
use phpMyFAQ\Security\Attribute\IsGranted;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class MarkdownController extends AbstractAdministrationApiController
{
    /**
     * @throws CommonMarkException
     * @throws Exception
     */
    #[Route(path: 'content/markdown', name: 'admin.api.content.markdown', methods: ['POST'])]
    #[IsGranted(PermissionType::FAQ_EDIT)]
    public function renderMarkdown(Request $request): JsonResponse
    {
        $data = $this->decodeJsonObject($request);

        if ($data === null || !property_exists($data, 'text')) {
            throw new Exception('Invalid JSON data');
        }

        $answer = Filter::filterVar($data->text, FILTER_SANITIZE_SPECIAL_CHARS, '');

        $config = [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ];

        $environment = new Environment($config);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new GithubFlavoredMarkdownExtension());

        $markdownConverter = new MarkdownConverter($environment);

        return $this->json(['success' => $markdownConverter->convert($answer)->getContent()], Response::HTTP_OK);
    }
}
