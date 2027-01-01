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
 * @copyright 2026-2027 phpMyFAQ Team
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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use WeakMap;

/**
 * Compares what a routed controller method declares with #[ChecksObject] / #[MayCheckObject]
 * with the object actions the request really asked for.
 *
 * This is a net, not the protection: when it fires, the controller has already done its work.
 * The protection is the call to denyUnlessGranted(). The listener turns a forgotten call into a
 * failing web test and a logged error instead of a silent gap. It throws only when it is told to
 * (the Kernel does so in debug mode, which the test suite runs in): in production the work is
 * done and the user would only get a 500 for it, so there it logs the violation and lets the
 * response through.
 *
 * Only the response of a request that ran through is judged: when an exception was thrown, the
 * response built from it (an error page or a redirect to the login) is never judged.
 */
final readonly class ObjectCheckListener
{
    public const string LOG_ATTRIBUTE = '_object_access';

    /** @var WeakMap<Request, array{ObjectAccessLog, ObjectCheckDeclaration}> requests still to be judged */
    private WeakMap $pending;

    /**
     * @param bool $throwOnViolation true: a violation fails the request (debug mode, tests);
     *                               false: it is only logged (production)
     */
    public function __construct(
        private ContainerInterface $container,
        private bool $throwOnViolation = true,
    ) {
        $this->pending = new WeakMap();
    }

    public function onKernelController(ControllerEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        [$controller, $method] = self::controllerMethod($event->getController());
        if ($controller instanceof \Closure) {
            return;
        }

        $log = new ObjectAccessLog();

        $request = $event->getRequest();
        $request->attributes->set(self::LOG_ATTRIBUTE, $log);
        $this->pending[$request] = [$log, ObjectCheckDeclaration::ofControllerMethod($controller::class, $method)];

        if ($controller instanceof RecordsObjectAccess) {
            $controller->recordObjectAccessIn($log);
        }
    }

    /**
     * A response built from an exception is never judged: the method did not finish its work,
     * so what it asked for says nothing. Forgetting the request makes onKernelResponse() skip
     * the request, even when the exception was turned into a redirect.
     */
    public function onKernelException(ExceptionEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        unset($this->pending[$event->getRequest()]);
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

        $request = $event->getRequest();
        if (!$this->pending->offsetExists($request)) {
            return;
        }

        [$log, $declaration] = $this->pending->offsetGet($request);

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

        if (!$this->throwOnViolation) {
            return;
        }

        throw new LogicException($violation);
    }

    /**
     * The object and method the Kernel is about to call; a function name or a static method is
     * wrapped in a closure, which the caller ignores.
     *
     * @return array{object, string}
     */
    private static function controllerMethod(callable $callable): array
    {
        if (is_array($callable) && is_object($callable[0])) {
            return [$callable[0], $callable[1]];
        }

        return [is_object($callable) ? $callable : $callable(...), '__invoke'];
    }
}
