<?php

/**
 * FAQ Controller
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2002-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2002-09-16
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend;

use phpMyFAQ\Bookmark;
use phpMyFAQ\Captcha\CaptchaInterface;
use phpMyFAQ\Captcha\Helper\CaptchaHelperInterface;
use phpMyFAQ\Category;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Date;
use phpMyFAQ\Entity\Comment;
use phpMyFAQ\Entity\SeoEntity;
use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Enums\RatingFeedbackReason;
use phpMyFAQ\Enums\SeoType;
use phpMyFAQ\Faq;
use phpMyFAQ\Faq\FaqCreationService;
use phpMyFAQ\Faq\FaqDisplayService;
use phpMyFAQ\Filter;
use phpMyFAQ\Language;
use phpMyFAQ\Link;
use phpMyFAQ\Link\Util\TitleSlugifier;
use phpMyFAQ\Mail;
use phpMyFAQ\Security\Attribute\MayCheckObject;
use phpMyFAQ\Security\Attribute\PublicAccess;
use phpMyFAQ\Security\ObjectAccess\FaqAction;
use phpMyFAQ\Security\ObjectAccess\StoredFaqInLanguage;
use phpMyFAQ\Seo;
use phpMyFAQ\Service\Gravatar;
use phpMyFAQ\Services;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\Translation;
use phpMyFAQ\Twig\Extensions\LanguageCodeTwigExtension;
use phpMyFAQ\Utils;
use phpMyFAQ\Visits;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Error\LoaderError;
use Twig\Extension\AttributeExtension;
use Twig\TwigFilter;

final class FaqController extends AbstractFrontController
{
    /* @mago-expect lint:excessive-parameter-list - the controller dependencies are injected explicitly */
    public function __construct(
        private readonly CaptchaInterface $captcha,
        private readonly CaptchaHelperInterface $captchaHelper,
        private readonly Faq $faq,
        private readonly Category $category,
        private readonly Bookmark $bookmark,
        private readonly Date $date,
        private readonly Mail $mail,
        private readonly Gravatar $gravatar,
    ) {
        parent::__construct();
    }

    /**
     * Displays the form to add a new FAQ
     *
     * @throws Exception|LoaderError|\Exception
     */
    #[Route(path: '/add-faq.html', name: 'public.faq.add', methods: ['GET'])]
    #[PublicAccess]
    public function add(Request $request): Response
    {
        // Get current groups
        $currentGroups = $this->currentUser->perm->getUserGroups($this->currentUser->getUserId());

        $faqCreationService = new FaqCreationService($this->configuration, $this->currentUser, $currentGroups);

        if (!$faqCreationService->canUserAddFaq()) {
            if ($this->currentUser->getUserId() === -1) {
                return new RedirectResponse($this->configuration->getDefaultUrl() . 'login');
            }

            return new RedirectResponse($this->configuration->getDefaultUrl());
        }

        $selectedQuestion = Filter::filterVar($request->query->get('question'), FILTER_VALIDATE_INT);
        $selectedCategory = Filter::filterVar($request->query->get('cat'), FILTER_VALIDATE_INT, -1);

        $faqData = $faqCreationService->prepareAddFaqData($selectedQuestion, $selectedCategory);

        // Add Twig filter
        $this->addFilter(new TwigFilter('repeat', static fn(
            mixed $string,
            mixed $times,
        ): string => str_repeat((string) $string, max(0, (int) $times))));

        // Prepare template variables
        $templateVars = [
            ...$this->getHeader($request),
            'title' => sprintf(
                '%s - %s',
                Translation::getString(key: 'msgAddContent'),
                $this->configuration->getTitle(),
            ),
            'metaDescription' => sprintf(
                '%s | %s',
                Translation::getString(key: 'msgNewContentHeader'),
                $this->configuration->getTitle(),
            ),
            'msgNewContentHeader' => Translation::get(key: 'msgNewContentHeader'),
            'msgNewContentAddon' => Translation::get(key: 'msgNewContentAddon'),
            'lang' => $this->configuration->getLanguage()->getLanguage(),
            'openQuestionID' => $faqData['selectedQuestion'],
            'defaultContentMail' => $faqCreationService->getDefaultUserEmail(),
            'defaultContentName' => $faqCreationService->getDefaultUserName(),
            'msgNewContentName' => Translation::get(key: 'msgNewContentName'),
            'msgNewContentMail' => Translation::get(key: 'msgNewContentMail'),
            'msgNewContentCategory' => Translation::get(key: 'msgNewContentCategory'),
            'selectedCategory' => $faqData['selectedCategory'],
            'categories' => $faqData['categories'],
            'msgNewContentTheme' => Translation::get(key: 'msgNewContentTheme'),
            'readonly' => $faqData['readonly'],
            'question' => $faqData['question'],
            'msgNewContentArticle' => Translation::get(key: 'msgNewContentArticle'),
            'msgNewContentKeywords' => Translation::get(key: 'msgNewContentKeywords'),
            'msgNewContentLink' => Translation::get(key: 'msgNewContentLink'),
            'captchaFieldset' => $this->captchaHelper->renderCaptcha(
                $this->captcha,
                'add',
                Translation::getString(key: 'msgCaptcha'),
                $this->currentUser->isLoggedIn(),
            ),
            'msgNewContentSubmit' => Translation::get(key: 'msgNewContentSubmit'),
            'enableWysiwygEditor' => $this->configuration->get('main.enableWysiwygEditorFrontend'),
            'currentTimestamp' => $request->server->get('REQUEST_TIME'),
            'msgSeparateKeywordsWithCommas' => Translation::get(key: 'msgSeparateKeywordsWithCommas'),
            'noCategories' => $faqData['noCategories'],
            'msgFormDisabledDueToMissingCategories' => Translation::get(key: 'msgFormDisabledDueToMissingCategories'),
            'displayFullForm' => $faqData['displayFullForm'],
        ];

        // Collect data for displaying form
        $formData = is_array($faqData['formData'] ?? null) ? $faqData['formData'] : [];
        foreach ($formData as $input) {
            if (!$input instanceof \stdClass) {
                continue;
            }

            $active = sprintf('id%d_active', (int) $input->input_id);
            $label = sprintf('id%d_label', (int) $input->input_id);
            $required = sprintf('id%d_required', (int) $input->input_id);
            $templateVars[$active] = (int) $input->input_active !== 0;
            $templateVars[$label] = $input->input_label;
            $templateVars[$required] = (int) $input->input_required !== 0 ? 'required' : '';
        }

        $this->addExtension(new AttributeExtension(LanguageCodeTwigExtension::class));
        return $this->render('add.twig', $templateVars);
    }

    /**
     * Redirects solution_id URLs to the actual FAQ page
     *
     * @throws Exception|\Exception
     */
    #[Route(path: '/solution_id_{solutionId}.html', name: 'public.faq.solution', methods: ['GET'])]
    #[PublicAccess]
    public function solution(Request $request): Response
    {
        $solutionId = Filter::filterVar($request->attributes->get('solutionId'), FILTER_VALIDATE_INT, 0);

        if ($solutionId === 0) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        $this->applyFaqAccessContext($this->faq);

        $faqData = $this->faq->getIdFromSolutionId($solutionId);

        if ($faqData === []) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        // The lookup applies the ACL but not the publication state; the redirect target
        // carries the title as slug, so an unpublished or expired record must stay hidden.
        if (!$this->faq->isFaqAccessibleForUser((int) $faqData['id'], (string) $faqData['lang'])) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        $slug = TitleSlugifier::slug((string) $faqData['question']);

        // Redirect to the canonical FAQ URL
        $url = sprintf(
            '%scontent/%d/%d/%s/%s.html',
            $this->configuration->getDefaultUrl(),
            (int) $faqData['category_id'],
            (int) $faqData['id'],
            (string) $faqData['lang'],
            $slug,
        );

        return new RedirectResponse($url, Response::HTTP_MOVED_PERMANENTLY);
    }

    /**
     * Redirects short content URLs to the full FAQ page
     *
     * @throws Exception|\Exception
     */
    #[Route(path: '/content/{faqId}/{faqLang}', name: 'public.faq.redirect', methods: ['GET'])]
    #[PublicAccess]
    public function contentRedirect(Request $request): Response
    {
        $faqId = Filter::filterVar($request->attributes->get('faqId'), FILTER_VALIDATE_INT, 0);
        $faqLang = Filter::filterVar($request->attributes->get('faqLang'), FILTER_SANITIZE_SPECIAL_CHARS, '');

        if ($faqId === 0 || $faqLang === '') {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        $this->applyFaqAccessContext($this->faq);

        // Query the FAQ data directly for the specified language
        $result = $this->faq->getFaqResult($faqId, $faqLang);

        if ($this->configuration->getDb()->numRows($result) === 0) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        $row = $this->configuration->getDb()->fetchObject($result);
        if (!$row instanceof \stdClass) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        // The query applies the ACL but not the publication state; the redirect target
        // carries the title as slug, so an unpublished or expired record must stay hidden.
        if (!$this->faq->isFaqAccessibleForUser($faqId, $faqLang)) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        // The page refuses a category the requester may not enter, even when another category
        // of the same translation is public: redirect to one the page accepts.
        $categoryId = $this->faq->getReadableCategoryId($faqId, $faqLang);

        if ($categoryId === null) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        $slug = TitleSlugifier::slug((string) $row->thema);

        // Redirect to the canonical FAQ URL
        $url = sprintf(
            '%scontent/%d/%d/%s/%s.html',
            $this->configuration->getDefaultUrl(),
            $categoryId,
            $faqId,
            $faqLang,
            $slug,
        );

        return new RedirectResponse($url, Response::HTTP_MOVED_PERMANENTLY);
    }

    /**
     * Resolves the language of a /content/ URL: the "language" attribute, then "faqLang", then the
     * configured language. A missing attribute filters to an empty string, so the fall-through is
     * explicit. Returns null when the outcome is not a supported language code.
     */
    private function resolveRequestedLanguage(Request $request): ?string
    {
        foreach (['language', 'faqLang'] as $attribute) {
            $candidate = Filter::filterVar($request->attributes->get($attribute), FILTER_SANITIZE_SPECIAL_CHARS, '');
            if ($candidate !== '') {
                return Language::isASupportedLanguage($candidate) ? $candidate : null;
            }
        }

        $configured = $this->configuration->getLanguage()->getLanguage();

        return Language::isASupportedLanguage($configured) ? $configured : null;
    }

    /**
     * Displays a single FAQ article with comments, ratings, and related content
     *
     * @throws Exception|LoaderError|\Exception
     */
    #[Route(
        path: '/content/{categoryId}/{faqId}/{faqLang}/{slug}.html',
        name: 'public.faq.show',
        requirements: ['faqLang' => '[a-z]{2}(?:[_-][a-zA-Z]{2})?'],
        methods: ['GET'],
    )]
    #[PublicAccess]
    #[MayCheckObject(FaqAction::Edit)]
    public function show(Request $request): Response
    {
        // Get parameters
        $categoryId = Filter::filterVar($request->attributes->get('categoryId'), FILTER_VALIDATE_INT, 0);

        // Get faqId from route attributes (new routes) or query parameters (legacy/backward compatibility)
        $faqId = Filter::filterVar($request->attributes->get('faqId'), FILTER_VALIDATE_INT, 0);

        // Get language from route parameter (for /content/ URLs). The language ends up in SQL and
        // in the session: only a phpMyFAQ-supported code is acceptable.
        $requestedLanguage = $this->resolveRequestedLanguage($request);
        if ($requestedLanguage === null) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        // Temporarily set the language in session for this request
        $originalLanguage = $this->session->get('lang');
        if ($requestedLanguage !== $originalLanguage) {
            $this->session->set('lang', $requestedLanguage);
            // Update the static language variable
            Language::$language = $requestedLanguage;
        }

        $solutionId = Filter::filterVar($request->query->get('solution_id'), FILTER_VALIDATE_INT);
        $highlight = Filter::filterVar($request->query->get('highlight'), FILTER_SANITIZE_SPECIAL_CHARS);
        $bookmarkAction = Filter::filterVar($request->query->get('bookmark_action'), FILTER_SANITIZE_SPECIAL_CHARS);
        $bookmarkCsrfToken = Filter::filterVar($request->query->get('csrf'), FILTER_SANITIZE_SPECIAL_CHARS);

        // Initialize core objects
        $faq = new Faq($this->configuration);
        $currentGroups = $this->applyFaqAccessContext($faq);

        // Create a detail service
        $faqDisplayService = new FaqDisplayService(
            $this->configuration,
            $this->currentUser,
            $currentGroups,
            $faq,
            $this->category,
        );

        // Load FAQ data
        $faqId = $faqDisplayService->loadFaq($faqId, $solutionId);

        // Do not disclose a FAQ the requester may not see. loadFaq() also returns
        // non-permitted, inactive, not yet published and expired records, keeping their title,
        // solution ID, author and update date intact and only replacing the answer with a
        // placeholder. Checked before the visit is tracked so hidden records leave no trace.
        if (!$faq->isFaqRecordVisible()) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        // Handle bookmarks only after the visibility check above, otherwise a hidden FAQ could be
        // bookmarked and its title disclosed on the bookmark page. The request must carry the same
        // CSRF token the JSON API expects, otherwise a cross-site link could alter a user's bookmarks.
        $token = Token::getInstance($this->session);
        if ($bookmarkAction === 'add' && $token->verifyToken('add-bookmark', $bookmarkCsrfToken)) {
            $this->bookmark->add($faqId);
        }

        if ($bookmarkAction === 'remove' && $token->verifyToken('delete-bookmark', $bookmarkCsrfToken)) {
            $this->bookmark->remove($faqId);
        }

        // Track visit
        $faqVisits = new Visits($this->configuration);
        $faqVisits->logViews($faqId);

        // Check if category and FAQ are linked
        if (!$this->category->categoryHasLinkToFaq($faqId, $categoryId)) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        // The permissions of the category override those of the FAQ: a FAQ that is public in
        // another category is not shown under one the requester may not enter.
        if (!$faq->isFaqReadableInCategory($faqId, (string) $faq->faqRecord['lang'], $categoryId)) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        // Process content
        $currentUrl = sprintf('//%s%s', $request->getHost(), $request->getRequestUri());
        $question = $faqDisplayService->processQuestion($highlight);
        $answer = $faqDisplayService->processAnswer($currentUrl, $highlight);

        // Get related data
        $attachmentList = $faqDisplayService->getAttachmentList($faqId);
        $renderedCategoryPath = $faqDisplayService->getRenderedCategoryPath($faqId);
        $relatedFaqs = $faqDisplayService->getRelatedFaqs($faqId);
        $numComments = $faqDisplayService->getNumberOfComments();

        // Do not fetch or render comments when the FAQ record is not accessible to the
        // current requester (getFaq() flags a denied/non-visible record with solution_id 42).
        $isFaqAccessible =
            ($faq->faqRecord['solution_id'] ?? null) !== null && 42 !== (int) $faq->faqRecord['solution_id'];
        $comments = $isFaqAccessible ? $faqDisplayService->getCommentsData($faqId) : [];
        $availableLanguages = $faqDisplayService->getAvailableLanguages((int) $faq->faqRecord['id']);
        $tagsHtml = $faqDisplayService->getTagsHtml($faqId);

        $languageUrls = $this->buildLanguageUrls($faq, $availableLanguages, $categoryId, $faqId, $question);

        // Comment permissions
        $expired = $faqDisplayService->isExpired();

        $commentMessage = sprintf(
            '%s<a href="#" data-bs-toggle="modal" data-bs-target="#pmf-modal-add-comment">%s</a>',
            Translation::getString(key: 'msgYouCan'),
            Translation::getString(key: 'msgWriteComment'),
        );
        if (
            -1 === $this->currentUser->getUserId() && !$this->configuration->get('records.allowCommentsForGuests')
            || $faq->faqRecord['status'] !== FaqStatus::Published->value
            || 'n' === $faq->faqRecord['comment']
            || $expired
        ) {
            $commentMessage = Translation::get(key: 'msgWriteNoComment');
        }

        // Services for social sharing
        $faqServices = new Services($this->configuration);
        $faqServices->setCategoryId($categoryId);
        $faqServices->setFaqId($faqId);
        $faqServices->setLanguage($this->configuration->getLanguage()->getLanguage());
        $faqServices->setQuestion($question);

        // Author visibility (GDPR)
        $author = $this->currentUser->getUserVisibilityByEmail((string) $faq->faqRecord['email'])
            ? $faq->faqRecord['author']
            : 'n/a';

        // Editor-only extras (edit link, private notes) follow the same scope as the admin edit
        // route: the edit_faq right must cover every category the FAQ is linked to and its language,
        // not only exist at all. Otherwise an editor scoped to one category could read the notes
        // of any published FAQ.
        $mayEditFaq = $this->isGranted(
            FaqAction::Edit,
            new StoredFaqInLanguage($faqId, (string) $faq->faqRecord['lang']),
        );

        // SEO
        $seo = new Seo($this->configuration);
        $seoEntity = new SeoEntity();
        $seoEntity
            ->setSeoType(SeoType::FAQ)
            ->setReferenceId((int) $faq->faqRecord['id'])
            ->setReferenceLanguage((string) $faq->faqRecord['lang']);
        $seoData = $seo->get($seoEntity);

        // Date formatter
        $date = new Date($this->configuration);

        // Build template variables
        $templateVars = [
            ...$this->getHeader($request),
            'title' => sprintf('%s - %s', $seoData->getTitle() ?? $question, $this->configuration->getTitle()),
            'metaDescription' => $seoData->getDescription(),
            'solutionId' => $faq->faqRecord['solution_id'],
            'solutionIdLink' => './solution_id_' . (string) ($faq->faqRecord['solution_id'] ?? '') . '.html',
            'breadcrumb' => $this->category->getPathWithStartpage($categoryId, '/', true),
            'question' => $question,
            'answer' => $answer,
            'attachmentList' => $attachmentList,
            'faqDate' => $date->format((string) $faq->faqRecord['created']),
            'faqLastChangeDate' => $date->format((string) $faq->faqRecord['date']),
            'faqAuthor' => $author,
            'msgPdf' => Translation::get(key: 'msgPDF'),
            'msgPrintFaq' => Translation::get(key: 'msgPrintArticle'),
            'enableSendToFriend' => true === $this->configuration->get('main.enableSendToFriend'),
            'msgShareText' => Translation::get(key: 'msgShareText'),
            'msgShareViaWhatsapp' => Translation::get(key: 'msgShareViaWhatsapp'),
            'msgShareFAQ' => Translation::get(key: 'msgShareFAQ'),
            'linkToPdf' => $faqServices->getPdfLink(),
            'msgAverageVote' => Translation::get(key: 'msgAverageVote'),
            'renderVotingResult' => $faqDisplayService->getRating($faqId),
            'csrfTokenVoting' => Token::getInstance($this->session)->getTokenString('voting'),
            'csrfTokenRatingFeedback' => Token::getInstance($this->session)->getTokenString('rating-feedback'),
            'ratingFeedbackReasons' => RatingFeedbackReason::cases(),
            'languageUrls' => $languageUrls,
            'currentLanguage' => $faq->faqRecord['lang'],
            'msgVoteBad' => Translation::get(key: 'msgVoteBad'),
            'msgVoteGood' => Translation::get(key: 'msgVoteGood'),
            'msgVoteSubmit' => Translation::get(key: 'msgVoteSubmit'),
            'msgWriteComment' => Translation::get(key: 'msgWriteComment'),
            'id' => $faqId,
            'lang' => $faq->faqRecord['lang'],
            'msgNewContentName' => Translation::get(key: 'msgNewContentName'),
            'msgNewContentMail' => Translation::get(key: 'msgNewContentMail'),
            'defaultContentMail' => $this->currentUser->getUserId() > 0
            && is_string($contentMail = $this->currentUser->getUserData('email'))
                ? $contentMail
                : '',
            'defaultContentName' => $this->currentUser->getUserId() > 0
            && is_string($contentName = $this->currentUser->getUserData('display_name'))
                ? $contentName
                : '',
            'msgYourComment' => Translation::get(key: 'msgYourComment'),
            'msgCancel' => Translation::get(key: 'ad_gen_cancel'),
            'msgNewContentSubmit' => Translation::get(key: 'msgNewContentSubmit'),
            'csrfTokenAddComment' => Token::getInstance($this->session)->getTokenString('add-comment'),
            'enableCommentEditor' => true === $this->configuration->get('main.enableCommentEditor'),
            'captchaFieldset' => $this->captchaHelper->renderCaptcha(
                $this->captcha,
                'writecomment',
                Translation::getString(key: 'msgCaptcha'),
                $this->currentUser->isLoggedIn(),
            ),
            'comments' => $this->prepareCommentsData($comments),
            'msgShowMore' => Translation::get(key: 'msgShowMore'),
            'msgAboutFAQ' => Translation::get(key: 'msgAboutFAQ'),
            'userId' => $this->currentUser->getUserId(),
            'permissionEditFaq' => $mayEditFaq,
            'ad_entry_edit_1' => Translation::get(key: 'ad_entry_edit_1'),
            'ad_entry_edit_2' => Translation::get(key: 'ad_entry_edit_2'),
            'bookmarkAction' => $bookmarkAction ?? '',
            'msgBookmarkAdded' => Translation::get(key: 'msgBookmarkAdded'),
            'msgBookmarkRemoved' => Translation::get(key: 'msgBookmarkRemoved'),
            'csrfTokenRemoveBookmark' => Token::getInstance($this->session)->getTokenString('delete-bookmark'),
            'csrfTokenAddBookmark' => Token::getInstance($this->session)->getTokenString('add-bookmark'),
            'numberOfComments' => sprintf(
                '%d %s',
                $isFaqAccessible ? $numComments[$faqId] ?? 0 : 0,
                Translation::getString(key: 'msgComments'),
            ),
            'writeCommentMsg' => $commentMessage,
        ];

        // Add conditional variables
        if (-1 !== $this->currentUser->getUserId()) {
            $templateVars['bookmarkIcon'] = $this->bookmark->isFaqBookmark($faqId)
                ? 'bi bi-bookmark-fill'
                : 'bi bi-bookmark';
            $templateVars['msgAddBookmark'] = $this->bookmark->isFaqBookmark($faqId)
                ? Translation::get(key: 'removeBookmark')
                : Translation::get(key: 'msgAddBookmark');
            $templateVars['isFaqBookmark'] = $this->bookmark->isFaqBookmark($faqId);
        }

        if ($availableLanguages !== [] && count($availableLanguages) > 1) {
            $templateVars['msgChangeLanguage'] = Translation::get(key: 'msgLanguageSubmit');
        }

        if ($mayEditFaq && array_key_exists('notes', $faq->faqRecord) && $faq->faqRecord['notes'] !== '') {
            $templateVars['notesHeader'] = Translation::get(key: 'ad_admin_notes');
            $templateVars['notes'] = $faq->faqRecord['notes'];
        }

        if ($tagsHtml !== '-') {
            $templateVars['renderTagsHeader'] = Translation::get(key: 'msg_tags');
            $templateVars['renderTags'] = $tagsHtml;
        }

        if ($renderedCategoryPath !== '') {
            $templateVars['renderRelatedCategoriesHeader'] = Translation::get(key: 'msgArticleCategories');
            $templateVars['renderRelatedCategories'] = $renderedCategoryPath;
        }

        if ($relatedFaqs !== '') {
            $templateVars['renderRelatedArticlesHeader'] = Translation::get(key: 'msg_related_articles');
            $templateVars['renderRelatedArticles'] = $relatedFaqs;
        }

        $this->addExtension(new AttributeExtension(LanguageCodeTwigExtension::class));
        return $this->render('faq.twig', $templateVars);
    }

    /**
     * Generates the language switch URLs with SEO slugs, keyed by language code. Categories are
     * assigned per translation: each URL names the current category when the translation is
     * readable there, otherwise another category of that translation the requester may enter.
     * A translation without such a category gets no URL.
     *
     * @param string[] $availableLanguages
     * @return array<string, string>
     */
    private function buildLanguageUrls(
        Faq $faq,
        array $availableLanguages,
        int $categoryId,
        int $faqId,
        string $question,
    ): array {
        $languageUrls = [];
        foreach ($availableLanguages as $language) {
            $languageCategoryId = $faq->isFaqReadableInCategory($faqId, $language, $categoryId)
                ? $categoryId
                : $faq->getReadableCategoryId($faqId, $language);
            if ($languageCategoryId === null) {
                continue;
            }

            $url = sprintf(
                '%scontent/%d/%d/%s/%s.html',
                $this->configuration->getDefaultUrl(),
                $languageCategoryId,
                $faqId,
                $language,
                TitleSlugifier::slug($question),
            );
            $link = new Link($url, $this->configuration);
            $link->setTitle($question);
            $languageUrls[$language] = $link->toString();
        }

        return $languageUrls;
    }

    /**
     * Hands the requester's identity to a Faq instance before it looks anything up.
     *
     * Without this every lookup evaluates permissions as an anonymous visitor: a logged-in
     * user is denied FAQs that were shared with them specifically, and a scoped user can
     * resolve titles of FAQs outside their read scope.
     *
     * @return int[] the resolved group ids of the current user
     */
    private function applyFaqAccessContext(Faq $faq): array
    {
        $currentGroups = $this->currentUser->perm->getUserGroups($this->currentUser->getUserId());

        $faq->setUser($this->currentUser->getUserId());
        $faq->setGroups($currentGroups);

        return $currentGroups;
    }

    /**
     * Prepares comment data for the Twig macro
     *
     * @param array<array-key, mixed> $comments Array of Comment objects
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
            if (!$comment instanceof Comment) {
                continue;
            }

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
}
