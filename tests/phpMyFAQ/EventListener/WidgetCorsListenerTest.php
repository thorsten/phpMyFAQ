<?php

declare(strict_types=1);

namespace phpMyFAQ\EventListener;

use phpMyFAQ\Configuration;
use phpMyFAQ\Widget\AllowedOrigins;
use phpMyFAQ\Widget\OriginDecision;
use phpMyFAQ\Widget\WidgetOrigin;
use phpMyFAQ\Widget\WidgetOriginPolicy;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(WidgetCorsListener::class)]
#[UsesClass(WidgetOriginPolicy::class)]
#[UsesClass(OriginDecision::class)]
#[UsesClass(AllowedOrigins::class)]
#[UsesClass(WidgetOrigin::class)]
final class WidgetCorsListenerTest extends TestCase
{
    private function listener(
        bool $enabled = true,
        string $allowed = 'https://shop.example.com',
        bool $loginOnly = false,
    ): WidgetCorsListener {
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnMap([
                ['widget.enabled',           $enabled],
                ['widget.allowedOrigins',    $allowed],
                ['security.enableLoginOnly', $loginOnly],
            ]);
        $configuration->method('getDefaultUrl')->willReturn('https://faq.example.com/');

        return new WidgetCorsListener($configuration);
    }

    private function request(string $route, ?string $origin, ?string $secFetchSite = 'cross-site'): Request
    {
        $request = Request::create('/api/widget/search?q=test');
        $request->attributes->set('_route', $route);
        if ($origin !== null) {
            $request->headers->set('Origin', $origin);
        }

        if ($secFetchSite !== null) {
            $request->headers->set('Sec-Fetch-Site', $secFetchSite);
        }

        return $request;
    }

    private function requestEvent(Request $request): RequestEvent
    {
        return new RequestEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        );
    }

    private function responseEvent(Request $request): ResponseEvent
    {
        return new ResponseEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            new Response('{}'),
        );
    }

    public function testADisabledWidgetAnswersNotFound(): void
    {
        $event = $this->requestEvent($this->request('api.widget.search', 'https://shop.example.com'));

        $this->listener(enabled: false)->onKernelRequest($event);

        $this->assertSame(Response::HTTP_NOT_FOUND, $event->getResponse()?->getStatusCode());
    }

    public function testLoginOnlyModeAnswersNotFoundLikeADisabledWidget(): void
    {
        $event = $this->requestEvent($this->request('api.widget.search', 'https://shop.example.com'));

        $this->listener(loginOnly: true)->onKernelRequest($event);

        $this->assertSame(Response::HTTP_NOT_FOUND, $event->getResponse()?->getStatusCode());
    }

    /**
     * Runs a request through both listener methods, as the kernel does, and returns the response
     * the browser gets: the refusal of the listener or the answer of the controller.
     */
    private function handle(WidgetCorsListener $listener, Request $request): Response
    {
        $event = $this->requestEvent($request);
        $listener->onKernelRequest($event);

        $responseEvent = new ResponseEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            $event->getResponse() ?? new Response('{}'),
        );
        $listener->onKernelResponse($responseEvent);

        return $responseEvent->getResponse();
    }

    /**
     * The refusal names the origin of the page, so the widget on that page can read the status and
     * tell the site owner why it does not start. The body is a fixed text, never content.
     */
    public function testARefusedOriginCanReadTheRefusalButNothingElse(): void
    {
        $response = $this->handle($this->listener(), $this->request('api.widget.search', 'https://evil.example.com'));

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        $this->assertSame('https://evil.example.com', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertContains('Origin', $response->getVary());
        $this->assertFalse($response->headers->has('Access-Control-Allow-Credentials'));
        $this->assertStringContainsString('not allowed to embed the widget', (string) $response->getContent());
    }

    public function testADisabledWidgetNamesTheOriginInItsRefusal(): void
    {
        foreach ([$this->listener(enabled: false), $this->listener(loginOnly: true)] as $listener) {
            $response = $this->handle($listener, $this->request('api.widget.search', 'https://evil.example.com'));

            $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
            $this->assertSame('https://evil.example.com', $response->headers->get('Access-Control-Allow-Origin'));
            $this->assertContains('Origin', $response->getVary());
            $this->assertFalse($response->headers->has('Access-Control-Allow-Credentials'));
            $this->assertStringContainsString('not enabled', (string) $response->getContent());
        }
    }

    public function testARefusalWithoutOriginHeaderHasNoCorsHeader(): void
    {
        foreach ([$this->listener(), $this->listener(enabled: false)] as $listener) {
            $response = $this->handle($listener, $this->request('api.widget.search', null, null));

            $this->assertContains($response->getStatusCode(), [Response::HTTP_FORBIDDEN, Response::HTTP_NOT_FOUND]);
            $this->assertFalse($response->headers->has('Access-Control-Allow-Origin'));
            $this->assertFalse($response->headers->has('Access-Control-Allow-Credentials'));
        }
    }

    public function testARefusalNeverAllowsEveryOrigin(): void
    {
        $response = $this->handle($this->listener(), $this->request('api.widget.search', '*'));

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        $this->assertFalse($response->headers->has('Access-Control-Allow-Origin'));
    }

    public function testAMissingOriginIsRefused(): void
    {
        $event = $this->requestEvent($this->request('api.widget.search', null, null));

        $this->listener()->onKernelRequest($event);

        $this->assertSame(Response::HTTP_FORBIDDEN, $event->getResponse()?->getStatusCode());
    }

    public function testAnAllowedOriginPassesAndGetsTheCorsHeaders(): void
    {
        $request = $this->request('api.widget.search', 'https://shop.example.com');
        $event = $this->requestEvent($request);
        $listener = $this->listener();

        $listener->onKernelRequest($event);
        $this->assertNull($event->getResponse());

        $responseEvent = $this->responseEvent($request);
        $listener->onKernelResponse($responseEvent);

        $headers = $responseEvent->getResponse()->headers;
        $this->assertSame('https://shop.example.com', $headers->get('Access-Control-Allow-Origin'));
        $this->assertContains('Origin', $responseEvent->getResponse()->getVary());
        $this->assertFalse($headers->has('Access-Control-Allow-Credentials'));
    }

    public function testASameOriginRequestPassesWithoutCorsHeader(): void
    {
        $request = $this->request('api.widget.search', null, 'same-origin');
        $event = $this->requestEvent($request);
        $listener = $this->listener();

        $listener->onKernelRequest($event);
        $this->assertNull($event->getResponse());

        $responseEvent = $this->responseEvent($request);
        $listener->onKernelResponse($responseEvent);
        $this->assertFalse($responseEvent->getResponse()->headers->has('Access-Control-Allow-Origin'));
    }

    public function testOtherRoutesAreLeftAlone(): void
    {
        $request = $this->request('api.search', 'https://evil.example.com');
        $event = $this->requestEvent($request);
        $listener = $this->listener(enabled: false);

        $listener->onKernelRequest($event);
        $this->assertNull($event->getResponse());

        $responseEvent = $this->responseEvent($request);
        $listener->onKernelResponse($responseEvent);
        $this->assertFalse($responseEvent->getResponse()->headers->has('Access-Control-Allow-Origin'));
    }

    public function testAnUnusableInstanceUrlRefusesInsteadOfFailing(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnMap([
                ['widget.enabled',        true],
                ['widget.allowedOrigins', ''],
            ]);
        $configuration->method('getDefaultUrl')->willReturn('/relative/');

        $event = $this->requestEvent($this->request('api.widget.search', 'https://shop.example.com'));
        new WidgetCorsListener($configuration)->onKernelRequest($event);

        $this->assertSame(Response::HTTP_FORBIDDEN, $event->getResponse()?->getStatusCode());
    }
}
