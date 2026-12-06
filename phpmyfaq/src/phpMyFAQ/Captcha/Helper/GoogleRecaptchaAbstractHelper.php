<?php

/**
 * Helper class for the Google Recaptcha captchas.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2023-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2023-02-07
 */

declare(strict_types=1);

namespace phpMyFAQ\Captcha\Helper;

use phpMyFAQ\Captcha\CaptchaInterface;
use phpMyFAQ\Configuration;
use phpMyFAQ\Helper\AbstractHelper;

class GoogleRecaptchaAbstractHelper extends AbstractHelper implements CaptchaHelperInterface
{
    /**
     * Constructor.
     */
    public function __construct(
        protected Configuration $configuration,
    ) {
    }

    public function renderCaptcha(
        CaptchaInterface $captcha,
        string $action = '',
        string $label = '',
        bool $auth = false,
    ): string {
        $html = '';

        if (true === $this->configuration->get(item: 'spam.enableCaptchaCode') && !$auth) {
            $html .= '<div class="row mb-2">';
            $html .= sprintf('<label class="col-sm-3 col-form-label">%s</label>', $label);
            $html .= '    <div class="col-sm-9">';
            $html .= '        <script src="https://www.google.com/recaptcha/api.js" async defer></script>';
            $html .= sprintf('<div class="g-recaptcha" data-sitekey="%s"></div>', htmlspecialchars(
                (string) $this->configuration->get(item: 'security.googleReCaptchaV2SiteKey'),
                ENT_QUOTES,
                encoding: 'UTF-8',
            ));
            $html .= '    </div>';
            $html .= '</div>';
        }

        return $html;
    }
}
