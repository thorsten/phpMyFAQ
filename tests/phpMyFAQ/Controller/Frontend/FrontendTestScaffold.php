<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend;

use DateTime;
use phpMyFAQ\Configuration;
use phpMyFAQ\CustomPage;
use phpMyFAQ\Entity\CustomPageEntity;
use phpMyFAQ\Enums\PageType;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Seo;
use phpMyFAQ\Strings;
use phpMyFAQ\System;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Shared set-up of the controller tests for news pages: a private database copy, a guest user and a container.
 */
trait FrontendTestScaffold
{
    private Configuration $configuration;

    private function prepareConfiguration(): void
    {
        Strings::init('en');
        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();

        $this->configuration = $this->createTestConfiguration();

        $language = new Language($this->configuration, new Session(new MockArraySessionStorage()));
        $language->setLanguageFromConfiguration('en');
        $this->configuration->setLanguage($language);
    }

    private function wire(AbstractFrontController $controller): void
    {
        $permission = $this->createStub(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(false);

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn(false);
        $currentUser->method('isSuperAdmin')->willReturn(false);
        $currentUser->method('getUserId')->willReturn(-1);
        $currentUser->method('getLogin')->willReturn('');
        $currentUser->method('getUserData')->willReturn('');

        $session = new Session(new MockArraySessionStorage());
        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(fn(string $id): mixed => match ($id) {
                'phpmyfaq.configuration' => $this->configuration,
                'phpmyfaq.user.current_user' => $currentUser,
                'session' => $session,
                'phpmyfaq.system' => new System(),
                'phpmyfaq.seo' => new Seo($this->configuration),
                default => null,
            });

        $controller->setContainer($container);
    }

    private function newsPage(int $id, string $title, string $published = '2026-03-01 12:00:00'): CustomPageEntity
    {
        return new CustomPageEntity()
            ->setId($id)
            ->setSlug('news-' . $id)
            ->setPageTitle($title)
            ->setContent('<p>Content of ' . $title . '</p>')
            ->setAuthorName('Jane Author')
            ->setAuthorEmail('jane@example.com')
            ->setActive(true)
            ->setPageType(PageType::News)
            ->setPublished(new DateTime($published))
            ->setCreated(new DateTime($published));
    }

    /**
     * A CustomPage that serves the given news entries the way the repository does: newest first, sliced.
     *
     * @param list<CustomPageEntity> $news
     */
    private function customPageServing(array $news): CustomPage
    {
        $customPage = $this->createStub(CustomPage::class);
        $customPage
            ->method('getVisibleNews')
            ->willReturnCallback(static fn(int $limit, int $offset = 0): array => array_slice($news, $offset, $limit));
        $customPage->method('countVisibleNews')->willReturn(count($news));

        return $customPage;
    }
}
