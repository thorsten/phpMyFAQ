<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend\Api;

use phpMyFAQ\CategoryAccessTestTrait;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Translation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[CoversClass(BookmarkController::class)]
#[UsesNamespace('phpMyFAQ')]
final class BookmarkControllerAuthenticatedTest extends ApiControllerTestCase
{
    use CategoryAccessTestTrait;

    public function testCreateThrowsExceptionForInvalidJson(): void
    {
        $controller = new BookmarkController();
        $session = $this->createSession();
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $session);

        $this->expectException(\JsonException::class);

        $controller->create(new Request([], [], [], [], [], [], ''));
    }

    public function testDeleteThrowsExceptionForInvalidJson(): void
    {
        $controller = new BookmarkController();
        $session = $this->createSession();
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $session);

        $this->expectException(\JsonException::class);

        $controller->delete(new Request([], [], [], [], [], [], ''));
    }

    public function testDeleteAllThrowsExceptionForInvalidJson(): void
    {
        $controller = new BookmarkController();
        $session = $this->createSession();
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $session);

        $this->expectException(\JsonException::class);

        $controller->deleteAll(new Request([], [], [], [], [], [], ''));
    }

    public function testCreateReturnsBadRequestWhenTheBookmarkIdIsMissing(): void
    {
        $controller = new BookmarkController();
        $session = $this->createSession();
        $csrfToken = Token::getInstance($session)->getTokenString('add-bookmark');
        $_COOKIE[sprintf('%s-%s', Token::PMF_SESSION_NAME, substr(md5('add-bookmark'), 0, 10))] = $csrfToken;
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $session);

        $response = $controller->create(new Request([], [], [], [], [], [], '{"csrfToken":"' . $csrfToken . '"}'));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testDeleteReturnsBadRequestWhenTheBookmarkIdIsMissing(): void
    {
        $controller = new BookmarkController();
        $session = $this->createSession();
        $csrfToken = Token::getInstance($session)->getTokenString('delete-bookmark');
        $_COOKIE[sprintf('%s-%s', Token::PMF_SESSION_NAME, substr(md5('delete-bookmark'), 0, 10))] = $csrfToken;
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $session);

        $response = $controller->delete(new Request([], [], [], [], [], [], '{"csrfToken":"' . $csrfToken . '"}'));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testCreateReturnsUnauthorizedWhenTheCsrfTokenIsMissing(): void
    {
        $controller = new BookmarkController();
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $this->createSession());

        $response = $controller->create(new Request([], [], [], [], [], [], '{"id":1}'));

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(
            ['error' => Translation::get(key: 'ad_msg_noauth')],
            json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testDeleteReturnsUnauthorizedWhenTheCsrfTokenIsMissing(): void
    {
        $controller = new BookmarkController();
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $this->createSession());

        $response = $controller->delete(new Request([], [], [], [], [], [], '{"id":1}'));

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(
            ['error' => Translation::get(key: 'ad_msg_noauth')],
            json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testCreateReturnsSuccessForValidBookmarkRequest(): void
    {
        $this->seedPublishedFaq(1);

        $controller = new BookmarkController();
        $session = $this->createSession();
        $csrfToken = Token::getInstance($session)->getTokenString('add-bookmark');
        $_COOKIE[sprintf('%s-%s', Token::PMF_SESSION_NAME, substr(md5('add-bookmark'), 0, 10))] = $csrfToken;
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $session);

        $response = $controller->create(
            new Request([], [], [], [], [], [], '{"id":1,"csrfToken":"' . $csrfToken . '"}'),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('success', $payload);
        self::assertArrayHasKey('csrfToken', $payload);
    }

    /**
     * A bookmark must never be stored for a FAQ the requester may not see; the response
     * must not reveal whether the record exists.
     */
    public function testCreateReturnsNotFoundForFaqTheRequesterMayNotSee(): void
    {
        self::assertNotFalse(
            $this->configuration
                ->getDb()
                ->query(
                    "INSERT INTO faqdata (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content, author, email, comment, updated, date_start, date_end)
             VALUES (77, 'en', 1077, 0, 'draft', 0, '', 'Secret draft', 'Answer', 'Admin', 'admin@example.com', 'y', '20260301120000', '00000000000000', '99991231235959')",
                ),
        );
        self::assertNotFalse(
            $this->configuration->getDb()->query('INSERT INTO faqdata_user (record_id, user_id) VALUES (77, -1)'),
        );

        $controller = new BookmarkController();
        $session = $this->createSession();
        $csrfToken = Token::getInstance($session)->getTokenString('add-bookmark');
        $_COOKIE[sprintf('%s-%s', Token::PMF_SESSION_NAME, substr(md5('add-bookmark'), 0, 10))] = $csrfToken;
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $session);

        $response = $controller->create(
            new Request([], [], [], [], [], [], '{"id":77,"csrfToken":"' . $csrfToken . '"}'),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame(Translation::get('msgAccessDenied'), $payload['error']);
        self::assertSame(
            0,
            $this->configuration
                ->getDb()
                ->numRows($this->configuration->getDb()->query('SELECT faqid FROM faqbookmarks WHERE faqid = 77')),
        );
    }

    public function testCreateReturnsUnauthorizedForInvalidCsrfToken(): void
    {
        $controller = new BookmarkController();
        $session = $this->createSession();
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $session);

        $response = $controller->create(new Request([], [], [], [], [], [], '{"id":1,"csrfToken":"invalid"}'));

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertStringContainsString('error', (string) $response->getContent());
    }

    public function testCreateReturnsBadRequestForInvalidBookmarkId(): void
    {
        $controller = new BookmarkController();
        $session = $this->createSession();
        $csrfToken = Token::getInstance($session)->getTokenString('add-bookmark');
        $_COOKIE[sprintf('%s-%s', Token::PMF_SESSION_NAME, substr(md5('add-bookmark'), 0, 10))] = $csrfToken;
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $session);

        $response = $controller->create(
            new Request([], [], [], [], [], [], '{"id":"not-a-number","csrfToken":"' . $csrfToken . '"}'),
        );

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertStringContainsString('error', (string) $response->getContent());
    }

    public function testDeleteReturnsSuccessForExistingBookmark(): void
    {
        $this->seedPublishedFaq(1);

        $controller = new BookmarkController();
        $session = $this->createSession();
        $addCsrfToken = Token::getInstance($session)->getTokenString('add-bookmark');
        $_COOKIE[sprintf('%s-%s', Token::PMF_SESSION_NAME, substr(md5('add-bookmark'), 0, 10))] = $addCsrfToken;
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $session);

        $createResponse = $controller->create(
            new Request([], [], [], [], [], [], '{"id":1,"csrfToken":"' . $addCsrfToken . '"}'),
        );
        self::assertSame(Response::HTTP_OK, $createResponse->getStatusCode());

        $deleteCsrfToken = Token::getInstance($session)->getTokenString('delete-bookmark');
        $_COOKIE[sprintf('%s-%s', Token::PMF_SESSION_NAME, substr(md5('delete-bookmark'), 0, 10))] = $deleteCsrfToken;

        $response = $controller->delete(
            new Request([], [], [], [], [], [], '{"id":1,"csrfToken":"' . $deleteCsrfToken . '"}'),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('success', $payload);
        self::assertArrayHasKey('csrfToken', $payload);
    }

    public function testDeleteAllReturnsUnauthorizedForInvalidCsrfToken(): void
    {
        $controller = new BookmarkController();
        $session = $this->createSession();
        Token::getInstance($session)->getTokenString('delete-all-bookmarks');
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $session);

        $response = $controller->deleteAll(new Request([], [], [], [], [], [], '{"csrfToken":"invalid"}'));

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertStringContainsString('error', (string) $response->getContent());
    }

    public function testDeleteAllReturnsSuccessWhenUserHasNoBookmarks(): void
    {
        $controller = new BookmarkController();
        $session = $this->createSession();
        $deleteAllCsrfToken = Token::getInstance($session)->getTokenString('delete-all-bookmarks');
        $_COOKIE[sprintf('%s-%s', Token::PMF_SESSION_NAME, substr(md5('delete-all-bookmarks'), 0, 10))] =
            $deleteAllCsrfToken;
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $session);

        $response = $controller->deleteAll(
            new Request([], [], [], [], [], [], '{"csrfToken":"' . $deleteAllCsrfToken . '"}'),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('success', $payload);
    }

    public function testDeleteReturnsBadRequestForInvalidBookmarkId(): void
    {
        $controller = new BookmarkController();
        $session = $this->createSession();
        $deleteCsrfToken = Token::getInstance($session)->getTokenString('delete-bookmark');
        $_COOKIE[sprintf('%s-%s', Token::PMF_SESSION_NAME, substr(md5('delete-bookmark'), 0, 10))] = $deleteCsrfToken;
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $session);

        $response = $controller->delete(
            new Request([], [], [], [], [], [], '{"id":"not-a-number","csrfToken":"' . $deleteCsrfToken . '"}'),
        );

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertStringContainsString('error', (string) $response->getContent());
    }

    public function testDeleteReturnsUnauthorizedForInvalidCsrfToken(): void
    {
        $controller = new BookmarkController();
        $session = $this->createSession();
        Token::getInstance($session)->getTokenString('delete-bookmark');
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $session);

        $response = $controller->delete(new Request([], [], [], [], [], [], '{"id":1,"csrfToken":"invalid"}'));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(Translation::get('ad_msg_noauth'), $payload['error']);
    }

    public function testCreateReturnsBadRequestWhenBookmarkCannotBeStored(): void
    {
        self::assertNotFalse($this->configuration->getDb()->query('DROP TABLE faqbookmarks'));

        $controller = new BookmarkController();
        $session = $this->createSession();
        $csrfToken = Token::getInstance($session)->getTokenString('add-bookmark');
        $_COOKIE[sprintf('%s-%s', Token::PMF_SESSION_NAME, substr(md5('add-bookmark'), 0, 10))] = $csrfToken;
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $session);

        $response = $controller->create(
            new Request([], [], [], [], [], [], '{"id":1,"csrfToken":"' . $csrfToken . '"}'),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('msgError'), $payload['error']);
    }

    public function testDeleteReturnsBadRequestWhenBookmarkCannotBeRemoved(): void
    {
        self::assertNotFalse($this->configuration->getDb()->query('DROP TABLE faqbookmarks'));

        $controller = new BookmarkController();
        $session = $this->createSession();
        $deleteCsrfToken = Token::getInstance($session)->getTokenString('delete-bookmark');
        $_COOKIE[sprintf('%s-%s', Token::PMF_SESSION_NAME, substr(md5('delete-bookmark'), 0, 10))] = $deleteCsrfToken;
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $session);

        $response = $controller->delete(
            new Request([], [], [], [], [], [], '{"id":1,"csrfToken":"' . $deleteCsrfToken . '"}'),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('msgError'), $payload['error']);
    }

    public function testDeleteAllReturnsBadRequestWhenBookmarksCannotBeRemoved(): void
    {
        self::assertNotFalse($this->configuration->getDb()->query('DROP TABLE faqbookmarks'));

        $controller = new BookmarkController();
        $session = $this->createSession();
        $deleteAllCsrfToken = Token::getInstance($session)->getTokenString('delete-all-bookmarks');
        $_COOKIE[sprintf('%s-%s', Token::PMF_SESSION_NAME, substr(md5('delete-all-bookmarks'), 0, 10))] =
            $deleteAllCsrfToken;
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $session);

        $response = $controller->deleteAll(
            new Request([], [], [], [], [], [], '{"csrfToken":"' . $deleteAllCsrfToken . '"}'),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(Translation::get('msgError'), $payload['error']);
    }

    public function testDeleteAllReturnsSuccessWhenBookmarksExist(): void
    {
        $this->seedPublishedFaq(1);

        $controller = new BookmarkController();
        $session = $this->createSession();
        $addCsrfToken = Token::getInstance($session)->getTokenString('add-bookmark');
        $_COOKIE[sprintf('%s-%s', Token::PMF_SESSION_NAME, substr(md5('add-bookmark'), 0, 10))] = $addCsrfToken;
        $this->injectControllerState($controller, $this->createAuthenticatedUserMock(), $session);

        $controller->create(new Request([], [], [], [], [], [], '{"id":1,"csrfToken":"' . $addCsrfToken . '"}'));

        $deleteAllCsrfToken = Token::getInstance($session)->getTokenString('delete-all-bookmarks');
        $_COOKIE[sprintf('%s-%s', Token::PMF_SESSION_NAME, substr(md5('delete-all-bookmarks'), 0, 10))] =
            $deleteAllCsrfToken;

        $response = $controller->deleteAll(
            new Request([], [], [], [], [], [], '{"csrfToken":"' . $deleteAllCsrfToken . '"}'),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertArrayHasKey('success', $payload);
    }

    /**
     * Bookmark::add() refuses FAQs the requester may not see, so a bookmarkable FAQ has to exist.
     */
    private function seedPublishedFaq(int $faqId): void
    {
        self::assertNotFalse(
            $this->configuration
                ->getDb()
                ->query(sprintf(
                    "INSERT INTO faqdata (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content, author, email, comment, updated, date_start, date_end)
             VALUES (%d, 'en', %d, 0, 'published', 0, '', 'Public FAQ', 'Answer', 'Admin', 'admin@example.com', 'y', '20260301120000', '00000000000000', '99991231235959')",
                    $faqId,
                    1000 + $faqId,
                )),
        );
        self::assertNotFalse(
            $this->configuration
                ->getDb()
                ->query(sprintf('INSERT INTO faqdata_user (record_id, user_id) VALUES (%d, -1)', $faqId)),
        );
        self::assertNotFalse(
            $this->configuration
                ->getDb()
                ->query(sprintf('INSERT INTO faqdata_group (record_id, group_id) VALUES (%d, -1)', $faqId)),
        );
        $this->placeFaqInPublicCategory($this->configuration->getDb(), $faqId);
    }
}
