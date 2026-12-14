<?php

namespace phpMyFAQ\Controller\Api;

use DateTimeImmutable;
use phpMyFAQ\Configuration;
use phpMyFAQ\User\CurrentUser;
use phpMyFAQ\Queue\Transport\DatabaseTransport;
use phpMyFAQ\TestDatabaseTrait;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(HealthController::class)]
#[UsesNamespace('phpMyFAQ')]
class HealthControllerTest extends TestCase
{
    use TestDatabaseTrait;

    private Configuration $configuration;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configuration = $this->createTestConfiguration();
    }

    public function testIndexReportsOk(): void
    {
        $response = new HealthController()->index();

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true);
        $this->assertSame('ok', $body['status']);
    }

    public function testIndexIsNeverCached(): void
    {
        $response = new HealthController()->index();

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function testIndexReportsTheQueueWithoutJobDetails(): void
    {
        $body = json_decode((string) new HealthController()->index()->getContent(), true);

        $this->assertSame(['status', 'pending', 'failed'], array_keys($body['queue']));
        $this->assertSame('ok', $body['queue']['status']);
        $this->assertSame(0, $body['queue']['pending']);
        $this->assertSame(0, $body['queue']['failed']);
    }

    public function testIndexReportsAStalledQueueWithCountsOnly(): void
    {
        new DatabaseTransport($this->configuration)->enqueue(
            body: '{"secret":"payload"}',
            queue: 'private-queue-name',
            availableAt: new DateTimeImmutable('-2 days'),
        );

        $content = (string) new HealthController()->index()->getContent();
        $body = json_decode($content, true);

        $this->assertSame(['status' => 'stalled', 'pending' => 1, 'failed' => 0], $body['queue']);
        $this->assertStringNotContainsString('payload', $content);
        $this->assertStringNotContainsString('private-queue-name', $content);
    }

    public function testIndexStaysGreenWhenTheQueueTableIsBroken(): void
    {
        $this->configuration->getDb()->query('DROP TABLE faqjobs');

        $response = new HealthController()->index();
        $body = json_decode((string) $response->getContent(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('ok', $body['status']);
        $this->assertSame(['status' => 'unknown', 'pending' => 0, 'failed' => 0], $body['queue']);
    }

    public function testIndexReportsUnknownWhenTheQueueStatusServiceIsOfTheWrongType(): void
    {
        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(fn(string $id): mixed => match ($id) {
                'phpmyfaq.configuration' => $this->configuration,
                'phpmyfaq.user.current_user' => $this->createStub(CurrentUser::class),
                'session' => $this->createStub(FlashBagAwareSessionInterface::class),
                'phpmyfaq.queue.status' => new \stdClass(),
                default => null,
            });

        $controller = new HealthController();
        $controller->setContainer($container);
        $response = $controller->index();
        $body = json_decode((string) $response->getContent(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['status' => 'unknown', 'pending' => 0, 'failed' => 0], $body['queue']);
    }
}
