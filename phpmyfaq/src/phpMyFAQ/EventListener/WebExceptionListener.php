<?php

/**
 * Exception listener for web (non-API) requests
 *
 * Handles exceptions by rendering appropriate error pages or redirecting.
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
 * @since     2026-02-15
 */

declare(strict_types=1);

namespace phpMyFAQ\EventListener;

use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Controller\ContainerControllerResolver;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Controller\Frontend\PageNotFoundController;
use phpMyFAQ\Enums\AdminLogType;
use phpMyFAQ\Environment;
use phpMyFAQ\Http\SecurityEventLogger;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Throwable;

readonly class WebExceptionListener
{
    public function __construct(
        private ?ContainerInterface $container = null,
    ) {
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        $pathInfo = $request->getPathInfo();
        $baseUrl = '/' . ltrim(rtrim($request->getBaseUrl(), characters: '/'), characters: '/');
        $loginPath = $baseUrl === '/' ? '/login' : $baseUrl . '/login';

        // Skip API requests — handled by ApiExceptionListener
        if (str_starts_with($pathInfo, '/api/') || (bool) $request->attributes->get('_api_context', false)) {
            return;
        }

        $throwable = $event->getThrowable();

        if ($throwable instanceof ForbiddenException) {
            $this->logPermissionViolation($event);
        }

        $response = match (true) {
            $throwable instanceof ResourceNotFoundException,
            $throwable instanceof NotFoundHttpException,
                => $this->handleNotFound($event),
            $throwable instanceof UnauthorizedHttpException => new RedirectResponse(url: $loginPath),
            $throwable instanceof MethodNotAllowedHttpException => $this->handleMethodNotAllowed($throwable),
            $throwable instanceof ForbiddenException => $this->handleErrorResponse(
                'An error occurred: :message at line :line at :file',
                'Forbidden',
                Response::HTTP_FORBIDDEN,
                $throwable,
            ),
            $throwable instanceof BadRequestException => $this->handleErrorResponse(
                'An error occurred: :message at line :line at :file',
                'Bad Request',
                Response::HTTP_BAD_REQUEST,
                $throwable,
            ),
            default => $this->handleServerError($throwable),
        };

        $event->setResponse($response);
    }

    private function logPermissionViolation(ExceptionEvent $event): void
    {
        if (!$this->container instanceof ContainerInterface || !$this->container->has('phpmyfaq.configuration')) {
            return;
        }

        $configuration = $this->container->get('phpmyfaq.configuration');
        if (!$configuration instanceof Configuration) {
            return;
        }

        new SecurityEventLogger($configuration->getLogger())->log(
            AdminLogType::SECURITY_PERMISSION_VIOLATION,
            $event->getRequest(),
            $event->getThrowable()->getMessage(),
        );
    }

    private function handleNotFound(ExceptionEvent $event): Response
    {
        $request = $event->getRequest();
        $throwable = $event->getThrowable();

        try {
            if (!$this->container instanceof ContainerInterface) {
                throw new \RuntimeException('Container is required to render the styled 404 page.');
            }

            $request->attributes->set('_route', 'public.404');
            $request->attributes->set('_controller', PageNotFoundController::class . '::index');
            $controllerResolver = new ContainerControllerResolver($this->container);
            $argumentResolver = new ArgumentResolver();
            $controller = $controllerResolver->getController($request);
            if ($controller === false) {
                throw new \RuntimeException('No controller found for the 404 route.');
            }

            if (is_array($controller) && $controller[0] instanceof AbstractController) {
                $controller[0]->setContainer($this->container);
            }

            /* @mago-expect analysis:less-specific-nested-argument-type - Symfony's resolver returns a generic callable */
            $arguments = $argumentResolver->getArguments($request, $controller);
            /* @mago-expect analysis:less-specific-nested-argument-type - Symfony's resolver returns a generic callable */
            $response = call_user_func_array($controller, $arguments);
            if (!$response instanceof Response) {
                throw new \RuntimeException('The 404 controller did not return a response.');
            }

            return $response;
        } catch (Throwable) {
            return $this->handleErrorResponse(
                'Not Found: :message at line :line at :file',
                'Not Found',
                Response::HTTP_NOT_FOUND,
                $throwable,
            );
        }
    }

    /**
     * A request with the wrong HTTP method is a client error, not a server error, and the response
     * has to advertise the allowed methods.
     */
    private function handleMethodNotAllowed(MethodNotAllowedHttpException $throwable): Response
    {
        $response = $this->handleErrorResponse(
            'An error occurred: :message at line :line at :file',
            'Method Not Allowed',
            Response::HTTP_METHOD_NOT_ALLOWED,
            $throwable,
        );

        $response->headers->add($throwable->getHeaders());

        return $response;
    }

    private function handleServerError(Throwable $throwable): Response
    {
        error_log(sprintf(
            'Unhandled exception: %s at %s:%d',
            $throwable->getMessage(),
            $throwable->getFile(),
            $throwable->getLine(),
        ));

        return $this->handleErrorResponse(
            'Internal Server Error: :message at line :line at :file',
            'Internal Server Error',
            Response::HTTP_INTERNAL_SERVER_ERROR,
            $throwable,
        );
    }

    private function handleErrorResponse(
        string $debugTemplate,
        string $fallbackMessage,
        int $statusCode,
        Throwable $throwable,
    ): Response {
        $message = Environment::isDebugMode()
            ? $this->formatExceptionMessage($debugTemplate, $throwable)
            : $fallbackMessage;

        return new Response(content: $message, status: $statusCode);
    }

    private function formatExceptionMessage(string $template, Throwable $throwable): string
    {
        return strtr($template, [
            ':message' => $throwable->getMessage(),
            ':line' => (string) $throwable->getLine(),
            ':file' => $throwable->getFile(),
        ]);
    }
}
