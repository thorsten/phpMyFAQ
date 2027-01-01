<?php

/**
 * Custom Page Controller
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
 * @since     2026-01-15
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend;

use DateTime;
use phpMyFAQ\Captcha\CaptchaInterface;
use phpMyFAQ\Captcha\Helper\CaptchaHelper;
use phpMyFAQ\Comments;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\CustomPage;
use phpMyFAQ\Date;
use phpMyFAQ\Entity\CommentType;
use phpMyFAQ\Entity\CustomPageEntity;
use phpMyFAQ\Entity\SeoEntity;
use phpMyFAQ\Enums\PageType;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Enums\SeoType;
use phpMyFAQ\Helper\FaqHelper;
use phpMyFAQ\Mail;
use phpMyFAQ\Security\Attribute\PublicAccess;
use phpMyFAQ\Seo;
use phpMyFAQ\Service\Gravatar;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\Translation;
use phpMyFAQ\Utils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Error\LoaderError;

final class CustomPageController extends AbstractFrontController
{
    public function __construct(
        private readonly CustomPage $customPage,
        private readonly FaqHelper $faqHelper,
        private readonly CaptchaInterface $captcha,
        private readonly Date $date,
        private readonly Mail $mail,
        private readonly Gravatar $gravatar,
    ) {
        parent::__construct();
    }

    /**
     * Displays a custom page by its slug
     *
     * @throws Exception|LoaderError|\Exception
     */
    #[Route(path: '/page/{slug}.html', name: 'public.page', requirements: ['slug' => '[a-z0-9\-_]+'], methods: ['GET'])]
    #[PublicAccess]
    public function show(Request $request): Response
    {
        $slug = (string) $request->attributes->get('slug', '');

        if ($slug === '') {
            return $this->render(
                '404.twig',
                [
                    ...$this->getHeader($request),
                ],
                new Response(status: Response::HTTP_NOT_FOUND),
            );
        }

        $language = $this->configuration->getLanguage()->getLanguage();

        // Get page by slug
        $pageEntity = $this->customPage->getBySlug($slug, $language);

        // Not found, inactive or expired: only users who may edit pages get to see it
        if ($pageEntity === null || !$pageEntity->isVisibleAt(new DateTime()) && !$this->mayPreviewHiddenPages()) {
            return $this->render(
                '404.twig',
                [
                    ...$this->getHeader($request),
                ],
                new Response(status: Response::HTTP_NOT_FOUND),
            );
        }

        // Get SEO metadata
        $seo = new Seo($this->configuration);
        $seoQueryEntity = new SeoEntity();
        $seoQueryEntity
            ->setSeoType(SeoType::PAGE)
            ->setReferenceId($pageEntity->getId())
            ->setReferenceLanguage($language);

        try {
            $seoEntity = $seo->get($seoQueryEntity);
            $metaTitle = $this->metaTitleOf($seoEntity->getTitle(), $pageEntity);

            $seoDescription = $seoEntity->getDescription();
            $metaDescription = $seoDescription !== '' && $seoDescription !== '0' ? $seoDescription : '';
        } catch (Exception) {
            // SEO data aren't found, use page defaults
            $metaTitle = $this->metaTitleOf('', $pageEntity);
            $metaDescription = '';
        }

        // Anchor links like the table of contents must point to this page, not to the <base href>
        $currentUrl = sprintf('//%s%s', $request->getHost(), $request->getRequestUri());

        return $this->render('custom-page.twig', [
            ...$this->getHeader($request),
            'pageTitle' => $this->text($pageEntity->getPageTitle()),
            'pageContent' => $this->faqHelper->rewriteUrlFragments($pageEntity->getContent(), $currentUrl),
            'authorName' => $this->text($pageEntity->getAuthorName()),
            'authorEmail' => $pageEntity->getAuthorEmail(),
            'pageCreated' => $pageEntity->getCreated()->format('Y-m-d H:i:s'),
            'pageUpdated' => $pageEntity->getUpdated()?->format('Y-m-d H:i:s'),
            'metaTitle' => $metaTitle,
            'metaDescription' => $metaDescription,
            'canEditPage' => $this->mayPreviewHiddenPages(),
            'editUrl' => sprintf('./admin/page/edit/%d', $pageEntity->getId()),
            ...$this->getNewsVariables($pageEntity),
        ]);
    }

    /**
     * Template variables that only a page of type news has: date, external link and comments.
     *
     * @return array<string, mixed>
     * @throws \Exception
     */
    private function getNewsVariables(CustomPageEntity $pageEntity): array
    {
        if ($pageEntity->getPageType() !== PageType::News) {
            return ['isNews' => false, 'externalLink' => null, 'allowComments' => false];
        }

        $comments = new Comments($this->configuration)->getCommentsData($pageEntity->getId(), CommentType::PAGE);

        $variables = [
            'isNews' => true,
            'publishedDate' => $this->date->format($pageEntity->getPublicationDate()->format('YmdHis')),
            'publishedAt' => $pageEntity->getPublicationDate()->format('Y-m-d H:i:s'),
            'externalLink' => $this->externalLinkOf($pageEntity),
            'allowComments' => false,
            'comments' => $this->prepareCommentsData($comments),
            'msgCommentHeader' => Translation::get(key: 'msgCommentHeader'),
            'msgWriteNoComment' => Translation::get(key: 'msgWriteNoComment'),
            'msgShowMore' => Translation::get(key: 'msgShowMore'),
        ];

        $mayComment =
            $pageEntity->allowsComments()
            && ($this->currentUser->isLoggedIn() || $this->configuration->get('records.allowCommentsForGuests'));
        if (!$mayComment) {
            return $variables;
        }

        return [
            ...$variables,
            'allowComments' => true,
            'pageId' => $pageEntity->getId(),
            'pageLang' => $pageEntity->getLanguage(),
            'msgWriteComment' => Translation::get(key: 'newsWriteComment'),
            'msgNewContentName' => Translation::get(key: 'msgNewContentName'),
            'msgNewContentMail' => Translation::get(key: 'msgNewContentMail'),
            'defaultContentMail' => $this->currentUser->getUserId() > 0 ? $this->currentUser->getUserData('email') : '',
            'defaultContentName' => $this->currentUser->getUserId() > 0
                ? $this->currentUser->getUserData('display_name')
                : '',
            'msgYourComment' => Translation::get(key: 'msgYourComment'),
            'csrfInput' => Token::getInstance($this->session)->getTokenInput('add-comment'),
            'msgCancel' => Translation::get(key: 'ad_gen_cancel'),
            'msgNewContentSubmit' => Translation::get(key: 'msgNewContentSubmit'),
            'captchaFieldset' => CaptchaHelper::getInstance($this->configuration)->renderCaptcha(
                $this->captcha,
                'writecomment',
                Translation::getString(key: 'msgCaptcha'),
                $this->currentUser->isLoggedIn(),
            ),
        ];
    }

    /**
     * Prepares comment data for the Twig macro. The same method exists in NewsController until that
     * controller is removed.
     *
     * @param \phpMyFAQ\Entity\Comment[] $comments
     * @throws \Exception
     * @return array<string, array<array-key, mixed>>
     */
    private function prepareCommentsData(array $comments): array
    {
        $preparedComments = [];
        $gravatarImages = [];
        $safeEmails = [];
        $formattedDates = [];

        foreach ($comments as $comment) {
            $commentId = $comment->getId();
            $preparedComments[] = [
                'id' => $commentId,
                'email' => $comment->getEmail(),
                'username' => Strings::htmlentities($comment->getUsername()),
                'date' => $comment->getDate(),
                'comment' => Utils::parseUrl($comment->getComment()),
            ];

            $gravatarImages[$commentId] = $this->gravatar->getImage($comment->getEmail(), ['class' => 'img-thumbnail']);
            $safeEmails[$commentId] = $this->mail->safeEmail($comment->getEmail());
            $formattedDates[$commentId] = $this->date->format($comment->getDate());
        }

        return [
            'comments' => $preparedComments,
            'gravatarImages' => $gravatarImages,
            'safeEmails' => $safeEmails,
            'formattedDates' => $formattedDates,
        ];
    }

    /**
     * The input filter stores quotes as entities (see Filter::filterSanitizeString()), and Twig escapes every
     * value: decoded once here, a stored value reaches the HTML with exactly one layer of escaping.
     */
    private function text(string $stored): string
    {
        return html_entity_decode($stored, ENT_QUOTES | ENT_HTML5, encoding: 'UTF-8');
    }

    /**
     * The stored SEO title, or the page title when there is none; both as text.
     */
    private function metaTitleOf(?string $seoTitle, CustomPageEntity $pageEntity): string
    {
        $hasSeoTitle = $seoTitle !== null && $seoTitle !== '' && $seoTitle !== '0';

        return $this->text($hasSeoTitle ? $seoTitle : $pageEntity->getPageTitle());
    }

    /**
     * @return array{url: string, title: string, target: string}|null
     */
    private function externalLinkOf(CustomPageEntity $pageEntity): ?array
    {
        $link = $pageEntity->getExternalLink();
        if ($link === null) {
            return null;
        }

        return ['url' => $link->url, 'title' => $this->text($link->title), 'target' => $link->target];
    }

    /**
     * Whether this user may see a page that is inactive or expired. This is no route right: the route is public.
     *
     * @throws Exception
     */
    private function mayPreviewHiddenPages(): bool
    {
        return $this->userMay(PermissionType::PAGE_EDIT);
    }
}
