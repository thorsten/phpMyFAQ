<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend\Api;

use phpMyFAQ\Comments;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\CustomPage;
use phpMyFAQ\Database;
use phpMyFAQ\Faq;
use phpMyFAQ\Language;
use phpMyFAQ\News;
use phpMyFAQ\Notification;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Service\Gravatar;
use phpMyFAQ\Session\Token;
use phpMyFAQ\StopWords;
use phpMyFAQ\Translation;
use phpMyFAQ\User;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[CoversClass(CommentController::class)]
#[UsesNamespace('phpMyFAQ')]
final class CommentControllerValidationTest extends ApiControllerTestCase
{
    private function createController(
        ?Faq $faq = null,
        ?Comments $comments = null,
        ?StopWords $stopWords = null,
        ?User $user = null,
        ?Notification $notification = null,
        ?Gravatar $gravatar = null,
        ?CustomPage $customPage = null,
    ): CommentController {
        $language = $this->createStub(Language::class);
        $language->method('setLanguageFromConfiguration')->willReturn('en');
        $language->method('setLanguageWithDetection')->willReturn('en');

        if ($faq === null) {
            $faq = $this->createStub(Faq::class);
            $faq->method('isFaqAccessibleForUser')->willReturn(true);
        }

        return new CommentController(
            $faq,
            $comments ?? $this->createStub(Comments::class),
            $stopWords ?? $this->createStub(StopWords::class),
            $language,
            $user ?? $this->createStub(User::class),
            $notification ?? $this->createStub(Notification::class),
            $this->createStub(News::class),
            $gravatar ?? $this->createStub(Gravatar::class),
            $customPage ?? $this->createStub(CustomPage::class),
        );
    }

    private function createValidCsrfSession(): array
    {
        $session = $this->createSession();
        $csrfToken = Token::getInstance($session)->getTokenString('add-comment');
        $_COOKIE[sprintf('%s-%s', Token::PMF_SESSION_NAME, substr(md5('add-comment'), 0, 10))] = $csrfToken;

        return [$session, $csrfToken];
    }

    public function testCreateThrowsExceptionWhenCsrfTokenIsMissing(): void
    {
        $controller = $this->createController();
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $this->createSession());

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Missing CSRF token');

        $controller->create(Request::create('/api/comment/create', 'POST', content: json_encode([
            'type' => 'faq',
            'id' => 1,
            'user' => 'Test User',
            'mail' => 'test@example.com',
            'comment_text' => 'Test comment',
        ], JSON_THROW_ON_ERROR)));
    }

    public function testCreateThrowsExceptionWhenCsrfTokenIsInvalid(): void
    {
        $controller = $this->createController();
        [$session] = $this->createValidCsrfSession();
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $session);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Invalid CSRF token');

        $controller->create(Request::create('/api/comment/create', 'POST', content: json_encode([
            'pmf-csrf-token' => 'invalid-token',
            'type' => 'faq',
            'id' => 1,
            'user' => 'Test User',
            'mail' => 'test@example.com',
            'comment_text' => 'Test comment',
        ], JSON_THROW_ON_ERROR)));
    }

    public function testCreateThrowsExceptionWhenUserIsMissing(): void
    {
        $controller = $this->createController();
        [$session, $csrfToken] = $this->createValidCsrfSession();
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $session);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Missing user');

        $controller->create(Request::create('/api/comment/create', 'POST', content: json_encode([
            'pmf-csrf-token' => $csrfToken,
            'type' => 'faq',
            'id' => 1,
            'mail' => 'test@example.com',
            'comment_text' => 'Test comment',
        ], JSON_THROW_ON_ERROR)));
    }

    public function testCreateThrowsExceptionWhenEmailIsMissing(): void
    {
        $controller = $this->createController();
        [$session, $csrfToken] = $this->createValidCsrfSession();
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $session);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Missing email');

        $controller->create(Request::create('/api/comment/create', 'POST', content: json_encode([
            'pmf-csrf-token' => $csrfToken,
            'type' => 'faq',
            'id' => 1,
            'user' => 'Test User',
            'comment_text' => 'Test comment',
        ], JSON_THROW_ON_ERROR)));
    }

    public function testCreateThrowsExceptionWhenCommentTextIsMissing(): void
    {
        $controller = $this->createController();
        [$session, $csrfToken] = $this->createValidCsrfSession();
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $session);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Missing or empty comment text');

        $controller->create(Request::create('/api/comment/create', 'POST', content: json_encode([
            'pmf-csrf-token' => $csrfToken,
            'type' => 'faq',
            'id' => 1,
            'user' => 'Test User',
            'mail' => 'test@example.com',
        ], JSON_THROW_ON_ERROR)));
    }

    /**
     * The news page posts its comment form with type=news and the news ID in newsId.
     */
    public function testCreateStoresCommentForNewsThatAllowsComments(): void
    {
        $faq = $this->createMock(Faq::class);
        $faq->expects($this->never())->method('isFaqAccessibleForUser');
        $faq->expects($this->once())->method('isActive')->with(5, 'en', 'news')->willReturn(true);

        $comments = $this->createMock(Comments::class);
        $comments->expects($this->once())->method('isCommentAllowed')->with(5, 'en', 'news')->willReturn(true);
        $comments
            ->expects($this->once())
            ->method('create')
            ->with($this->callback(
                static fn($comment): bool => (
                    $comment->getRecordId() === 5
                    && $comment->getType() === 'news'
                    && $comment->getUsername() === 'Test User'
                    && $comment->getComment() === 'Test comment'
                ),
            ))
            ->willReturn(true);

        $notification = $this->createMock(Notification::class);
        $notification->expects($this->never())->method('sendFaqCommentNotification');

        $response = $this->createNewsComment($faq, $comments, $notification);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(Translation::get('msgCommentThanks'), $payload['success']);
        self::assertSame('Test User', $payload['commentData']['username']);
    }

    public function testCreateRejectsCommentForNewsThatDoesNotAllowComments(): void
    {
        $faq = $this->createMock(Faq::class);
        $faq->expects($this->never())->method('isActive');

        $comments = $this->createMock(Comments::class);
        $comments->expects($this->once())->method('isCommentAllowed')->with(5, 'en', 'news')->willReturn(false);
        $comments->expects($this->never())->method('create');

        $response = $this->createNewsComment($faq, $comments, $this->createStub(Notification::class));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testCreateRejectsCommentForInactiveNews(): void
    {
        $faq = $this->createMock(Faq::class);
        $faq->expects($this->once())->method('isActive')->with(5, 'en', 'news')->willReturn(false);

        $comments = $this->createMock(Comments::class);
        $comments->expects($this->once())->method('isCommentAllowed')->with(5, 'en', 'news')->willReturn(true);
        $comments->expects($this->never())->method('create');

        $response = $this->createNewsComment($faq, $comments, $this->createStub(Notification::class));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testCreateReturnsForbiddenForNewsCommentWhenCommentsAreNotAllowed(): void
    {
        $this->configuration->getAll();
        $this->overrideConfigurationValues(['records.allowCommentsForGuests' => '0']);

        $comments = $this->createMock(Comments::class);
        $comments->expects($this->never())->method('create');

        $controller = $this->createController(comments: $comments);
        [$session, $csrfToken] = $this->createValidCsrfSession();
        $currentUser = $this->createAuthenticatedUserMock();
        $currentUser->perm = $this->createConfiguredStub(PermissionInterface::class, ['hasPermission' => false]);
        $this->injectControllerState($controller, $currentUser, $session);

        $response = $controller->create($this->createNewsCommentRequest($csrfToken));

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    private function createNewsComment(Faq $faq, Comments $comments, Notification $notification): Response
    {
        $this->configuration->getAll();
        $this->overrideConfigurationValues(['main.enableCommentEditor' => '0']);

        $stopWords = $this->createStub(StopWords::class);
        $stopWords->method('checkBannedWord')->willReturn(true);

        $controller = $this->createController(
            faq: $faq,
            comments: $comments,
            stopWords: $stopWords,
            notification: $notification,
        );
        [$session, $csrfToken] = $this->createValidCsrfSession();
        $currentUser = $this->createAuthenticatedUserMock();
        $currentUser->perm = $this->createConfiguredStub(PermissionInterface::class, ['hasPermission' => true]);
        $this->injectControllerState($controller, $currentUser, $session);

        return $controller->create($this->createNewsCommentRequest($csrfToken));
    }

    private function createNewsCommentRequest(string $csrfToken): Request
    {
        return Request::create('/api/comment/create', 'POST', content: json_encode([
            'pmf-csrf-token' => $csrfToken,
            'type' => 'news',
            'newsId' => '5',
            'lang' => 'en',
            'user' => 'Test User',
            'mail' => 'test@example.com',
            'comment_text' => 'Test comment',
            'captcha' => 'ignored-for-logged-in-user',
        ], JSON_THROW_ON_ERROR));
    }

    public function testCreateThrowsExceptionWhenEmailIsInvalid(): void
    {
        $controller = $this->createController();
        [$session, $csrfToken] = $this->createValidCsrfSession();
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $session);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Invalid email address');

        $controller->create(Request::create('/api/comment/create', 'POST', content: json_encode([
            'pmf-csrf-token' => $csrfToken,
            'type' => 'faq',
            'id' => 1,
            'user' => 'Test User',
            'mail' => 'not-an-email',
            'comment_text' => 'Test comment',
        ], JSON_THROW_ON_ERROR)));
    }

    public function testCreateReturnsForbiddenWhenCommentsAreNotAllowed(): void
    {
        $this->configuration->getAll();
        $this->overrideConfigurationValues(['records.allowCommentsForGuests' => '0']);

        $controller = $this->createController();
        $currentUser = $this->createAuthenticatedUserMock(-1);
        $currentUser->perm = $this->createConfiguredStub(PermissionInterface::class, ['hasPermission' => false]);
        $this->injectControllerState($controller, $currentUser, $this->createSession());

        $response = $controller->create(Request::create('/api/comment/create', 'POST', content: json_encode([
            'pmf-csrf-token' => 'token',
            'type' => 'faq',
            'id' => 1,
            'user' => 'Test User',
            'mail' => 'test@example.com',
            'comment_text' => 'Test comment',
        ], JSON_THROW_ON_ERROR)));

        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertArrayHasKey('error', $payload);
    }

    public function testCreateReturnsBadRequestWhenCaptchaValidationFails(): void
    {
        $this->configuration->getAll();
        $this->overrideConfigurationValues(['records.allowCommentsForGuests' => '1']);

        $controller = $this->createController();
        [$session, $csrfToken] = $this->createValidCsrfSession();
        $currentUser = $this->createAuthenticatedUserMock();
        $currentUser->perm = $this->createConfiguredStub(PermissionInterface::class, ['hasPermission' => true]);
        $this->injectControllerState($controller, $currentUser, $session);

        $request = Request::create('/api/comment/create', 'POST', content: json_encode([
            'pmf-csrf-token' => $csrfToken,
            'type' => 'faq',
            'id' => 1,
            'user' => 'Test User',
            'mail' => 'test@example.com',
            'comment_text' => 'Test comment',
            'captcha' => 'invalid',
        ], JSON_THROW_ON_ERROR));

        $response = $controller->create($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertArrayHasKey('error', $payload);
    }

    public function testCreateReturnsBadRequestWhenCommentTargetIdIsInvalid(): void
    {
        $this->configuration->getAll();
        $this->overrideConfigurationValues(['records.allowCommentsForGuests' => '1']);

        $controller = $this->createController();
        [$session, $csrfToken] = $this->createValidCsrfSession();
        $currentUser = $this->createAuthenticatedUserMock();
        $currentUser->perm = $this->createConfiguredStub(PermissionInterface::class, ['hasPermission' => true]);
        $this->injectControllerState($controller, $currentUser, $session);

        $request = Request::create('/api/comment/create', 'POST', content: json_encode([
            'pmf-csrf-token' => $csrfToken,
            'type' => 'faq',
            'id' => 0,
            'user' => 'Test User',
            'mail' => 'test@example.com',
            'comment_text' => 'Test comment',
            'captcha' => 'ignored-for-logged-in-user',
        ], JSON_THROW_ON_ERROR));

        $response = $controller->create($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertArrayHasKey('error', $payload);
    }

    public function testCreateReturnsBadRequestWhenCommentTypeIsUnsupported(): void
    {
        $this->configuration->getAll();
        $this->overrideConfigurationValues(['records.allowCommentsForGuests' => '1']);

        $controller = $this->createController();
        [$session, $csrfToken] = $this->createValidCsrfSession();
        $currentUser = $this->createAuthenticatedUserMock();
        $currentUser->perm = $this->createConfiguredStub(PermissionInterface::class, ['hasPermission' => true]);
        $this->injectControllerState($controller, $currentUser, $session);

        $request = Request::create('/api/comment/create', 'POST', content: json_encode([
            'pmf-csrf-token' => $csrfToken,
            'type' => 'unsupported',
            'id' => 1,
            'user' => 'Test User',
            'mail' => 'test@example.com',
            'comment_text' => 'Test comment',
            'captcha' => 'ignored-for-logged-in-user',
        ], JSON_THROW_ON_ERROR));

        $response = $controller->create($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertArrayHasKey('error', $payload);
    }

    public function testCreateReturnsBadRequestWhenStopWordValidationFails(): void
    {
        $this->configuration->getAll();
        $this->overrideConfigurationValues([
            'records.allowCommentsForGuests' => '1',
            'spam.enableCaptchaCode' => '0',
        ]);

        $stopWords = $this->createStub(StopWords::class);
        $stopWords->method('checkBannedWord')->willReturn(false);

        $controller = $this->createController(stopWords: $stopWords);
        [$session, $csrfToken] = $this->createValidCsrfSession();

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(false);
        $currentUser->method('getUserId')->willReturn(-1);
        $currentUser->perm = $this->createConfiguredStub(PermissionInterface::class, ['hasPermission' => true]);
        $this->injectControllerState($controller, $currentUser, $session);

        $request = Request::create('/api/comment/create', 'POST', content: json_encode([
            'pmf-csrf-token' => $csrfToken,
            'type' => 'faq',
            'id' => 1,
            'user' => 'Test User',
            'mail' => 'test@example.com',
            'comment_text' => 'Test comment',
            'captcha' => 'ignored',
        ], JSON_THROW_ON_ERROR));

        $response = $controller->create($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertArrayHasKey('error', $payload);
    }

    public function testCreateReturnsBadRequestWhenCommentTextIsEmpty(): void
    {
        $this->configuration->getAll();
        $this->overrideConfigurationValues(['records.allowCommentsForGuests' => '1']);

        $controller = $this->createController();
        [$session, $csrfToken] = $this->createValidCsrfSession();
        $currentUser = $this->createAuthenticatedUserMock();
        $currentUser->perm = $this->createConfiguredStub(PermissionInterface::class, ['hasPermission' => true]);
        $this->injectControllerState($controller, $currentUser, $session);

        $request = Request::create('/api/comment/create', 'POST', content: json_encode([
            'pmf-csrf-token' => $csrfToken,
            'type' => 'faq',
            'id' => 1,
            'user' => 'Test User',
            'mail' => 'test@example.com',
            'comment_text' => '',
            'captcha' => 'ignored-for-logged-in-user',
        ], JSON_THROW_ON_ERROR));

        $response = $controller->create($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('Please add your name, your e-mail address and a comment!', $payload['error']);
    }

    /**
     * A comment must never be stored for a FAQ the requester may not see; the response
     * must not reveal whether the record exists.
     */
    public function testCreateReturnsNotFoundWhenFaqIsNotAccessibleForRequester(): void
    {
        $this->configuration->getAll();
        $this->overrideConfigurationValues([
            'records.allowCommentsForGuests' => '1',
            'main.enableCommentEditor' => '0',
        ]);

        $faq = $this->createMock(Faq::class);
        $faq->method('setUser')->willReturnSelf();
        $faq->method('setGroups')->willReturnSelf();
        $faq->expects($this->once())->method('isFaqAccessibleForUser')->with(1, 'en')->willReturn(false);
        $faq->expects($this->never())->method('isActive');

        $comments = $this->createMock(Comments::class);
        $comments->expects($this->never())->method('create');

        $controller = $this->createController(faq: $faq, comments: $comments);
        [$session, $csrfToken] = $this->createValidCsrfSession();
        $currentUser = $this->createAuthenticatedUserMock();
        $currentUser->perm = $this->createConfiguredStub(PermissionInterface::class, ['hasPermission' => true]);
        $this->injectControllerState($controller, $currentUser, $session);

        $request = Request::create('/api/comment/create', 'POST', content: json_encode([
            'pmf-csrf-token' => $csrfToken,
            'type' => 'faq',
            'id' => 1,
            'user' => 'Test User',
            'mail' => 'test@example.com',
            'comment_text' => 'Test comment',
            'captcha' => 'ignored',
        ], JSON_THROW_ON_ERROR));

        $response = $controller->create($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame(Translation::get('msgAccessDenied'), $payload['error']);
    }

    public function testCreateReturnsBadRequestWhenFaqIsInactive(): void
    {
        $this->configuration->getAll();
        $this->overrideConfigurationValues([
            'records.allowCommentsForGuests' => '1',
            'main.enableCommentEditor' => '0',
        ]);

        $faq = $this->createMock(Faq::class);
        $faq->method('setUser')->willReturnSelf();
        $faq->method('setGroups')->willReturnSelf();
        $faq->method('isFaqAccessibleForUser')->willReturn(true);
        $faq->expects($this->once())->method('isActive')->with(1, 'en', 'faq')->willReturn(false);

        $comments = $this->createMock(Comments::class);
        $comments->expects($this->once())->method('isCommentAllowed')->with(1, 'en', 'faq')->willReturn(true);
        $comments->expects($this->never())->method('create');

        $stopWords = $this->createStub(StopWords::class);
        $stopWords->method('checkBannedWord')->willReturn(true);

        $controller = $this->createController(faq: $faq, comments: $comments, stopWords: $stopWords);
        [$session, $csrfToken] = $this->createValidCsrfSession();
        $currentUser = $this->createAuthenticatedUserMock();
        $currentUser->perm = $this->createConfiguredStub(PermissionInterface::class, ['hasPermission' => true]);
        $this->injectControllerState($controller, $currentUser, $session);

        $request = Request::create('/api/comment/create', 'POST', content: json_encode([
            'pmf-csrf-token' => $csrfToken,
            'type' => 'faq',
            'id' => 1,
            'user' => 'Test User',
            'mail' => 'test@example.com',
            'comment_text' => 'Test comment',
            'captcha' => 'ignored',
        ], JSON_THROW_ON_ERROR));

        $response = $controller->create($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('Please add your name, your e-mail address and a comment!', $payload['error']);
    }

    public function testCreateReturnsBadRequestWhenFaqCommentsAreNotAllowedForTarget(): void
    {
        $this->configuration->getAll();
        $this->overrideConfigurationValues([
            'records.allowCommentsForGuests' => '1',
            'main.enableCommentEditor' => '0',
        ]);

        $faq = $this->createMock(Faq::class);
        $faq->method('setUser')->willReturnSelf();
        $faq->method('setGroups')->willReturnSelf();
        $faq->method('isFaqAccessibleForUser')->willReturn(true);
        $faq->expects($this->never())->method('isActive');

        $comments = $this->createMock(Comments::class);
        $comments->expects($this->once())->method('isCommentAllowed')->with(1, 'en', 'faq')->willReturn(false);
        $comments->expects($this->never())->method('create');

        $stopWords = $this->createStub(StopWords::class);
        $stopWords->method('checkBannedWord')->willReturn(true);

        $controller = $this->createController(faq: $faq, comments: $comments, stopWords: $stopWords);
        [$session, $csrfToken] = $this->createValidCsrfSession();

        $currentUser = $this->createAuthenticatedUserMock();
        $currentUser->perm = $this->createConfiguredStub(PermissionInterface::class, ['hasPermission' => true]);
        $this->injectControllerState($controller, $currentUser, $session);

        $request = Request::create('/api/comment/create', 'POST', content: json_encode([
            'pmf-csrf-token' => $csrfToken,
            'type' => 'faq',
            'id' => 1,
            'user' => 'Test User',
            'mail' => 'test@example.com',
            'comment_text' => 'Test comment',
            'captcha' => 'ignored',
        ], JSON_THROW_ON_ERROR));

        $response = $controller->create($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertArrayHasKey('error', $payload);
    }

    public function testCreateReturnsSuccessWhenCommentIsStored(): void
    {
        $this->configuration->getAll();
        $this->overrideConfigurationValues([
            'records.allowCommentsForGuests' => '1',
            'main.enableCommentEditor' => '1',
        ]);

        $faq = $this->createMock(Faq::class);
        $faq->method('setUser')->willReturnSelf();
        $faq->method('setGroups')->willReturnSelf();
        $faq->method('isFaqAccessibleForUser')->willReturn(true);
        $faq->expects($this->once())->method('isActive')->with(1, 'en', 'faq')->willReturn(true);
        $faq->expects($this->once())->method('getFaq')->with(1);

        $comments = $this->createMock(Comments::class);
        $comments->expects($this->once())->method('isCommentAllowed')->with(1, 'en', 'faq')->willReturn(true);
        $comments
            ->expects($this->once())
            ->method('create')
            ->with($this->callback(static function ($comment): bool {
                return $comment->getRecordId() === 1
                && $comment->getType() === 'faq'
                && $comment->getUsername() === 'Test User'
                && $comment->getEmail() === 'test@example.com'
                && str_contains($comment->getComment(), '<strong>Hello</strong>');
            }))
            ->willReturn(true);

        $stopWords = $this->createStub(StopWords::class);
        $stopWords->method('checkBannedWord')->willReturn(true);

        $notification = $this->createMock(Notification::class);
        $notification->expects($this->once())->method('sendFaqCommentNotification');

        $gravatar = $this->createMock(Gravatar::class);
        $gravatar
            ->expects($this->once())
            ->method('getImageUrl')
            ->with('test@example.com', ['size' => 50, 'default' => 'mm'])
            ->willReturn('https://secure.gravatar.com/avatar/test');

        $controller = $this->createController(
            faq: $faq,
            comments: $comments,
            stopWords: $stopWords,
            notification: $notification,
            gravatar: $gravatar,
        );
        [$session, $csrfToken] = $this->createValidCsrfSession();
        $currentUser = $this->createAuthenticatedUserMock();
        $currentUser->perm = $this->createConfiguredStub(PermissionInterface::class, ['hasPermission' => true]);
        $this->injectControllerState($controller, $currentUser, $session);

        $request = Request::create('/api/comment/create', 'POST', content: json_encode([
            'pmf-csrf-token' => $csrfToken,
            'type' => 'faq',
            'id' => 1,
            'user' => 'Test User',
            'mail' => 'test@example.com',
            'comment_text' => '<strong>Hello</strong> world',
            'captcha' => 'ignored-for-logged-in-user',
        ], JSON_THROW_ON_ERROR));

        $response = $controller->create($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('Test User', $payload['commentData']['username']);
        self::assertSame('https://secure.gravatar.com/avatar/test', $payload['commentData']['gravatarUrl']);
        self::assertArrayHasKey('success', $payload);
    }

    public function testCreateReturnsBadRequestWhenCommentCreateFailsAfterValidation(): void
    {
        $this->configuration->getAll();
        $this->overrideConfigurationValues([
            'records.allowCommentsForGuests' => '1',
            'main.enableCommentEditor' => '0',
        ]);

        $faq = $this->createMock(Faq::class);
        $faq->method('setUser')->willReturnSelf();
        $faq->method('setGroups')->willReturnSelf();
        $faq->method('isFaqAccessibleForUser')->willReturn(true);
        $faq->expects($this->once())->method('isActive')->with(1, 'en', 'faq')->willReturn(true);
        $faq->expects($this->never())->method('getFaq');

        $comments = $this->createMock(Comments::class);
        $comments->expects($this->once())->method('isCommentAllowed')->with(1, 'en', 'faq')->willReturn(true);
        $comments->expects($this->once())->method('create')->willReturn(false);

        $stopWords = $this->createStub(StopWords::class);
        $stopWords->method('checkBannedWord')->willReturn(true);

        $controller = $this->createController(faq: $faq, comments: $comments, stopWords: $stopWords);
        [$session, $csrfToken] = $this->createValidCsrfSession();
        $currentUser = $this->createAuthenticatedUserMock();
        $currentUser->perm = $this->createConfiguredStub(PermissionInterface::class, ['hasPermission' => true]);
        $this->injectControllerState($controller, $currentUser, $session);

        $request = Request::create('/api/comment/create', 'POST', content: json_encode([
            'pmf-csrf-token' => $csrfToken,
            'type' => 'faq',
            'id' => 1,
            'user' => 'Test User',
            'mail' => 'test@example.com',
            'comment_text' => 'Hello world',
            'captcha' => 'ignored-for-logged-in-user',
        ], JSON_THROW_ON_ERROR));

        $response = $controller->create($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertArrayHasKey('error', $payload);
    }

    public function testCreateStoresSanitizedHtmlCommentForLoggedInUser(): void
    {
        $this->configuration->getAll();
        $this->overrideConfigurationValues([
            'records.allowCommentsForGuests' => '1',
            'main.enableCommentEditor' => '1',
        ]);

        $faq = $this->createMock(Faq::class);
        $faq->method('setUser')->willReturnSelf();
        $faq->method('setGroups')->willReturnSelf();
        $faq->method('isFaqAccessibleForUser')->willReturn(true);
        $faq->expects($this->once())->method('isActive')->with(1, 'en', 'faq')->willReturn(true);
        $faq->expects($this->once())->method('getFaq')->with(1);

        $comments = $this->createMock(Comments::class);
        $comments->expects($this->once())->method('isCommentAllowed')->with(1, 'en', 'faq')->willReturn(true);
        $comments
            ->expects($this->once())
            ->method('create')
            ->with($this->callback(static function ($comment): bool {
                return $comment->getComment() === '<a title="safe">Click</a><strong>OK</strong>';
            }))
            ->willReturn(true);

        $stopWords = $this->createStub(StopWords::class);
        $stopWords->method('checkBannedWord')->willReturn(true);

        $notification = $this->createMock(Notification::class);
        $notification->expects($this->once())->method('sendFaqCommentNotification');

        $gravatar = $this->createMock(Gravatar::class);
        $gravatar
            ->expects($this->once())
            ->method('getImageUrl')
            ->with('test@example.com', ['size' => 50, 'default' => 'mm'])
            ->willReturn('https://secure.gravatar.com/avatar/guest');

        $controller = $this->createController(
            faq: $faq,
            comments: $comments,
            stopWords: $stopWords,
            notification: $notification,
            gravatar: $gravatar,
        );
        [$session, $csrfToken] = $this->createValidCsrfSession();

        $currentUser = $this->createAuthenticatedUserMock();
        $currentUser->perm = $this->createConfiguredStub(PermissionInterface::class, ['hasPermission' => true]);
        $this->injectControllerState($controller, $currentUser, $session);

        $request = Request::create('/api/comment/create', 'POST', content: json_encode([
            'pmf-csrf-token' => $csrfToken,
            'type' => 'faq',
            'id' => 1,
            'user' => 'Test User',
            'mail' => 'test@example.com',
            'comment_text' => '<a href="javascript:alert(1)" title="safe" onclick="evil()">Click</a><strong>OK</strong>',
            'captcha' => 'ignored-for-logged-in-user',
        ], JSON_THROW_ON_ERROR));

        $response = $controller->create($request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('<a title="safe">Click</a><strong>OK</strong>', $payload['commentData']['comment']);
        self::assertArrayHasKey('success', $payload);
    }

    /**
     * A guest whose display name and e-mail address both belong to a registered user must receive the
     * exact same response as any other guest, while the comment itself is not stored. This is the
     * regression guard for the account-enumeration report.
     */
    public function testCreateDiscardsGuestCommentWithRegisteredIdentityButReturnsUniformResponse(): void
    {
        $user = $this->createStub(User::class);
        $user->method('checkDisplayName')->willReturn(true);
        $user->method('checkMailAddress')->willReturn(true);

        $comments = $this->createMock(Comments::class);
        $comments->method('isCommentAllowed')->willReturn(true);
        $comments->expects($this->never())->method('create');

        $notification = $this->createMock(Notification::class);
        $notification->expects($this->never())->method('sendFaqCommentNotification');

        $response = $this->createGuestComment(
            $user,
            $comments,
            $notification,
            'Registered User',
            'registered@example.com',
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame($this->expectedGuestSuccessPayload('Registered User'), $payload);
    }

    public function testCreateStoresGuestCommentWithUnknownIdentity(): void
    {
        $user = $this->createStub(User::class);
        $user->method('checkDisplayName')->willReturn(false);
        $user->method('checkMailAddress')->willReturn(false);

        $comments = $this->createMock(Comments::class);
        $comments->method('isCommentAllowed')->willReturn(true);
        $comments->expects($this->once())->method('create')->willReturn(true);

        $notification = $this->createMock(Notification::class);
        $notification->expects($this->once())->method('sendFaqCommentNotification');

        $response = $this->createGuestComment($user, $comments, $notification, 'Unknown Guest', 'guest@example.com');
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame($this->expectedGuestSuccessPayload('Unknown Guest'), $payload);
    }

    /**
     * Only a full match of display name AND e-mail address is treated as a registered identity.
     */
    public function testCreateStoresGuestCommentWithPartialIdentityMatch(): void
    {
        $user = $this->createStub(User::class);
        $user->method('checkDisplayName')->willReturn(true);
        $user->method('checkMailAddress')->willReturn(false);

        $comments = $this->createMock(Comments::class);
        $comments->method('isCommentAllowed')->willReturn(true);
        $comments->expects($this->once())->method('create')->willReturn(true);

        $response = $this->createGuestComment(
            $user,
            $comments,
            $this->createStub(Notification::class),
            'Registered User',
            'other@example.com',
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame($this->expectedGuestSuccessPayload('Registered User'), $payload);
    }

    public function testCreateNeverReturnsConflictForGuestCommentWithRegisteredIdentity(): void
    {
        $user = $this->createStub(User::class);
        $user->method('checkDisplayName')->willReturn(true);
        $user->method('checkMailAddress')->willReturn(true);

        $comments = $this->createStub(Comments::class);
        $comments->method('isCommentAllowed')->willReturn(true);

        $response = $this->createGuestComment(
            $user,
            $comments,
            $this->createStub(Notification::class),
            'Registered User',
            'registered@example.com',
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertNotSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        self::assertArrayNotHasKey('error', $payload);
    }

    private function createGuestComment(
        User $user,
        Comments $comments,
        Notification $notification,
        string $username,
        string $email,
    ): Response {
        $this->configuration->getAll();
        $this->overrideConfigurationValues([
            'records.allowCommentsForGuests' => '1',
            'main.enableCommentEditor' => '0',
            'spam.enableCaptchaCode' => '0',
        ]);

        $faq = $this->createStub(Faq::class);
        $faq->method('setUser')->willReturnSelf();
        $faq->method('setGroups')->willReturnSelf();
        $faq->method('isFaqAccessibleForUser')->willReturn(true);
        $faq->method('isActive')->willReturn(true);

        $stopWords = $this->createStub(StopWords::class);
        $stopWords->method('checkBannedWord')->willReturn(true);

        $gravatar = $this->createStub(Gravatar::class);
        $gravatar->method('getImageUrl')->willReturn('https://secure.gravatar.com/avatar/guest');

        $controller = $this->createController(
            faq: $faq,
            comments: $comments,
            stopWords: $stopWords,
            user: $user,
            notification: $notification,
            gravatar: $gravatar,
        );
        [$session, $csrfToken] = $this->createValidCsrfSession();

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->method('isLoggedIn')->willReturn(false);
        $currentUser->method('getUserId')->willReturn(-1);
        $currentUser->perm = $this->createConfiguredStub(PermissionInterface::class, ['hasPermission' => true]);
        $this->injectControllerState($controller, $currentUser, $session);

        $request = Request::create(
            '/api/comment/create',
            'POST',
            [],
            [],
            [],
            ['REQUEST_TIME' => 1758355200],
            json_encode([
                'pmf-csrf-token' => $csrfToken,
                'type' => 'faq',
                'id' => 1,
                'user' => $username,
                'mail' => $email,
                'comment_text' => 'probe',
                'captcha' => '',
            ], JSON_THROW_ON_ERROR),
        );

        return $controller->create($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function expectedGuestSuccessPayload(string $username): array
    {
        return [
            'success' => Translation::get(key: 'msgCommentThanks'),
            'commentData' => [
                'username' => $username,
                'comment' => 'probe',
                'date' => '1758355200',
                'gravatarUrl' => 'https://secure.gravatar.com/avatar/guest',
            ],
        ];
    }

    public function testACommentOnAVisibleNewsPageIsStored(): void
    {
        $this->insertCustomPage(7001, 'news', 1);

        $response = $this->createPageComment(7001);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(1, $this->countComments());
        self::assertSame(1, $this->countComments('page', 7001));
    }

    public function testACommentOnAnExpiredNewsPageIsRefused(): void
    {
        $this->insertCustomPage(7002, 'news', 1, expires: '2000-01-01 00:00:00');

        $response = $this->createPageComment(7002);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame(0, $this->countComments());
    }

    public function testACommentOnAnInactiveNewsPageIsRefused(): void
    {
        $this->insertCustomPage(7003, 'news', 1, active: 'n');

        $response = $this->createPageComment(7003);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame(0, $this->countComments());
    }

    public function testACommentOnANewsPageWithCommentsOffIsRefused(): void
    {
        $this->insertCustomPage(7004, 'news', 0);

        $response = $this->createPageComment(7004);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(0, $this->countComments());
    }

    public function testACommentOnAPlainPageIsRefused(): void
    {
        $this->insertCustomPage(7005, 'page', 1);

        $response = $this->createPageComment(7005);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(0, $this->countComments());
    }

    public function testACommentOnAnUnknownPageIsRefused(): void
    {
        $response = $this->createPageComment(7999);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame(0, $this->countComments());
    }

    private function createPageComment(int $pageId): Response
    {
        $this->overrideConfigurationValues(['main.enableCommentEditor' => '0']);

        $stopWords = $this->createStub(StopWords::class);
        $stopWords->method('checkBannedWord')->willReturn(true);

        $controller = $this->createController(
            comments: new Comments($this->configuration),
            stopWords: $stopWords,
            customPage: new CustomPage($this->configuration),
        );
        [$session, $csrfToken] = $this->createValidCsrfSession();
        $currentUser = $this->createAuthenticatedUserMock();
        $currentUser->perm = $this->createConfiguredStub(PermissionInterface::class, ['hasPermission' => true]);
        $this->injectControllerState($controller, $currentUser, $session);

        return $controller->create(Request::create('/api/comment/create', 'POST', content: json_encode([
            'pmf-csrf-token' => $csrfToken,
            'type' => 'page',
            'id' => $pageId,
            'user' => 'Test User',
            'mail' => 'test@example.com',
            'comment_text' => 'Test comment',
            'captcha' => 'ignored-for-logged-in-user',
        ], JSON_THROW_ON_ERROR)));
    }

    private function insertCustomPage(
        int $id,
        string $pageType,
        int $allowComments,
        string $active = 'y',
        ?string $expires = null,
    ): void {
        $this->configuration->getDb()->query(sprintf(
            "INSERT INTO %sfaqcustompages (id, lang, page_title, slug, content, author_name, author_email, active,
                created, seo_robots, page_type, expires, allow_comments)
             VALUES (%d, 'en', 'Title', 'slug-%d', 'Content', 'Author', 'author@example.com', '%s',
                '2026-01-01 00:00:00', 'index,follow', '%s', %s, %d)",
            Database::getTablePrefix(),
            $id,
            $id,
            $active,
            $pageType,
            $expires === null ? 'NULL' : "'" . $expires . "'",
            $allowComments,
        ));
    }

    private function countComments(?string $type = null, ?int $recordId = null): int
    {
        $where = $type === null ? '' : sprintf(" WHERE type = '%s' AND id = %d", $type, (int) $recordId);
        $db = $this->configuration->getDb();
        $row = $db->fetchObject($db->query(sprintf(
            'SELECT COUNT(*) AS total FROM %sfaqcomments%s',
            Database::getTablePrefix(),
            $where,
        )));

        return (int) $row->total;
    }
}
