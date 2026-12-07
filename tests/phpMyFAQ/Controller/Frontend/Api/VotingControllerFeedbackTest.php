<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend\Api;

use phpMyFAQ\ContentGap\ContentGapRepository;
use phpMyFAQ\ContentGap\ContentGapService;
use phpMyFAQ\Rating;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Session\Token;
use phpMyFAQ\User\UserSession;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(VotingController::class)]
#[UsesNamespace('phpMyFAQ')]
final class VotingControllerFeedbackTest extends ApiControllerTestCase
{
    private Session $session;

    private int $faqId;

    private string $faqLanguage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->session = $this->createSession();
        $db = $this->configuration->getDb();
        $db->query('DELETE FROM faqrating_feedback');
        $db->query('DELETE FROM faqdata');
        $this->faqId = 4711;
        $this->faqLanguage = 'en';
        $this->createFaq($this->faqId, 'published');
    }

    private function createFaq(int $id, string $status): void
    {
        $db = $this->configuration->getDb();
        self::assertNotFalse($db->query(sprintf(
            "INSERT INTO faqdata (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content, author, "
            . "email, comment, updated, date_start, date_end, notes, sticky_order) VALUES (%d, 'en', %d, 0, '%s', 0, '', "
            . "'Question %d', 'Answer', 'Author', 'author@example.org', 'y', '20261201100000', '00000000000000', "
            . "'99991231235959', '', 0)",
            $id,
            $id + 1000,
            $status,
            $id,
        )));
        self::assertNotFalse($db->query(sprintf('INSERT INTO faqdata_user (record_id, user_id) VALUES (%d, -1)', $id)));
        self::assertNotFalse($db->query(sprintf('INSERT INTO faqdata_group (record_id, group_id) VALUES (%d, -1)', $id)));
    }

    private function controller(): VotingController
    {
        $controller = new VotingController(
            $this->createStub(Rating::class),
            $this->createStub(UserSession::class),
            new ContentGapService(new ContentGapRepository($this->configuration)),
        );
        $currentUser = $this->createAuthenticatedUserMock();
        $currentUser->perm = $this->createConfiguredStub(PermissionInterface::class, ['hasPermission' => true]);
        $this->injectControllerState($controller, $currentUser, $this->session);

        return $controller;
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function request(array $overrides = []): Request
    {
        $body = $overrides + [
            'id' => $this->faqId,
            'lang' => $this->faqLanguage,
            'reason' => 'outdated',
            'comment' => 'Prices changed in 2026.',
            'csrfToken' => Token::getInstance($this->session)->getTokenString('rating-feedback'),
        ];

        return Request::create('/api/voting/feedback', 'POST', content: json_encode($body, JSON_THROW_ON_ERROR));
    }

    private function storedRows(): int
    {
        $db = $this->configuration->getDb();

        return (int) $db->fetchObject($db->query('SELECT COUNT(*) AS number FROM faqrating_feedback'))->number;
    }

    public function testFeedbackIsStoredWithoutAnythingAboutTheVisitor(): void
    {
        $request = $this->request();
        $request->server->set('REMOTE_ADDR', '203.0.113.9');

        $response = $this->controller()->feedback($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $db = $this->configuration->getDb();
        $row = (array) $db->fetchObject($db->query('SELECT * FROM faqrating_feedback'));
        self::assertSame('outdated', $row['reason']);
        self::assertSame('Prices changed in 2026.', $row['comment']);
        self::assertSame(['id', 'faq_id', 'lang', 'reason', 'comment', 'created'], array_keys($row));
        self::assertStringNotContainsString('203.0.113.9', json_encode($row, JSON_THROW_ON_ERROR));
    }

    public function testFeedbackWithoutValidCsrfTokenIsRejected(): void
    {
        $response = $this->controller()->feedback($this->request(['csrfToken' => 'forged']));

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(0, $this->storedRows());
    }

    public function testFeedbackNeedsOneOfTheKnownReasons(): void
    {
        foreach (['', 'boring', null, ['outdated']] as $reason) {
            $response = $this->controller()->feedback($this->request(['reason' => $reason]));
            self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        }

        self::assertSame(0, $this->storedRows());
    }

    public function testFeedbackRejectsAMalformedLanguageAndFaqId(): void
    {
        self::assertSame(
            Response::HTTP_BAD_REQUEST,
            $this->controller()->feedback($this->request(['lang' => "en'; DROP"]))->getStatusCode(),
        );
        self::assertSame(
            Response::HTTP_BAD_REQUEST,
            $this->controller()->feedback($this->request(['id' => 'abc']))->getStatusCode(),
        );
        self::assertSame(0, $this->storedRows());
    }

    public function testFeedbackForAnInaccessibleFaqIsNotFound(): void
    {
        $response = $this->controller()->feedback($this->request(['id' => 999_999]));

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame(0, $this->storedRows());
    }

    public function testFeedbackIsAcceptedOnlyOncePerFaqAndSession(): void
    {
        $controller = $this->controller();

        self::assertSame(Response::HTTP_OK, $controller->feedback($this->request())->getStatusCode());
        self::assertSame(
            Response::HTTP_BAD_REQUEST,
            $controller->feedback($this->request(['reason' => 'incomplete']))->getStatusCode(),
        );
        self::assertSame(1, $this->storedRows());
    }

    public function testCommentIsOptional(): void
    {
        $response = $this->controller()->feedback($this->request(['comment' => null]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(1, $this->storedRows());
    }

    public function testFeedbackForADraftFaqIsNotFound(): void
    {
        $this->createFaq(4712, 'draft');

        $response = $this->controller()->feedback($this->request(['id' => 4712]));

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame(0, $this->storedRows());
    }
}
