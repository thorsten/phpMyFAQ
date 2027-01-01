<?php

/**
 * Serves the embeddable widget.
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
 * @since     2026-12-17
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend\Api;

use Exception;
use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Language;
use phpMyFAQ\Search;
use phpMyFAQ\Security\Attribute\PublicAccess;
use phpMyFAQ\Strings;
use phpMyFAQ\Translation;
use phpMyFAQ\Visits;
use phpMyFAQ\Widget\WidgetContent;
use phpMyFAQ\Widget\WidgetContentReader;
use phpMyFAQ\Widget\WidgetFaq;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The endpoints of the embeddable widget. WidgetCorsListener has already refused the request
 * when the widget is disabled or the origin is not allowed. Nothing here reads the current
 * user: WidgetContentReader reads as a guest, whoever is logged in.
 */
final class WidgetController extends AbstractController
{
    private const int MAX_TERM_LENGTH = 255;
    private const int MAX_LIST_ITEMS = 20;

    private const array LABELS = [
        'open' => 'msgWidgetOpen',
        'close' => 'msgWidgetClose',
        'title' => 'msgWidgetTitle',
        'searchLabel' => 'msgWidgetSearchLabel',
        'startHeading' => 'msgWidgetStartHeading',
        'resultsHeading' => 'msgWidgetResultsHeading',
        'resultsCount' => 'msgWidgetResultsCount',
        'noResults' => 'msgWidgetNoResults',
        'loading' => 'msgWidgetLoading',
        'error' => 'msgWidgetError',
        'notAvailable' => 'msgWidgetNotAvailable',
        'back' => 'msgWidgetBack',
        'openInFaq' => 'msgWidgetOpenInFaq',
        'visitFaq' => 'msgWidgetVisitFaq',
        'suggestions' => 'msgWidgetSuggestions',
    ];

    public function __construct(
        private readonly WidgetContentReader $widgetContent,
        private readonly Visits $visits,
        private readonly Search $search,
    ) {
        parent::__construct();
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'widget/bootstrap', name: 'api.widget.bootstrap', methods: ['GET'])]
    #[PublicAccess]
    public function bootstrap(Request $request): JsonResponse
    {
        return $this->inRequestLanguage(
            $request->query->getString('lang'),
            fn(string $language): JsonResponse => $this->json([
                'language' => $language,
                'faqUrl' => $this->configuration->getDefaultUrl(),
                'labels' => array_map(Translation::getString(...), self::LABELS),
            ]),
        );
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'widget/faqs', name: 'api.widget.faqs.start', methods: ['GET'])]
    #[PublicAccess]
    public function startList(Request $request): JsonResponse
    {
        return $this->inRequestLanguage($request->query->getString('lang'), fn(): JsonResponse => $this->json([
            'faqs' => array_map(
                $this->summary(...),
                $this->widgetContent->startList(
                    $this->idList($request->query->getString('categories')),
                    $this->nameList($request->query->getString('tags')),
                    $this->term($request->query->getString('q')),
                ),
            ),
        ]));
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'widget/search', name: 'api.widget.search', methods: ['GET'])]
    #[PublicAccess]
    public function search(Request $request): JsonResponse
    {
        return $this->inRequestLanguage($request->query->getString('lang'), fn(): JsonResponse => $this->json([
            'faqs' => array_map(
                $this->summary(...),
                $this->widgetContent->search(
                    $this->term($request->query->getString('q')),
                    $this->idList($request->query->getString('categories')),
                ),
            ),
        ]));
    }

    /**
     * A missing, an inactive and a restricted FAQ get the same answer, so that the response does
     * not tell which of the three applies.
     *
     * @throws Exception
     */
    #[Route(
        path: 'widget/faqs/{faqId}',
        name: 'api.widget.faqs.show',
        requirements: ['faqId' => '\d+'],
        methods: ['GET'],
    )]
    #[PublicAccess]
    public function show(Request $request, int $faqId): JsonResponse
    {
        return $this->inRequestLanguage($request->query->getString('lang'), function () use ($faqId): JsonResponse {
            $faq = $this->widgetContent->faq($faqId);
            if (!$faq instanceof WidgetFaq) {
                return $this->json([
                    'error' => Translation::getString(key: 'msgWidgetNotAvailable'),
                ], Response::HTTP_NOT_FOUND);
            }

            $this->visits->logViews($faq->id);

            return $this->json([
                'id' => $faq->id,
                'language' => $faq->language,
                'question' => $faq->question,
                'answer' => $faq->answer,
                'url' => $faq->url,
            ]);
        });
    }

    /**
     * Stores a search the user committed (Enter, or opening a hit). Searching itself does not
     * log, or the statistics would fill with the fragments typed on the way.
     *
     * @throws Exception
     */
    #[Route(path: 'widget/searches', name: 'api.widget.searches.log', methods: ['POST'])]
    #[PublicAccess]
    public function logSearch(Request $request): Response
    {
        $term = $this->term($request->request->getString('term'));

        if (Strings::strlen($term) >= WidgetContent::MIN_TERM_LENGTH) {
            $this->inRequestLanguage($request->request->getString('lang'), function () use ($term): JsonResponse {
                $this->search->logSearchTerm($term);

                return $this->json([]);
            });
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    /**
     * Runs the callback in the requested language and puts the previous one back: with a
     * long-running worker the static language outlives the request.
     *
     * @param callable(string): JsonResponse $callback
     * @throws Exception
     */
    private function inRequestLanguage(string $requested, callable $callback): JsonResponse
    {
        $language = $this->supportedLanguage(strtolower(trim($requested)));

        $translation = Translation::getInstance();
        $previousLanguage = Language::$language;
        $previousTranslationLanguage = $translation->getCurrentLanguage();

        try {
            Language::$language = $language;
            $translation->setCurrentLanguage($language);

            return $callback($language);
        } finally {
            Language::$language = $previousLanguage;
            $translation->setCurrentLanguage($previousTranslationLanguage);
        }
    }

    /**
     * The regional language if the installation offers it ('pt_br'), then its base language
     * ('de_de' becomes 'de'), then the default language.
     */
    private function supportedLanguage(string $requested): string
    {
        if (preg_match('/^[a-z]{2}(_[a-z]{2})?$/', $requested) !== 1) {
            return $this->configuration->getDefaultLanguage();
        }

        foreach ([$requested, substr($requested, 0, 2)] as $candidate) {
            if (Language::isASupportedLanguage($candidate)) {
                return $candidate;
            }
        }

        return $this->configuration->getDefaultLanguage();
    }

    /** @return array{id: int, language: string, question: string, excerpt: string, url: string} */
    private function summary(WidgetFaq $faq): array
    {
        return [
            'id' => $faq->id,
            'language' => $faq->language,
            'question' => $faq->question,
            'excerpt' => $faq->excerpt,
            'url' => $faq->url,
        ];
    }

    private function term(string $term): string
    {
        return Strings::substr(trim($term), 0, self::MAX_TERM_LENGTH);
    }

    /** @return list<int> */
    private function idList(string $value): array
    {
        $ids = array_filter(
            array_map(static fn(string $part): int => (int) trim($part), explode(',', $value)),
            static fn(int $id): bool => $id > 0,
        );

        return array_slice(array_values(array_unique($ids)), offset: 0, length: self::MAX_LIST_ITEMS);
    }

    /** @return list<string> */
    private function nameList(string $value): array
    {
        $names = array_filter(
            array_map(trim(...), explode(',', $value)),
            static fn(string $name): bool => $name !== '',
        );

        return array_slice(array_values(array_unique($names)), offset: 0, length: self::MAX_LIST_ITEMS);
    }
}
