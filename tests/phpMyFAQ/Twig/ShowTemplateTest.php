<?php

/**
 * Test case for the default category page template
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
 * @since     2026-12-27
 */

declare(strict_types=1);

namespace phpMyFAQ\Twig;

use phpMyFAQ\Core\Exception;
use PHPUnit\Framework\TestCase;

class ShowTemplateTest extends TestCase
{
    /**
     * @throws Exception
     */
    private function renderContent(string $categoryName): string
    {
        $twigWrapper = new TwigWrapper(PMF_ROOT_DIR . '/assets/templates');
        $template = $twigWrapper->loadTemplate('show.twig');

        return $template->renderBlock('content', [
            'isAllCategories' => false,
            'breadcrumb' => '',
            'categoryHeader' => 'Entries in ' . $categoryName,
            'categoryContent' => '',
            'categoryLevelUp' => '',
            'categoryImage' => 'content/user/images/category.png',
            'categoryFaqsHeader' => $categoryName,
            'categoryDescription' => '',
            'categorySubsHeader' => 'Subcategories',
            'subCategoryContent' => null,
        ]);
    }

    /**
     * Category names are stored entity-encoded. CategoryController decodes them, so the
     * template must escape them exactly once (no visible &#039; in headings).
     *
     * @throws Exception
     */
    public function testCategoryNameWithApostropheIsEscapedOnce(): void
    {
        $name = html_entity_decode(
            'Modifications du plan d&#039;étude cadre 2022',
            ENT_QUOTES | ENT_HTML5,
            encoding: 'UTF-8',
        );

        $html = $this->renderContent($name);

        static::assertStringContainsString(
            '<h1 class="h2 pmf-display-2 mb-0">Entries in Modifications du plan d&#039;étude cadre 2022</h1>',
            $html,
        );
        static::assertStringContainsString(
            '<h4 class="pmf-sidebar-card-title">Modifications du plan d&#039;étude cadre 2022</h4>',
            $html,
        );
        static::assertStringContainsString('alt="Modifications du plan d&#039;étude cadre 2022"', $html);
        static::assertStringNotContainsString('&amp;#039;', $html);
    }

    /**
     * @throws Exception
     */
    public function testDecodedCategoryNameMarkupIsEscaped(): void
    {
        $html = $this->renderContent('<script>alert(1)</script>');

        static::assertStringNotContainsString('<script>alert(1)</script>', $html);
        static::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }
}
