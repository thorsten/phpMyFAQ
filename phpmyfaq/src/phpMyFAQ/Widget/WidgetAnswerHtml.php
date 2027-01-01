<?php

/**
 * Prepares the answer of a FAQ for display on a foreign page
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

namespace phpMyFAQ\Widget;

use Dom\Element;
use Dom\HTMLDocument;
use phpMyFAQ\Filter;

final readonly class WidgetAnswerHtml
{
    private string $instanceUrl;

    private string $instanceOrigin;

    /**
     * @param string $instanceUrl Absolute URL of the installation, e.g. https://faq.example.com/support/
     */
    public function __construct(string $instanceUrl)
    {
        $this->instanceUrl = rtrim($instanceUrl, characters: '/') . '/';
        $this->instanceOrigin = WidgetOrigin::ofUrl($instanceUrl)->toString();
    }

    /**
     * Keeps safe markup only (no script, no event handler, no form control, no iframe) and
     * rewrites the URLs that are relative to the installation, which would otherwise be resolved
     * against the page that embeds the widget. A link to a fragment (#section) points into the
     * FAQ page, so it is resolved against the FAQ's own URL.
     *
     * @param string $faqUrl Absolute URL of the FAQ page the answer belongs to
     */
    public function prepare(string $answer, string $faqUrl): string
    {
        $safe = Filter::removeAttributes($answer);
        if (trim($safe) === '') {
            return '';
        }

        $document = HTMLDocument::createFromString(
            '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $safe . '</body></html>',
            LIBXML_NOERROR,
        );

        foreach (['src', 'href'] as $attribute) {
            foreach ($document->querySelectorAll('[' . $attribute . ']') as $element) {
                if (!$element instanceof Element) {
                    continue;
                }

                $element->setAttribute($attribute, $this->absolute(
                    (string) $element->getAttribute($attribute),
                    $faqUrl,
                ));
            }
        }

        $body = $document->body;

        return $body === null ? '' : $body->innerHTML;
    }

    private function absolute(string $url, string $faqUrl): string
    {
        $url = trim($url);

        if (str_starts_with($url, '#')) {
            return explode('#', $faqUrl, limit: 2)[0] . $url;
        }

        if ($url === '' || str_starts_with($url, '//')) {
            return $url;
        }

        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $url) === 1) {
            return $url;
        }

        if (str_starts_with($url, '/')) {
            return $this->instanceOrigin . $url;
        }

        return $this->instanceUrl . $url;
    }
}
