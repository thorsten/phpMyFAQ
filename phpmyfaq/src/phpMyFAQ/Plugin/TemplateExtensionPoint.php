<?php

/**
 * The places in core templates where a plugin can add markup.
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
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

/**
 * The value is the event name a TemplateExtensionSubscriber listens to and the first argument of
 * the Twig function phpMyFAQPlugin(). Output set by a listener is printed unescaped.
 *
 * These are the points core offers. A plugin may also define a point of its own, such as
 * "hello.world", that a site owner places in a template with phpMyFAQPlugin(); only names that
 * start with RESERVED_PREFIX are kept for core.
 */
enum TemplateExtensionPoint: string
{
    /** Names with this prefix are core points: a plugin cannot define one. */
    public const string RESERVED_PREFIX = 'template.';

    /** Public pages, directly below the main navigation. Data: null. */
    case PageHeader = 'template.page.header';

    /** Public pages, directly above the footer. Data: null. */
    case PageFooter = 'template.page.footer';

    /** FAQ detail page, above the answer. Data: array{faqId: int, language: string, question: string, answer: string}. */
    case FaqBeforeAnswer = 'template.faq.before_answer';

    /** FAQ detail page, below the answer. Data: array{faqId: int, language: string, question: string, answer: string}. */
    case FaqAfterAnswer = 'template.faq.after_answer';

    /** Admin dashboard, below the page header. Data: null. */
    case AdminDashboard = 'template.admin.dashboard';
}
