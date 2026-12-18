<?php

/**
 * The Administration Forms Controller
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
 * @since     2024-12-27
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Core\Exception;
use phpMyFAQ\Enums\Forms\FormIds;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Filter;
use phpMyFAQ\Forms;
use phpMyFAQ\Language\LanguageCodes;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Translation;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Error\LoaderError;
use Twig\TwigFilter;

final class FormsController extends AbstractAdministrationController
{
    public function __construct(
        private readonly Forms $forms,
    ) {
        parent::__construct();
    }

    /**
     * @throws Exception
     * @throws LoaderError
     * @throws \Exception
     */
    #[Route(path: '/forms', name: 'admin.forms', methods: ['GET'])]
    #[IsGranted(PermissionType::FORMS_EDIT)]
    public function index(Request $request): Response
    {
        return $this->render('@admin/configuration/forms.twig', [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            'formDataAskQuestion' => $this->forms->getFormData(FormIds::ASK_QUESTION->value),
            'formDataAddContent' => $this->forms->getFormData(FormIds::ADD_NEW_FAQ->value),
            'csrfActivate' => Token::getInstance($this->session)->getTokenString('activate-input'),
            'csrfRequired' => Token::getInstance($this->session)->getTokenString('require-input'),
            'ad_entry_id' => Translation::get(key: 'ad_entry_id'),
            'ad_entry_active' => Translation::get(key: 'ad_entry_active'),
            'ad_categ_translate' => Translation::get(key: 'ad_categ_translate'),
            'msgHintDeactivateForms' => Translation::get(key: 'msgHintDeactivateForms'),
        ]);
    }

    /**
     * @throws Exception
     * @throws LoaderError
     * @throws \Exception
     */
    #[Route(path: '/forms/translate/{formId}/{inputId}', name: 'admin.forms.translate', methods: ['GET'])]
    #[IsGranted(PermissionType::FORMS_EDIT)]
    public function translate(Request $request): Response
    {
        $formId = (int) Filter::filterVar($request->attributes->get('formId'), FILTER_VALIDATE_INT);
        $inputId = (int) Filter::filterVar($request->attributes->get('inputId'), FILTER_VALIDATE_INT);

        // Get supported languages for adding new translations
        $languages = [];
        $translatedLanguages = $this->forms->getTranslatedLanguages($formId, $inputId);
        foreach (LanguageCodes::getAllSupported() as $code => $language) {
            if (in_array($code, $translatedLanguages, strict: true)) {
                continue;
            }

            $languages[] = $language;
        }

        // Twig filter for language codes
        // Isn't separated as TwigExtension because of a special function and handling of 'default'
        // value in this context
        $twigFilter = new TwigFilter('languageCode', static function (string $string): ?string {
            if ($string === 'default') {
                return $string;
            }

            return LanguageCodes::get($string);
        });

        $this->addFilter($twigFilter);
        return $this->render('@admin/configuration/forms.translations.twig', [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            'translations' => $this->forms->getTranslations($formId, $inputId),
            'ad_sess_pageviews' => Translation::get(key: 'ad_sess_pageviews'),
            'csrfTokenEditTranslation' => Token::getInstance($this->session)->getTokenString('edit-translation'),
            'csrfTokenDeleteTranslation' => Token::getInstance($this->session)->getTokenString('delete-translation'),
            'csrfTokenAddTranslation' => Token::getInstance($this->session)->getTokenString('add-translation'),
            'languages' => $languages,
            'formId' => $formId,
            'inputId' => $inputId,
        ]);
    }
}
