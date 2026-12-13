<?php

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Faq;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[AllowMockObjectsWithoutExpectations]
class AttachmentControllerTest extends TestCase
{
    private Configuration $configuration;

    protected function setUp(): void
    {
        $instance = new ReflectionProperty(Token::class, 'instance');
        $instance->setValue(null, null);
        $_COOKIE = [];

        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();

        $dbHandle = new Sqlite3();
        $dbHandle->connect(PMF_TEST_DIR . '/test.db', '', '');
        $this->configuration = new Configuration($dbHandle);
        $language = new Language($this->configuration, $this->createStub(Session::class));
        $language->setLanguageFromConfiguration('en');
        $this->configuration->setLanguage($language);
    }

    protected function tearDown(): void
    {
        $instance = new ReflectionProperty(Token::class, 'instance');
        $instance->setValue(null, null);
        $_COOKIE = [];
    }

    /**
     * @param PermissionType[]|null $grantedPermissions Rights the acting user holds, null grants every right
     * @param bool $faqLanguageExists Whether the FAQ exists in the requested language
     * @param bool $faqExists Whether the FAQ exists in any language
     */
    private function buildController(
        Session $session,
        ?array $grantedPermissions = null,
        bool $faqLanguageExists = true,
        bool $faqExists = true,
    ): AttachmentController {
        $faq = $this->createStub(Faq::class);
        $faq->method('hasTranslation')->willReturn($faqLanguageExists);
        $faq->method('hasOtherTranslations')->willReturn($faqExists);

        $controller = (new ReflectionClass(AttachmentController::class))->newInstanceWithoutConstructor();

        $container = $this->createMock(ContainerBuilder::class);
        $container
            ->method('get')
            ->willReturnCallback(static function (string $id) use ($session, $faq) {
                return match ($id) {
                    'session' => $session,
                    'phpmyfaq.faq' => $faq,
                    default => null,
                };
            });

        $perm = $this->createMock(PermissionInterface::class);
        $perm->method('hasPermission')->willReturnCallback(static function (int $userId, mixed $right) use (
            $grantedPermissions,
        ): bool {
            if ($grantedPermissions === null) {
                return true;
            }

            return in_array(
                $right,
                array_map(
                    static fn(PermissionType $permissionType): string => $permissionType->value,
                    $grantedPermissions,
                ),
                strict: true,
            );
        });

        $actingUser = $this->createMock(CurrentUser::class);
        $actingUser->perm = $perm;
        $actingUser->method('isLoggedIn')->willReturn(true);
        $actingUser->method('getUserId')->willReturn(1);

        $parent = (new ReflectionClass(AttachmentController::class))->getParentClass();
        $parent->getProperty('container')->setValue($controller, $container);
        $parent->getProperty('configuration')->setValue($controller, $this->configuration);
        $parent->getProperty('currentUser')->setValue($controller, $actingUser);

        return $controller;
    }

    private function primeCsrf(Session $session, string $page): string
    {
        $tokenValue = 'unit-test-token-' . bin2hex(random_bytes(8));
        $cookieName = 'pmf-csrf-token-' . substr(md5($page), 0, 10);

        $reflection = new ReflectionClass(Token::class);
        $token = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('session')->setValue($token, $session);
        $token->setPage($page);
        $token->setExpiry(time() + 3600);
        $token->setSessionToken($tokenValue);
        $token->setCookieToken($tokenValue);

        $session->set('pmf-csrf-token.' . $page, $token);
        $_COOKIE[$cookieName] = $tokenValue;

        return $tokenValue;
    }

    /**
     * The upload endpoint is multipart/form-data, so the token arrives as a
     * regular POST field named "pmf-csrf-token".
     *
     * @param array<string, string> $post
     */
    private function uploadRequest(array $post): Request
    {
        return new Request([], $post);
    }

    public function testUploadRejectsInvalidCsrfToken(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $this->primeCsrf($session, 'upload-attachment');

        $controller = $this->buildController($session);

        $response = $controller->upload($this->uploadRequest([
            'pmf-csrf-token' => 'wrong-token',
            'record_id' => '1',
            'record_lang' => 'en',
        ]));

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    public function testUploadRejectsMissingCsrfToken(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $this->primeCsrf($session, 'upload-attachment');

        $controller = $this->buildController($session);

        $response = $controller->upload($this->uploadRequest([
            'record_id' => '1',
            'record_lang' => 'en',
        ]));

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    /**
     * With a valid CSRF token the request passes the token gate and proceeds to
     * input validation. Without any files this yields a 400 (not a 401), proving
     * the token check accepts a valid token rather than blocking every upload.
     */
    public function testUploadWithValidCsrfTokenPassesTokenGate(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrf = $this->primeCsrf($session, 'upload-attachment');

        $controller = $this->buildController($session);

        $response = $controller->upload($this->uploadRequest([
            'pmf-csrf-token' => $csrf,
            'record_id' => '1',
            'record_lang' => 'en',
        ]));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    /**
     * Active content is refused before anything is stored: an SVG with a script handler is
     * plain text for finfo, so the extension has to be denied as well.
     */
    public function testUploadRejectsActiveContentByExtension(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrf = $this->primeCsrf($session, 'upload-attachment');

        $controller = $this->buildController($session);

        $path = tempnam(sys_get_temp_dir(), 'pmf-attachment-');
        file_put_contents($path, 'plain text content');

        try {
            $request = new Request(
                [],
                ['pmf-csrf-token' => $csrf, 'record_id' => '1', 'record_lang' => 'en'],
                [],
                [],
                ['filesToUpload' => [new UploadedFile($path, 'drawing.svg', 'text/plain', null, true)]],
            );

            $response = $controller->upload($request);
        } finally {
            unlink($path);
        }

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertStringContainsString('.svg', (string) $response->getContent());
    }

    /**
     * Builds an upload request carrying one harmless text file.
     */
    private function uploadRequestWithFile(string $csrf, string $path): Request
    {
        return new Request(
            [],
            ['pmf-csrf-token' => $csrf, 'record_id' => '1', 'record_lang' => 'en'],
            [],
            [],
            ['filesToUpload' => [new UploadedFile($path, 'note.txt', 'text/plain', null, true)]],
        );
    }

    /**
     * @param PermissionType[] $grantedPermissions
     */
    private function assertUploadIsForbidden(array $grantedPermissions, bool $faqLanguageExists, bool $faqExists): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrf = $this->primeCsrf($session, 'upload-attachment');

        $controller = $this->buildController($session, $grantedPermissions, $faqLanguageExists, $faqExists);

        $path = tempnam(sys_get_temp_dir(), 'pmf-attachment-');
        file_put_contents($path, 'plain text content');

        try {
            $this->expectException(ForbiddenException::class);
            $controller->upload($this->uploadRequestWithFile($csrf, $path));
        } finally {
            unlink($path);
        }
    }

    /**
     * ATTACHMENT_ADD alone must not allow changing the attachment list of an existing FAQ:
     * the user also needs the right to edit that FAQ.
     */
    public function testUploadToExistingFaqRequiresFaqEditPermission(): void
    {
        $this->assertUploadIsForbidden(
            [PermissionType::ATTACHMENT_ADD, PermissionType::FAQ_ADD, PermissionType::FAQ_TRANSLATE],
            faqLanguageExists: true,
            faqExists: true,
        );
    }

    /**
     * Attaching to a language the FAQ does not have yet is only possible while translating it.
     */
    public function testUploadToNewTranslationRequiresFaqTranslatePermission(): void
    {
        $this->assertUploadIsForbidden(
            [PermissionType::ATTACHMENT_ADD, PermissionType::FAQ_ADD],
            faqLanguageExists: false,
            faqExists: true,
        );
    }

    /**
     * The editor of a new FAQ uploads against the upcoming FAQ ID, which requires FAQ_ADD.
     */
    public function testUploadToNewFaqRequiresFaqAddPermission(): void
    {
        $this->assertUploadIsForbidden([PermissionType::ATTACHMENT_ADD], faqLanguageExists: false, faqExists: false);
    }

    /**
     * With FAQ_EDIT the request passes the authorization gate and reaches the file checks.
     */
    public function testUploadToExistingFaqWithFaqEditPermissionPassesAuthorization(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $csrf = $this->primeCsrf($session, 'upload-attachment');

        $controller = $this->buildController($session, [PermissionType::ATTACHMENT_ADD, PermissionType::FAQ_EDIT]);

        $path = tempnam(sys_get_temp_dir(), 'pmf-attachment-');
        file_put_contents($path, 'plain text content');

        try {
            $request = new Request(
                [],
                ['pmf-csrf-token' => $csrf, 'record_id' => '1', 'record_lang' => 'en'],
                [],
                [],
                ['filesToUpload' => [new UploadedFile($path, 'drawing.svg', 'text/plain', null, true)]],
            );

            $response = $controller->upload($request);
        } finally {
            unlink($path);
        }

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertStringContainsString('.svg', (string) $response->getContent());
    }
}
