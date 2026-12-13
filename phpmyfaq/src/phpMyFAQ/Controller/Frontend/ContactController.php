<?php

/**
 * Contact Controller
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2002-2025 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2002-09-16
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend;

use Exception;
use phpMyFAQ\Captcha\CaptchaInterface;
use phpMyFAQ\Captcha\Helper\CaptchaHelperInterface;
use phpMyFAQ\Filter;
use phpMyFAQ\Strings;
use phpMyFAQ\Translation;
use phpMyFAQ\User\UserSession;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ContactController extends AbstractFrontController
{
    public function __construct(
        private readonly UserSession $userSession,
        private readonly CaptchaInterface $captcha,
        private readonly CaptchaHelperInterface $captchaHelper,
    ) {
        parent::__construct();
    }

    /**
     * Handles both GET and POST requests for the contact form
     * @throws Exception
     */
    #[Route(path: '/contact.html', name: 'public.contact', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->userSession->setCurrentUser($this->currentUser);
        $this->userSession->userTracking('contact', 0);

        return $this->render('contact.twig', [
            ...$this->getHeader($request),
            'title' => sprintf('%s - %s', Translation::getString(key: 'msgContact'), $this->configuration->getTitle()),
            'msgContactOwnText' => $this->getContactInformation(),
            'privacyURL' => $this->getPrivacyLinkUrl(),
            'lang' => $this->configuration->getLanguage()->getLanguage(),
            'defaultContentMail' => $this->currentUser->getUserId() > 0 ? $this->currentUser->getUserData('email') : '',
            'defaultContentName' => $this->currentUser->getUserId() > 0
                ? $this->currentUser->getUserData('display_name')
                : '',
            'version' => $this->configuration->getVersion(),
            'captchaFieldset' => $this->captchaHelper->renderCaptcha(
                $this->captcha,
                'contact',
                Translation::getString(key: 'msgCaptcha'),
                $this->currentUser->isLoggedIn(),
            ),
        ]);
    }

    /**
     * Returns the contact information for the unescaped template output. The value is stored
     * entity-encoded and any delegated administrator with the CONFIGURATION_EDIT right can set it,
     * so HTML mode must sanitize the decoded markup instead of trusting it (stored XSS), and text
     * mode must encode values stored raw by releases whose write-side escape never ran.
     */
    private function getContactInformation(): string
    {
        $contactInformation = (string) $this->configuration->get('main.contactInformation');

        if ($this->configuration->get('layout.contactInformationHTML')) {
            return Filter::removeAttributes(html_entity_decode($contactInformation));
        }

        return nl2br(Strings::htmlspecialchars($contactInformation, ENT_QUOTES));
    }
}
