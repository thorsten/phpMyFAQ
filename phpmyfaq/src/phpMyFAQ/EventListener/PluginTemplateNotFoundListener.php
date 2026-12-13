<?php

/**
 * Answers "not found" for a request that ended in a plugin template that is not served.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\EventListener;

use phpMyFAQ\Configuration;
use phpMyFAQ\Plugin\PluginTemplateRefused;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * A plugin template that is not found or does not match plugin.json is an integrity failure, and
 * an integrity failure is never a server error: the request answers like a plugin controller that
 * cannot be loaded. The refusal may arrive as it is, wrapped by TwigWrapper::loadTemplate() into a
 * Core\Exception, or wrapped by Twig; the chain of previous exceptions is searched. It is logged
 * once, with plugin, template, file and route, and replaced by a NotFoundHttpException, which the
 * API and the web exception listeners answer in every context. Every other exception, a missing
 * core template included, passes unchanged.
 */
final readonly class PluginTemplateNotFoundListener
{
    /** Deeper chains are not searched. */
    private const int MAX_DEPTH = 16;

    public function __construct(
        private ContainerInterface $container,
    ) {
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        $refused = self::refusalIn($event->getThrowable());
        if (!$refused instanceof PluginTemplateRefused) {
            return;
        }

        $this->report($refused, $event->getRequest()->attributes->get('_route'));
        $event->setThrowable(new NotFoundHttpException('The page was not found.', $refused));
    }

    private static function refusalIn(Throwable $throwable): ?PluginTemplateRefused
    {
        $current = $throwable;
        for ($depth = 0; $current instanceof Throwable && $depth < self::MAX_DEPTH; ++$depth) {
            if ($current instanceof PluginTemplateRefused) {
                return $current;
            }

            $current = $current->getPrevious();
        }

        return null;
    }

    private function report(PluginTemplateRefused $refused, mixed $route): void
    {
        $context = [
            'plugin' => $refused->plugin,
            'template' => $refused->template,
            'file' => $refused->relativePath,
            'route' => is_string($route) ? $route : null,
        ];

        try {
            $configuration = $this->container->get('phpmyfaq.configuration');
            $logged = $configuration instanceof Configuration;
            if ($logged) {
                $configuration->getLogger()->error($refused->getMessage(), $context);
            }
        } catch (Throwable) {
            $logged = false;
        }

        if (!$logged) {
            error_log('phpMyFAQ: ' . $refused->getMessage());
        }
    }
}
