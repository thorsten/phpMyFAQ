<?php

/**
 * Kernel listener comparing declared object checks with the ones a request asked for.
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
 * @since     2026-12-12
 */

declare(strict_types=1);

namespace phpMyFAQ\EventListener;

use LogicException;
use phpMyFAQ\Configuration;
use phpMyFAQ\Security\ObjectAccess\ObjectAccessLog;
use phpMyFAQ\Security\ObjectAccess\ObjectCheckDeclaration;
use phpMyFAQ\Security\ObjectAccess\RecordsObjectAccess;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Compares what a routed controller method declares with #[ChecksObject] / #[MayCheckObject]
 * with the object actions the request really asked for.
 *
 * This is a net, not the protection: when it fires, the controller has already done its work.
 * The protection is the call to denyUnlessGranted(). The listener turns a forgotten call into a
 * failing web test and a logged 500 instead of a silent gap.
 */
final readonly class ObjectCheckListener
{
    public const string LOG_ATTRIBUTE = '_object_access';

    private const string DECLARATION_ATTRIBUTE = '_object_access_declaration';

    public function __construct(
        private ContainerInterface $container,
    ) {
    }

    public function onKernelController(ControllerEvent $event): void
    {
        $callable = $event->getController();
        if (!$event->isMainRequest() || !is_array($callable) || !is_object($callable[0])) {
            return;
        }

        [$controller, $method] = $callable;
        $log = new ObjectAccessLog();

        $attributes = $event->getRequest()->attributes;
        $attributes->set(self::LOG_ATTRIBUTE, $log);
        $attributes->set(self::DECLARATION_ATTRIBUTE, ObjectCheckDeclaration::ofControllerMethod(
            $controller::class,
            $method,
        ));

        if ($controller instanceof RecordsObjectAccess) {
            $controller->recordObjectAccessIn($log);
        }
    }

    /**
     * Only a successful response is judged: a method may fail before it knows the object, and
     * Symfony discards an exception thrown while it filters an error response.
     */
    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $attributes = $event->getRequest()->attributes;
        $log = $attributes->get(self::LOG_ATTRIBUTE);
        $declaration = $attributes->get(self::DECLARATION_ATTRIBUTE);
        if (!$log instanceof ObjectAccessLog || !$declaration instanceof ObjectCheckDeclaration) {
            return;
        }

        $status = $event->getResponse()->getStatusCode();
        if ($status < 200 || $status >= 400) {
            return;
        }

        $violation = $declaration->violationOf($log);
        if ($violation === null) {
            return;
        }

        $configuration = $this->container->get('phpmyfaq.configuration');
        if ($configuration instanceof Configuration) {
            $configuration->getLogger()->error($violation, ['controller' => $declaration->controllerMethod]);
        }

        throw new LogicException($violation);
    }
}
