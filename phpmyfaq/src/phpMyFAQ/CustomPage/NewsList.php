<?php

/**
 * The visible news pages as the start page, the archive and the API show them.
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
 * @since     2026-12-14
 */

declare(strict_types=1);

namespace phpMyFAQ\CustomPage;

use phpMyFAQ\Configuration;
use phpMyFAQ\CustomPage;
use phpMyFAQ\Date;
use phpMyFAQ\Entity\CustomPageEntity;
use stdClass;

final readonly class NewsList
{
    public function __construct(
        private Configuration $configuration,
        private CustomPage $customPage,
    ) {
    }

    /**
     * The newest news, as many as the configuration shows on the start page.
     *
     * @return list<stdClass>
     */
    public function latest(): array
    {
        $limit = (int) $this->configuration->get(item: 'records.numberOfShownNewsEntries');
        if ($limit <= 0) {
            return [];
        }

        return $this->page($limit, 0);
    }

    /**
     * @return list<stdClass>
     */
    public function page(int $limit, int $offset): array
    {
        return array_map($this->toItem(...), $this->customPage->getVisibleNews($limit, $offset));
    }

    public function total(): int
    {
        return $this->customPage->countVisibleNews();
    }

    private function toItem(CustomPageEntity $page): stdClass
    {
        $item = new stdClass();
        $item->url = sprintf('%spage/%s.html', $this->configuration->getDefaultUrl(), $page->getSlug());
        // Title and content hold entities (the title from the input filter, the content as HTML); the template
        // escapes the text once
        $item->header = $this->text($page->getPageTitle());
        $item->content = $this->text(strip_tags($page->getContent()));
        $item->date = new Date($this->configuration)->format($page->getPublicationDate()->format('YmdHis'));

        return $item;
    }

    private function text(string $html): string
    {
        return html_entity_decode($html, ENT_QUOTES | ENT_HTML5, encoding: 'UTF-8');
    }
}
