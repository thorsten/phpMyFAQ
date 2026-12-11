<?php

/**
 * Access control listener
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
 * @since     2026-12-11
 */

declare(strict_types=1);

namespace phpMyFAQ\EventListener;

use LogicException;
use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Security\AccessDecision;
use phpMyFAQ\Security\AccessOutcome;
use phpMyFAQ\Security\AccessRequirement;
use phpMyFAQ\Security\ActsForApiCredentialOwner;
use phpMyFAQ\Security\Attribute\ApiCredential;
use phpMyFAQ\Security\Attribute\ApiToken;
use phpMyFAQ\Security\InvalidAccessDeclaration;
use phpMyFAQ\Security\UndeclaredRoutes;
use phpMyFAQ\User\CurrentUser;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

/**
 * Enforces the access requirement a routed controller method declares with the attributes in
 * phpMyFAQ\Security\Attribute. A route without a declaration is refused.
 */
final readonly class AccessControlListener
{
    public function __construct(
        private ContainerInterface $container,
    ) {
    }

    /**
     * @throws UnauthorizedHttpException|ForbiddenException
     */
    public function onKernelController(ControllerEvent $event): void
    {
        [$controller, $method] = self::controllerMethod($event->getController());
        $controllerMethod = $controller::class . '::' . $method;

        try {
            $requirement = AccessRequirement::ofControllerMethod($controller::class, $method);
        } catch (InvalidAccessDeclaration $exception) {
            if (UndeclaredRoutes::contains($controllerMethod)) {
                return;
            }

            $this
                ->configuration()
                ->getLogger()
                ->warning(sprintf('Access to %s without a valid access declaration was refused.', $controllerMethod), [
                    'controller' => $controllerMethod,
                    'reason' => $exception->getMessage(),
                ]);

            throw new ForbiddenException(message: 'Access to this route is not declared.');
        }

        $verdict = new AccessDecision()->decide($requirement, $this->actingUser(
            $requirement,
            $controller,
            $event->getRequest(),
        ));

        match ($verdict->outcome) {
            AccessOutcome::Granted => null,
            AccessOutcome::Unauthenticated => throw new UnauthorizedHttpException(
                challenge: $verdict->reason,
                message: $verdict->reason,
            ),
            AccessOutcome::Forbidden => throw new ForbiddenException(message: $verdict->reason),
        };
    }

    /**
     * The object and method the Kernel is about to call. A function name or a static method is
     * wrapped in a closure: only methods of controller objects can declare access, so anything
     * else ends up as an undeclared "Closure::__invoke".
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

    /**
     * Checks the API credential the route declares and returns the user the access requirement
     * is evaluated for.
     *
     * @throws UnauthorizedHttpException
     */
    private function actingUser(AccessRequirement $requirement, object $controller, Request $request): CurrentUser
    {
        $credential = $requirement->credential;

        if ($credential instanceof ApiCredential) {
            if (!$controller instanceof ActsForApiCredentialOwner) {
                throw new LogicException(sprintf(
                    '%s declares #[ApiCredential] but does not implement %s.',
                    $controller::class,
                    ActsForApiCredentialOwner::class,
                ));
            }

            return $controller->actAsApiCredentialOwner($request, $credential->scope);
        }

        if ($credential instanceof ApiToken) {
            $this->requireApiToken($request);
        }

        $sessionUser = $this->container->get('phpmyfaq.user.current_user');
        if (!$sessionUser instanceof CurrentUser) {
            throw new LogicException('CurrentUser service not found in container.');
        }

        return $sessionUser;
    }

    /**
     * @throws UnauthorizedHttpException
     */
    private function requireApiToken(Request $request): void
    {
        $configuredToken = $this->configuration()->get(item: 'api.apiClientToken');
        $requestToken = $request->headers->get(key: 'x-pmf-token');

        if (
            !is_string($configuredToken)
            || $configuredToken === ''
            || !is_string($requestToken)
            || !hash_equals($configuredToken, $requestToken)
        ) {
            throw new UnauthorizedHttpException(
                challenge: '"x-pmf-token" is not valid.',
                message: '"x-pmf-token" is not valid.',
            );
        }
    }

    private function configuration(): Configuration
    {
        $configuration = $this->container->get('phpmyfaq.configuration');
        if (!$configuration instanceof Configuration) {
            throw new LogicException('Configuration service not found in container.');
        }

        return $configuration;
    }
}
