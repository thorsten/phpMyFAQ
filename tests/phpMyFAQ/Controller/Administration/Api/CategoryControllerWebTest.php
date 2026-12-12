<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Category\CategoryRepository;
use phpMyFAQ\Entity\CategoryEntity;
use phpMyFAQ\Functional\ControllerWebTestCase;
use phpMyFAQ\Session\Token;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Runs a successful category delete through the kernel, so that ObjectCheckListener judges it:
 * a delete that answers without asking the voter fails here instead of passing silently.
 */
#[CoversClass(CategoryController::class)]
#[UsesNamespace('phpMyFAQ')]
#[UsesClass(AbstractAdministrationApiController::class)]
final class CategoryControllerWebTest extends ControllerWebTestCase
{
    public function testAnAdministratorDeletesACategoryThroughTheKernel(): void
    {
        $configuration = $this->getConfiguration('admin-api');
        $categoryId = new CategoryRepository($configuration)->create(
            new CategoryEntity()
                ->setLang('en')
                ->setParentId(0)
                ->setName('Category to delete')
                ->setDescription('Seeded by the web test')
                ->setUserId(1)
                ->setGroupId(-1)
                ->setActive(true)
                ->setShowHome(false)
                ->setImage(''),
        );
        self::assertIsInt($categoryId);

        $session = self::$kernel?->getContainer()->get('session');
        self::assertInstanceOf(SessionInterface::class, $session);
        Token::resetInstanceForTests();
        $csrfToken = Token::getInstance($session)->getTokenString('category');
        $cookieName = 'pmf-csrf-token-' . substr(md5('category'), 0, 10);
        $_COOKIE[$cookieName] = $csrfToken;

        try {
            $response = $this->requestWithContext(
                'admin-api',
                'DELETE',
                '/category/delete',
                [],
                ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
                json_encode([
                    'categoryId' => $categoryId,
                    'language' => 'en',
                    'csrfToken' => $csrfToken,
                ], JSON_THROW_ON_ERROR),
                true,
            );
        } finally {
            unset($_COOKIE[$cookieName]);
            Token::resetInstanceForTests();
        }

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    }
}
