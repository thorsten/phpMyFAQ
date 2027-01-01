<?php

/**
 * The Question & Smart Answer Controller
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2024-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2024-03-03
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend\Api;

use InvalidArgumentException;
use phpMyFAQ\Category;
use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Entity\QuestionEntity;
use phpMyFAQ\Entity\QuestionHistoryEntity;
use phpMyFAQ\Enums\QuestionHistoryEventType;
use phpMyFAQ\Faq\Permission;
use phpMyFAQ\Filter;
use phpMyFAQ\Helper\QuestionHelper;
use phpMyFAQ\Http\RateLimiter;
use phpMyFAQ\Notification;
use phpMyFAQ\Question;
use phpMyFAQ\Question\QuestionHistoryRepository;
use phpMyFAQ\Search;
use phpMyFAQ\Search\SearchResultSet;
use phpMyFAQ\Security\Attribute\PublicAccess;
use phpMyFAQ\Session\Token;
use phpMyFAQ\StopWords;
use phpMyFAQ\Translation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class QuestionController extends AbstractController
{
    private const string SESSION_CAPTCHA_VERIFIED = 'pmf-ask-question-captcha-verified';

    private const int CREATE_LIMIT_PER_IP = 10;

    private const int CREATE_LIMIT_INTERVAL_SECONDS = 3600;

    private readonly RateLimiter $rateLimiter;

    public function __construct(
        private readonly StopWords $stopWords,
        private readonly QuestionHelper $questionHelper,
        private readonly Search $search,
        private readonly Question $question,
        private readonly Notification $notification,
        private readonly QuestionHistoryRepository $questionHistory,
        ?RateLimiter $rateLimiter = null,
    ) {
        $this->rateLimiter = $rateLimiter ?? new RateLimiter();
        parent::__construct();
    }

    /**
     * @throws Exception
     * @throws \JsonException
     * @throws \Exception
     */
    #[Route(path: 'question/create', name: 'api.private.question.create', methods: ['POST'])]
    #[PublicAccess]
    public function create(Request $request): JsonResponse
    {
        if (!$this->rateLimiter->check(
            'question:create:ip:' . ($request->getClientIp() ?? 'anonymous'),
            self::CREATE_LIMIT_PER_IP,
            self::CREATE_LIMIT_INTERVAL_SECONDS,
        )) {
            return $this->json(['error' => 'Too many requests. Please retry later.'], Response::HTTP_TOO_MANY_REQUESTS);
        }

        if (!$this->isAddingQuestionsAllowed()) {
            return $this->json(['error' => Translation::get(key: 'ad_msg_noauth')], Response::HTTP_FORBIDDEN);
        }

        $category = new Category($this->configuration);

        $this->questionHelper->setConfiguration($this->configuration)->setCategory($category);

        $categories = $category->getAllCategories();

        $data = $this->decodeJsonObject($request, JSON_THROW_ON_ERROR);
        if ($data === null) {
            throw new Exception('The request body must be a JSON object');
        }

        if (($data->{'pmf-csrf-token'} ?? null) === null) {
            throw new Exception('Missing CSRF token');
        }

        if (!Token::getInstance($this->session)->verifyToken(
            page: 'ask-question',
            requestToken: (string) $data->{'pmf-csrf-token'},
        )) {
            throw new Exception('Invalid CSRF token');
        }

        if (($data->name ?? null) === null) {
            throw new Exception('Missing name');
        }

        if (($data->email ?? null) === null) {
            throw new Exception('Missing email');
        }

        if (($data->lang ?? null) === null) {
            throw new Exception('Missing language');
        }

        if (($data->question ?? null) === null || $data->question === '') {
            throw new Exception('Missing or empty question');
        }

        $author = trim((string) Filter::filterVar($data->name, FILTER_SANITIZE_SPECIAL_CHARS));
        $email = trim((string) Filter::filterEmail($data->email));

        if (!$email) {
            throw new Exception('Invalid email address');
        }

        $email = Filter::filterVar($email, FILTER_SANITIZE_SPECIAL_CHARS, '');

        $selectedCategory = ($data->category ?? null) !== null
            ? Filter::filterVar($data->category, FILTER_VALIDATE_INT, default: false)
            : false;

        // The form always submits its category select: accept a category that exists, reject anything else
        $categoryProvided = ($data->category ?? null) !== null && $data->category !== '';
        if ($categoryProvided && (!is_int($selectedCategory) || !array_key_exists($selectedCategory, $categories))) {
            throw new Exception('Category validation failed');
        }

        $language = trim((string) Filter::filterVar($data->lang, FILTER_SANITIZE_SPECIAL_CHARS));
        $userQuestion = trim(strip_tags((string) $data->question));

        if (($data->save ?? null) !== null) {
            throw new Exception('Save parameter not allowed');
        }

        $storeNow = Filter::filterVar($data->store ?? 'not', FILTER_SANITIZE_SPECIAL_CHARS);

        // Store directly when smart answering is disabled or when the "store now"
        // confirmation of the two-phase smart-answer flow arrives; only the initial
        // request with smart answering enabled searches for smart answers first
        $storeDirectly =
            $storeNow === 'now'
            || !filter_var($this->configuration->get(item: 'main.enableSmartAnswering'), FILTER_VALIDATE_BOOLEAN);

        // The captcha code is single-use, so the "store now" confirmation of the
        // two-phase smart-answer flow cannot present it a second time. Phase one
        // arms a one-time session flag after its captcha check succeeded; the
        // confirmation request must consume that flag or pass a fresh captcha.
        $captchaVerifiedForSmartAnswer = $this->session->get(self::SESSION_CAPTCHA_VERIFIED) === true;
        if ($storeNow === 'now') {
            $this->session->remove(self::SESSION_CAPTCHA_VERIFIED);
        }

        $captchaRequired = $storeNow !== 'now' || !$captchaVerifiedForSmartAnswer;
        if ($captchaRequired && !$this->captchaCodeIsValid($request)) {
            return $this->json(['error' => Translation::get(key: 'msgCaptcha')], Response::HTTP_BAD_REQUEST);
        }

        // Check if all necessary fields are provided and not empty
        if (
            $author !== ''
            && $email !== ''
            && $userQuestion !== ''
            && $this->stopWords->checkBannedWord($userQuestion)
        ) {
            if ($selectedCategory === false) {
                $selectedCategory = $category->getAllCategoryIds()[0];
            }

            $visibility = $this->configuration->get(item: 'records.enableVisibilityQuestions') ? 'Y' : 'N';

            $questionEntity = new QuestionEntity();
            $questionEntity
                ->setUsername($author)
                ->setEmail($email)
                ->setCategoryId((int) $selectedCategory)
                ->setLanguage($language)
                ->setQuestion($userQuestion)
                ->setIsVisible($visibility === 'Y');

            if (!$storeDirectly) {
                $cleanQuestion = $this->stopWords->clean($userQuestion);

                $this->search->setCategory(new Category($this->configuration));
                $this->search->setCategoryId((int) $selectedCategory);

                $faqPermission = new Permission($this->configuration);
                $searchResultSet = new SearchResultSet($this->currentUser, $faqPermission, $this->configuration);

                $searchResult = array_merge(...array_map(fn($word): array => $this->search->search(
                    $word,
                    allLanguages: false,
                ), array_filter($cleanQuestion)));

                $searchResultSet->reviewResultSet($searchResult);

                if ($searchResultSet->getNumberOfResults() > 0) {
                    $smartAnswer = $this->questionHelper->generateSmartAnswer($searchResultSet);
                    $this->session->set(self::SESSION_CAPTCHA_VERIFIED, true);
                    return $this->json(['result' => $smartAnswer], Response::HTTP_OK);
                }
            }

            $questionId = $this->question->add($questionEntity);
            if ($questionId > 0) {
                try {
                    $this->questionHistory->add(new QuestionHistoryEntity(
                        questionId: $questionId,
                        questionLanguage: $language,
                        eventType: QuestionHistoryEventType::Submitted,
                        userId: $this->currentUser->getUserId(),
                        username: $author,
                    ));
                } catch (InvalidArgumentException $exception) {
                    $this->configuration
                        ->getLogger()
                        ->error('Recording question history failed: ' . $exception->getMessage());
                }
            }
            $this->notification->sendQuestionSuccessMail($questionEntity, $categories);

            return $this->json(['success' => Translation::get(key: 'msgAskThx4Mail')], Response::HTTP_OK);
        }

        return $this->json(['error' => Translation::get(key: 'errSaveEntries')], Response::HTTP_BAD_REQUEST);
    }

    /**
     * @throws \Exception
     */
    private function isAddingQuestionsAllowed(): bool
    {
        if (!$this->configuration->get(item: 'main.enableAskQuestions')) {
            return false;
        }

        $isGuest = -1 === $this->currentUser->getUserId();

        return !$isGuest
        || filter_var($this->configuration->get(item: 'records.allowQuestionsForGuests'), FILTER_VALIDATE_BOOLEAN);
    }
}
