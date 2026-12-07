<?php

/**
 * The Voting Controller
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2024-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2024-03-03
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend\Api;

use Exception;
use phpMyFAQ\ContentGap\ContentGapFilter;
use phpMyFAQ\ContentGap\ContentGapService;
use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Entity\Vote;
use phpMyFAQ\Enums\RatingFeedbackReason;
use phpMyFAQ\Faq;
use phpMyFAQ\Filter;
use phpMyFAQ\Rating;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use phpMyFAQ\User\UserSession;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class VotingController extends AbstractController
{
    /** FAQ ids this session already gave feedback for: one feedback per FAQ and session */
    private const string SESSION_FEEDBACK_GIVEN = 'pmf_rating_feedback_given';

    /** FAQ ids this session voted 1 or 2 stars for: only these may receive feedback */
    private const string SESSION_NEGATIVE_VOTE = 'pmf_rating_negative_vote';

    /** A vote up to this many stars is negative; keep in sync with NEGATIVE_RATING_THRESHOLD in rating-feedback.ts */
    private const int NEGATIVE_RATING_THRESHOLD = 2;

    public function __construct(
        private readonly Rating $rating,
        private readonly UserSession $userSession,
        private readonly ContentGapService $contentGapService,
    ) {
        parent::__construct();
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'voting', name: 'api.public.voting.create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $this->userSession->setCurrentUser($this->currentUser);

        $data = $this->decodeJsonObject($request);

        if ($data === null) {
            throw new Exception('Invalid JSON data');
        }

        $csrfToken = Filter::filterVar($data->csrfToken ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');

        if (!$this->verifySessionCsrfToken('voting', $csrfToken)) {
            return $this->json(['error' => Translation::get(key: 'ad_msg_noauth')], Response::HTTP_UNAUTHORIZED);
        }

        if (!property_exists($data, 'value')) {
            throw new Exception('Missing vote value');
        }

        if (!property_exists($data, 'id')) {
            throw new Exception('Missing FAQ ID');
        }

        $faqId = Filter::filterVar($data->id ?? null, FILTER_VALIDATE_INT, 0);
        $vote = Filter::filterVar($data->value, FILTER_VALIDATE_INT);
        $filteredIp = Filter::filterVar($request->server->get('REMOTE_ADDR'), FILTER_VALIDATE_IP);
        $userIp = is_string($filteredIp) ? $filteredIp : '';

        if ($faqId <= 0) {
            throw new Exception('Missing FAQ ID');
        }

        if ($vote === null || $vote < 1 || $vote > 5) {
            throw new Exception('Invalid vote value');
        }

        // Never accept a vote for a FAQ the requester may not see (ACL, unpublished, expired).
        if (!$this->isFaqAccessible($faqId)) {
            return $this->json(['error' => Translation::get(key: 'msgAccessDenied')], Response::HTTP_NOT_FOUND);
        }

        if (!$this->rating->check($faqId, $userIp)) {
            $this->userSession->userTracking('error_save_voting', $faqId);
            return $this->json(['error' => Translation::get(key: 'err_VoteTooMuch')], Response::HTTP_BAD_REQUEST);
        }

        $this->userSession->userTracking('save_voting', $faqId);

        $votingData = new Vote();
        $votingData->setFaqId($faqId)->setVote($vote)->setIp($userIp);

        $voteStored = $this->rating->getNumberOfVotings($faqId) === 0
            ? $this->rating->create($votingData)
            : $this->rating->update($votingData);

        // Only a stored negative vote makes the session eligible for feedback().
        $votedDown = $voteStored && $vote <= self::NEGATIVE_RATING_THRESHOLD;
        if ($votedDown) {
            $this->session->set(self::SESSION_NEGATIVE_VOTE, [
                ...$this->faqIdsInSession(self::SESSION_NEGATIVE_VOTE),
                $faqId,
            ]);
        }

        return $this->json(
            [
                'success' => Translation::get(key: 'msgVoteThanks'),
                'rating' => $this->rating->get($faqId),
                // Whether feedback() would accept a reason for this vote: one feedback per FAQ and session.
                'feedbackEligible' =>
                    $votedDown && !in_array($faqId, $this->faqIdsInSession(self::SESSION_FEEDBACK_GIVEN), strict: true),
            ],
            Response::HTTP_OK,
        );
    }

    /**
     * Stores why a visitor rated a FAQ as not helpful. Neither the IP address nor the user is read.
     *
     * @throws Exception
     */
    #[Route(path: 'voting/feedback', name: 'api.public.voting.feedback', methods: ['POST'])]
    public function feedback(Request $request): JsonResponse
    {
        $data = $this->decodeJsonObject($request);

        if ($data === null) {
            return $this->json([
                'error' => Translation::get(key: 'msgRatingFeedbackInvalid'),
            ], Response::HTTP_BAD_REQUEST);
        }

        $csrfToken = Filter::filterVar($data->csrfToken ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        if (!$this->verifySessionCsrfToken('rating-feedback', $csrfToken)) {
            return $this->json(['error' => Translation::get(key: 'ad_msg_noauth')], Response::HTTP_UNAUTHORIZED);
        }

        $faqId = (int) Filter::filterVar($data->id ?? null, FILTER_VALIDATE_INT, 0);
        $language = is_string($data->lang ?? null) ? strtolower($data->lang) : '';
        $reason = RatingFeedbackReason::tryFrom(is_string($data->reason ?? null) ? $data->reason : '');
        $comment = is_string($data->comment ?? null) ? $data->comment : null;

        $alreadyGiven = $this->faqIdsInSession(self::SESSION_FEEDBACK_GIVEN);
        $votedDown = in_array($faqId, $this->faqIdsInSession(self::SESSION_NEGATIVE_VOTE), strict: true);

        if (
            $faqId <= 0
            || !$reason instanceof RatingFeedbackReason
            || preg_match(ContentGapFilter::LANGUAGE_PATTERN, $language) !== 1
            || in_array($faqId, $alreadyGiven, strict: true)
            || !$votedDown
        ) {
            return $this->json([
                'error' => Translation::get(key: 'msgRatingFeedbackInvalid'),
            ], Response::HTTP_BAD_REQUEST);
        }

        // Never accept feedback for a FAQ the requester may not see (ACL, unpublished, expired, unknown).
        if (!$this->isFaqAccessible($faqId, $language, mustExist: true)) {
            return $this->json(['error' => Translation::get(key: 'msgAccessDenied')], Response::HTTP_NOT_FOUND);
        }

        $this->contentGapService->recordFeedback($faqId, $language, $reason, $comment);
        $this->session->set(self::SESSION_FEEDBACK_GIVEN, [...$alreadyGiven, $faqId]);

        return $this->json(['success' => Translation::get(key: 'msgRatingFeedbackThanks')], Response::HTTP_OK);
    }

    /**
     * @return list<int>
     */
    private function faqIdsInSession(string $key): array
    {
        $faqIds = filter_var($this->session->get($key, []), FILTER_VALIDATE_INT, FILTER_REQUIRE_ARRAY);

        return is_array($faqIds) ? array_values(array_filter($faqIds, is_int(...))) : [];
    }

    /**
     * @throws Exception
     */
    private function isFaqAccessible(int $faqId, ?string $language = null, bool $mustExist = false): bool
    {
        [$currentUserId, $currentGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

        $faq = new Faq($this->configuration);
        $faq->setUser($currentUserId)->setGroups($currentGroups);

        // Faq::isFaqAccessibleForUser() treats an unknown FAQ id as accessible; a write must not.
        if ($mustExist && !$faq->hasTranslation($faqId, (string) $language)) {
            return false;
        }

        return $faq->isFaqAccessibleForUser($faqId, $language);
    }
}
