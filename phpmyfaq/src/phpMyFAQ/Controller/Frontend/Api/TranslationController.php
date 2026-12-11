<?php

/**
 * The Translations Controller
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2025-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2025-03-17
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend\Api;

use Closure;
use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Filter;
use phpMyFAQ\Language;
use phpMyFAQ\Security\Attribute\PublicAccess;
use phpMyFAQ\Translation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class TranslationController extends AbstractController
{
    /**
     * @param ?Closure(string): void $setCurrentLanguage
     * @param ?Closure(): array      $getTranslations
     * @throws \Exception
     */
    public function __construct(
        private readonly ?Closure $setCurrentLanguage = null,
        private readonly ?Closure $getTranslations = null,
    ) {
        parent::__construct();
    }

    #[Route(path: 'translations/{language}', name: 'api.private.translations', methods: ['GET'])]
    #[PublicAccess]
    public function translations(Request $request): JsonResponse
    {
        $language = Filter::filterVar($request->attributes->get('language'), FILTER_SANITIZE_SPECIAL_CHARS, '');

        if (!Language::isASupportedLanguage($language)) {
            return $this->json(['error' => 'Language not supported'], Response::HTTP_BAD_REQUEST);
        }

        try {
            ($this->setCurrentLanguage ?? static function (string $language): void {
                Translation::getInstance()->setCurrentLanguage($language);
            })($language);

            return $this->json(($this->getTranslations ?? Translation::getAll(...))());
        } catch (Exception $exception) {
            return $this->json(['error' => $exception->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }
}
