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
use phpMyFAQ\Instance\ImageDirectory;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Translation;
use phpMyFAQ\Utils;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Error\LoaderError;

final class MediaBrowserController extends AbstractController
{
    private readonly ImageDirectory $imageDirectory;

    public function __construct(?ImageDirectory $imageDirectory = null)
    {
        parent::__construct();

        $this->imageDirectory = $imageDirectory ?? ImageDirectory::ofCurrentInstance();
    }

    /**
     * @throws LoaderError
     * @throws Exception
     */
    #[Route(path: 'media-browser', name: 'admin.api.media.browser', methods: ['GET', 'POST'])]
    #[IsGranted(PermissionType::FAQ_EDIT)]
    public function index(Request $request): JsonResponse|Response
    {
        $allowedExtensions = ['png', 'gif', 'jpg', 'jpeg', 'mov', 'mpg', 'mp4', 'ogg', 'wmv', 'avi', 'webm'];

        if (!is_dir($this->imageDirectory->rootPath)) {
            return $this->json(['error' => sprintf(
                Translation::getString(key: 'ad_dir_missing'),
                '/images',
            )], Response::HTTP_BAD_REQUEST);
        }

        $data = $this->getJsonObject($request);
        $action = Filter::filterVar($data->action ?? null, FILTER_SANITIZE_SPECIAL_CHARS);

        if ($action === 'fileRemove') {
            if (!Token::getInstance($this->session)->verifyToken('pmf-csrf-token', (string) ($data->csrfToken ?? ''))) {
                return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
            }

            $file = basename(Filter::filterVar($data->name ?? '', FILTER_SANITIZE_SPECIAL_CHARS, ''));
            // Only the directory of the current instance: a multisite client must not reach the files of another one
            $allowedDir = realpath($this->imageDirectory->path);
            $targetPath = realpath($this->imageDirectory->path . '/' . $file);

            if (
                $allowedDir === false
                || $targetPath === false
                || !str_starts_with($targetPath, $allowedDir . DIRECTORY_SEPARATOR)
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
        foreach ($this->filesOfCurrentInstance() as $file) {
            if (!$file instanceof \SplFileInfo || $file->isDir()) {
                continue;
            }

            if (!in_array(strtolower($file->getExtension()), $allowedExtensions, strict: true)) {
                continue;
            }

            $files[] = [
                'file' => $file->getFilename(),
                'size' => Utils::formatBytes((int) $file->getSize()),
                'isImage' => true,
                'thumb' => $file->getFilename(),
                'changed' => date(format: 'Y-m-d H:i:s', timestamp: (int) $file->getMTime()),
            ];
        }

        $response = [
            'success' => true,
            'time' => new DateTime()->format('Y-m-d H:i:s'),
            'data' => [
                'sources' => [
                    [
                        'baseurl' => $this->configuration->getDefaultUrl(),
                        'path' => $this->imageDirectory->urlPath,
                        'files' => $files,
                        'name' => 'default',
                    ],
                ],
                'code' => 220,
            ],
        ];

        return $this->json($response, Response::HTTP_OK);
    }

    /**
     * Walks the image directory of the current instance. The directories of the multisite
     * client instances live below the directory of the master instance and are left out.
     *
     * @return iterable<string, RecursiveDirectoryIterator|\SplFileInfo|string>
     */
    private function filesOfCurrentInstance(): iterable
    {
        $directory = $this->imageDirectory->path;

        // A client instance has no directory before its first upload
        if (!is_dir($directory)) {
            return [];
        }

        return new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
                static fn(mixed $current): bool => (
                    !$current instanceof \SplFileInfo
                    || $current->getPath() !== $directory
                    || $current->getFilename() !== ImageDirectory::CLIENTS_DIRECTORY
                ),
            ),
        );
    }
}
