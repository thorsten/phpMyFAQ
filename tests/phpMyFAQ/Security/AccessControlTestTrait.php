<?php

declare(strict_types=1);

namespace phpMyFAQ\Security;

use phpMyFAQ\EventListener\AccessControlListener;
use phpMyFAQ\User\CurrentUser;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Calls a controller method the way the Kernel does: the access requirement the method
 * declares is enforced first. A test that calls the method directly bypasses it.
 *
 * Test classes using this trait add #[UsesClass(AccessControlListener::class)] and
 * #[UsesNamespace('phpMyFAQ\Security')].
 */
trait AccessControlTestTrait
{
    /**
     * Enforces the access requirement of the controller method and, when it is met, calls the
     * method with the request followed by the given arguments.
     *
     * @param ContainerInterface $container has to provide "phpmyfaq.user.current_user" and
     *                                      "phpmyfaq.configuration"
     */
    protected function callWithAccessControl(
        object $controller,
        string $method,
        ContainerInterface $container,
        Request $request,
        mixed ...$arguments,
    ): mixed {
        $this->enforceAccessControl($controller, $method, $container, $request);

        return $controller->{$method}($request, ...$arguments);
    }

    /**
     * Enforces the access requirement only. For controller methods that do not take the
     * request as their first argument: call this, then the method itself.
     */
    protected function enforceAccessControl(
        object $controller,
        string $method,
        ContainerInterface $container,
        Request $request,
    ): void {
        $event = new ControllerEvent(
            $this->createStub(HttpKernelInterface::class),
            [$controller, $method],
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        );

        new AccessControlListener($container)->onKernelController($event);
    }

    /**
     * Creates a container whose current user is not logged in.
     */
    protected function createGuestContainer(): ContainerInterface
    {
        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(false);

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(static fn(string $id): ?CurrentUser => $id === 'phpmyfaq.user.current_user'
                ? $currentUser
                : null);

        return $container;
    }
}
