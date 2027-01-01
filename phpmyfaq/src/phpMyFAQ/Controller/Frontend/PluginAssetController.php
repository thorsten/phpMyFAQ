<?php

/**
 * Serves the declared asset files of active plugins.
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
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend;

use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Controller\Administration\SkipsAuthenticationCheck;
use phpMyFAQ\Plugin\ExcludedFile;
use phpMyFAQ\Plugin\IncludablePluginFile;
use phpMyFAQ\Plugin\PluginAssetPath;
use phpMyFAQ\Plugin\PluginFileHashes;
use phpMyFAQ\Plugin\PluginManifest;
use phpMyFAQ\Plugin\PluginRepository;
use phpMyFAQ\Security\Attribute\PublicAccess;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

/**
 * The web server refuses every request below content/plugins/. This controller is the only way a
 * plugin file reaches a browser. A file is served when the plugin is active, plugin.json is the one
 * that was activated, the path is plain, the file is listed in the "files" of plugin.json, its hash
 * still matches (IncludablePluginFile), and its extension is one of the static types below. PHP,
 * HTML, JSON and templates are not among them. Every refusal is the same empty "404 Not Found".
 *
 * An SVG may carry script: it is served with "Content-Security-Policy: sandbox", so it runs in no
 * origin when opened directly and still works as an image. The file is read once, through one
 * handle, and the response carries exactly the bytes whose hash was compared with plugin.json: a
 * file swapped or removed afterwards changes nothing about the answer.
 *
 * The controller skips the "login only" check (SkipsAuthenticationCheck): the stylesheet of a plugin
 * has to load on the login page of an installation that only admits logged-in users.
 */
final class PluginAssetController extends AbstractController implements SkipsAuthenticationCheck
{
    /**
     * The most bytes of one asset the controller holds in memory. The file is read once and the
     * hash of exactly these bytes is compared with the listed one, so a larger file is answered
     * 404 instead of streamed unverified. 8 MiB covers scripts, stylesheets, fonts and images of a
     * plugin; the 64 MiB that PluginFileHashes allows for hashing would let anyone on the internet
     * make a worker buffer 64 MiB per request.
     */
    public const int MAX_ASSET_BYTES = 8_388_608;

    public function __construct(
        private readonly PluginRepository $pluginRepository,
        private readonly string $pluginRoot,
    ) {
        parent::__construct();
    }

    #[Route(
        path: '/plugin/{plugin}/assets/{path}',
        name: 'public.plugin.asset',
        requirements: ['plugin' => '[a-z0-9-]+', 'path' => '.+'],
        methods: ['GET'],
    )]
    #[PublicAccess]
    public function asset(Request $request, string $plugin, string $path): Response
    {
        $contentType = PluginAssetPath::contentTypeOf($path);
        $manifest = $contentType === null ? null : $this->activeManifest($plugin);
        $bytes = $manifest instanceof PluginManifest ? $this->verifiedBytes($manifest, $path) : null;
        if ($contentType === null || !$manifest instanceof PluginManifest || $bytes === null) {
            // One answer for every refusal: a client learns nothing about what exists.
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        // No range support: the whole verified buffer is sent, a Range header is ignored.
        $response = new Response($bytes, Response::HTTP_OK, [
            'Content-Type' => $contentType,
            'Content-Length' => (string) strlen($bytes),
            'X-Content-Type-Options' => 'nosniff',
        ]);
        if (str_starts_with($contentType, 'image/svg')) {
            $response->headers->set('Content-Security-Policy', 'sandbox');
        }

        // The listed hash names the bytes: a changed plugin has another hash and revalidates.
        $response->setPublic();
        $response->setEtag(substr($manifest->files[$path], strlen('sha256:')));
        $response->setMaxAge(0);
        $response->headers->addCacheControlDirective('must-revalidate');
        $response->isNotModified($request);
        if ($request->isMethod(Request::METHOD_HEAD)) {
            $response->setContent(null);
        }

        return $response;
    }

    /**
     * The manifest of the active plugin with this slug, when plugin.json is the file that was
     * activated (the comparison of ActivePluginCheck) and the plugin directory is no symlink.
     */
    private function activeManifest(string $slug): ?PluginManifest
    {
        foreach ($this->pluginRepository->active() as $installedPlugin) {
            if (
                PluginManifest::slugOf($installedPlugin->name) !== $slug
                || preg_match(PluginManifest::NAME_PATTERN, $installedPlugin->name) !== 1
            ) {
                continue;
            }

            try {
                $manifest = PluginManifest::fromFile(
                    $this->pluginRoot . '/' . $installedPlugin->name . '/' . PluginManifest::FILE_NAME,
                );
                $hash = $manifest->hashOfReadableFiles();
            } catch (Throwable) {
                // Core\Error turns a warning of the file system into an exception: nothing is served
                return null;
            }

            return $hash !== null && hash_equals($installedPlugin->manifestHash, $hash) ? $manifest : null;
        }

        return null;
    }

    /**
     * The bytes of the file, read once, when their hash is the one plugin.json lists. Any other
     * outcome (unlisted, link, missing or removed meanwhile, too large, changed) is null.
     */
    private function verifiedBytes(PluginManifest $manifest, string $path): ?string
    {
        $realDirectory = $this->realPluginDirectory($manifest);
        $located = $realDirectory === null ? null : IncludablePluginFile::locate($manifest, $realDirectory, $path);
        $bytes = is_array($located) ? PluginFileHashes::readPlainFile($located[0], self::MAX_ASSET_BYTES) : null;
        $excluded = match (true) {
            $located instanceof ExcludedFile => $located,
            $bytes instanceof ExcludedFile => $bytes,
            default => null,
        };
        if ($excluded instanceof ExcludedFile && $excluded->isViolation()) {
            $this->configuration
                ->getLogger()
                ->warning(sprintf(
                    'Plugin "%s" asset "%s" was not served: %s',
                    $manifest->name,
                    $path,
                    $excluded->reason,
                ));
        }

        if (!is_array($located) || !is_string($bytes)) {
            return null;
        }

        if (hash_equals($located[1], 'sha256:' . hash('sha256', $bytes))) {
            return $bytes;
        }

        $this->configuration
            ->getLogger()
            ->warning(sprintf(
                'Plugin "%s" asset "%s" was not served: does not match its hash in plugin.json',
                $manifest->name,
                $path,
            ));

        return null;
    }

    /**
     * The real path of the plugin directory, null when it is gone or a link out of the plugin root.
     */
    private function realPluginDirectory(PluginManifest $manifest): ?string
    {
        set_error_handler(static fn(): bool => true);

        try {
            $root = realpath($this->pluginRoot);
            $directory = realpath($manifest->directory);
        } finally {
            restore_error_handler();
        }

        if ($root === false || $directory === false || $directory !== $root . DIRECTORY_SEPARATOR . $manifest->name) {
            return null;
        }

        return $directory;
    }
}
