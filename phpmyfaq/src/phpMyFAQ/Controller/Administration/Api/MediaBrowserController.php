<?php

/**
 * The Administration Media Browser Controller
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
 * @since     2024-12-28
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use DateTime;
use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Filter;
use phpMyFAQ\Instance\ImageDirectoryResolver;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Translation;
use phpMyFAQ\Utils;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Error\LoaderError;

final class MediaBrowserController extends AbstractController
{
    /**
     * @throws LoaderError
     * @throws Exception
     */
    #[Route(path: 'admin/api/media-browser', name: 'admin.api.media.browser', methods: ['POST'])]
    public function index(Request $request): JsonResponse|Response
    {
        $this->userHasPermission(PermissionType::FAQ_EDIT);

        $allowedExtensions = ['png', 'gif', 'jpg', 'jpeg', 'mov', 'mpg', 'mp4', 'ogg', 'wmv', 'avi', 'webm'];

        if (!is_dir(PMF_CONTENT_DIR . '/user/images')) {
            return $this->json(['error' => sprintf(
                Translation::get(key: 'ad_dir_missing'),
                '/images',
            )], Response::HTTP_BAD_REQUEST);
        }

        // Client instances of a multisite installation only see and delete their own files,
        // otherwise all instances would share one media store.
        $instanceConfigDir = ImageDirectoryResolver::currentInstanceConfigDir();
        $imagesDir = ImageDirectoryResolver::directory(PMF_CONTENT_DIR, $instanceConfigDir);
        $clientDirectoriesRoot = str_replace('\\', '/', ImageDirectoryResolver::clientDirectoriesRoot(PMF_CONTENT_DIR));

        $data = json_decode($request->getContent());
        $action = Filter::filterVar($data->action, FILTER_SANITIZE_SPECIAL_CHARS);

        if ($action === 'fileRemove') {
            if (!Token::getInstance($this->container->get(id: 'session'))->verifyToken(
                'media-browser',
                $data->csrfToken,
            )) {
                return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
            }

            $file = basename(Filter::filterVar($data->name, FILTER_SANITIZE_SPECIAL_CHARS));
            $allowedDir = realpath($imagesDir);
            $targetPath = realpath($imagesDir . '/' . $file);

            if (
                $allowedDir === false
                || $targetPath === false
                || !is_file($targetPath)
                || dirname($targetPath) !== $allowedDir
            ) {
                return $this->json(['error' => 'Invalid file path'], Response::HTTP_BAD_REQUEST);
            }

            if (file_exists($targetPath)) {
                unlink($targetPath);
            }

            $response = [
                'success' => true,
                'data' => [
                    'code' => 220,
                ],
            ];

            return $this->json($response, Response::HTTP_OK);
        }

        $files = [];
        $iterator = is_dir($imagesDir) ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($imagesDir)) : [];
        foreach ($iterator as $file) {
            if ($file->isDir()) {
                continue;
            }

            // The master instance must not list the files of its client instances
            $pathname = str_replace('\\', '/', $file->getPathname());
            if ($instanceConfigDir === null && str_starts_with($pathname, $clientDirectoriesRoot . '/')) {
                continue;
            }

            if (!in_array(strtolower((string) $file->getExtension()), $allowedExtensions)) {
                continue;
            }

            $files[] = [
                'file' => $file->getFilename(),
                'size' => Utils::formatBytes($file->getSize()),
                'isImage' => true,
                'thumb' => $file->getFilename(),
                'changed' => date(format: 'Y-m-d H:i:s', timestamp: $file->getMTime()),
            ];
        }

        $response = [
            'success' => true,
            'time' => (new DateTime())->format('Y-m-d H:i:s'),
            'data' => [
                'sources' => [
                    [
                        'baseurl' => $this->configuration->getDefaultUrl(),
                        'path' => ImageDirectoryResolver::urlPath($instanceConfigDir),
                        'files' => $files,
                        'name' => 'default',
                    ],
                ],
                'code' => 220,
            ],
        ];

        return $this->json($response, Response::HTTP_OK);
    }
}
