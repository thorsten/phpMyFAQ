<?php

/**
 * The layout settings class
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
 * @since     2025-11-03
 */

declare(strict_types=1);

namespace phpMyFAQ\Configuration;

use phpMyFAQ\Configuration as CoreConfiguration;
use phpMyFAQ\Filter;
use phpMyFAQ\Strings;

readonly class LayoutSettings
{
    public function __construct(
        private CoreConfiguration $configuration,
    ) {
    }

    public function getTemplateSet(): string
    {
        return (string) ($this->configuration->get(item: 'layout.templateSet') ?? 'default');
    }

    public function getCustomCss(): string
    {
        // The value is rendered verbatim inside a <style> block via Twig's |raw filter.
        // Strip HTML tags so a stored "</style><script>...</script>" payload cannot break
        // out of the style element and execute as script (stored XSS). strip_tags() leaves
        // the ">" child combinator and other CSS syntax intact.
        return strip_tags((string) $this->configuration->get(item: 'layout.customCss'));
    }

    /**
     * Returns the contact information ready to be rendered with Twig's |raw filter on the public
     * contact page.
     *
     * The stored value is controlled by anyone holding the CONFIGURATION_EDIT right and must never
     * reach the page unfiltered (stored XSS). With "Contact information as HTML?" enabled, the value
     * is entity-decoded and then passed through the HTML sanitizer, so safe markup is kept while
     * scripts, event handlers and javascript: URLs are removed. Otherwise it is treated as plain text.
     */
    public function getContactInformation(): string
    {
        $contactInformation = (string) $this->configuration->get(item: 'main.contactInformation');

        if (filter_var($this->configuration->get(item: 'layout.contactInformationHTML'), FILTER_VALIDATE_BOOLEAN)) {
            return Filter::removeAttributes(html_entity_decode(
                $contactInformation,
                ENT_QUOTES | ENT_HTML5,
                encoding: 'UTF-8',
            ));
        }

        return nl2br(Strings::htmlspecialchars($contactInformation, ENT_QUOTES));
    }
}
