<?php

/**
 * The Question Controller for the REST API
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
 * @since     2024-02-27
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Api;

use InvalidArgumentException;
use OpenApi\Spec as OA;
use phpMyFAQ\Category;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Entity\QuestionEntity;
use phpMyFAQ\Entity\QuestionHistoryEntity;
use phpMyFAQ\Enums\ApiKeyScope;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Enums\QuestionHistoryEventType;
use phpMyFAQ\Filter;
use phpMyFAQ\Notification;
use phpMyFAQ\Question;
use phpMyFAQ\Question\QuestionHistoryRepository;
use phpMyFAQ\Security\Attribute\ApiCredential;
use phpMyFAQ\Security\Attribute\IsGranted;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class QuestionController extends AbstractApiController
{
    public function __construct(
        private readonly Notification $notification,
        private readonly QuestionHistoryRepository $questionHistory,
    ) {
        parent::__construct();
    }

    /**
     * @throws Exception
     * @throws \JsonException
     * @throws \Exception
     */
    #[OA\Operation\Post(
        path: '/api/v4.0/question',
        operationId: 'createQuestion',
        tags: ['Endpoints with Authentication'],
    )]
    #[OA\Parameter\Header(
        name: 'Accept-Language',
        description: 'The language code for the question.',
        schema: new OA\Schema(type: 'string'),
    )]
    #[OA\Parameter\Header(
        name: 'x-pmf-token',
        description: 'phpMyFAQ client API Token, generated in admin backend',
        required: true,
        schema: new OA\Schema(type: 'string'),
    )]
    #[OA\RequestBody(required: true, content: new OA\MediaType(
        mediaType: 'application/json',
        schema: new OA\Schema(
            required: [
                'category-id',
                'question',
                'author',
                'email',
            ],
            properties: [
                new OA\Property(property: 'category-id', schema: new OA\Schema(type: 'integer')),
                new OA\Property(property: 'question', schema: new OA\Schema(type: 'string')),
                new OA\Property(property: 'author', schema: new OA\Schema(type: 'string')),
                new OA\Property(property: 'email', schema: new OA\Schema(type: 'string')),
            ],
            type: 'object',
        ),
        example: '{
                "category-id": "1",
                "question": "Is this the world we created?",
                "author": "Freddie Mercury",
                "email": "freddie.mercury@example.org"
            }',
    ))]
    #[OA\Response(
        response: 201,
        description: 'Used to add a new question in one existing category.',
        content: new OA\MediaType\Json(example: ['stored' => true]),
    )]
    #[OA\Response(response: 401, description: 'If the user is not authenticated.')]
    #[Route(path: 'v4.0/question', name: 'api.question.create', methods: ['POST'])]
    #[ApiCredential(ApiKeyScope::QUESTION_WRITE)]
    #[IsGranted(PermissionType::QUESTION_ADD)]
    public function create(Request $request): JsonResponse
    {
        $data = $this->decodeJsonObject($request, JSON_THROW_ON_ERROR);
        if ($data === null) {
            return $this->json([
                'stored' => false,
                'error' => 'The request body must be a JSON object.',
            ], Response::HTTP_BAD_REQUEST);
        }

        $categoryId = Filter::filterVar($data->{'category-id'} ?? null, FILTER_VALIDATE_INT);
        if (!is_int($categoryId)) {
            return $this->json([
                'stored' => false,
                'error' => 'Invalid category id.',
            ], Response::HTTP_BAD_REQUEST);
        }

        $question = Filter::filterVar($data->question ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $author = Filter::filterVar($data->author ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $email = Filter::filterVar($data->email ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');

        $visibility = $this->configuration->get(item: 'records.enableVisibilityQuestions') ? 'Y' : 'N';
        $language = $this->configuration->getLanguage()->getLanguage();

        $questionEntity = new QuestionEntity();
        $questionEntity
            ->setUsername($author)
            ->setEmail($email)
            ->setCategoryId($categoryId)
            ->setQuestion($question)
            ->setLanguage($language)
            ->setIsVisible($visibility === 'Y');

        $questionObject = new Question($this->configuration);
        $questionId = $questionObject->add($questionEntity);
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

        $category = new Category($this->configuration);
        $category->getCategoryData($categoryId);

        $categories = $category->getAllCategories();

        $this->notification->sendQuestionSuccessMail($questionEntity, $categories);

        return $this->json(['stored' => true], Response::HTTP_CREATED);
    }
}
