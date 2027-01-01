<?php

/**
 * Reads the page type and the news fields of an administration request onto a custom page.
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

use DateTime;
use phpMyFAQ\Entity\CustomPageEntity;
use phpMyFAQ\Enums\PageType;
use phpMyFAQ\Filter;
use phpMyFAQ\Translation;

final readonly class NewsFieldsReader
{
    /**
     * Reads the page type and the news fields of a request onto the page.
     *
     * A request without a page type keeps the type the page has; an unknown page type is refused.
     *
     * @param PageType|null $fixedType the type of the page a translation belongs to, which the request cannot change
     * @return string|null the translated message of the first invalid field, null when all are valid
     */
    public function applyTo(\stdClass $data, CustomPageEntity $page, ?PageType $fixedType = null): ?string
    {
        $type = match (true) {
            $fixedType !== null => $fixedType,
            ($data->pageType ?? null) === null => $page->getPageType(),
            default => PageType::tryFrom(is_scalar($data->pageType) ? (string) $data->pageType : ''),
        };
        if ($type === null) {
            return Translation::getString(key: 'ad_page_invalid_type');
        }

        $page->setPageType($type);
        if ($type === PageType::Page) {
            $page->setPublished(null)->setExpires(null)->setExternalLink(null)->setAllowComments(false);

            return null;
        }

        $published = $this->dateFrom($data->published ?? null);
        $expires = $this->dateFrom($data->expires ?? null);
        if ($published === false || $expires === false) {
            return Translation::getString(key: 'ad_page_invalid_date');
        }

        if ($expires !== null && $expires <= ($published ?? $page->getCreated())) {
            return Translation::getString(key: 'ad_page_expiry_before_publication');
        }

        try {
            $link = ExternalLink::fromStrings(
                is_string($data->link ?? null) ? $data->link : null,
                Filter::filterVar($data->linkTitle ?? '', FILTER_SANITIZE_SPECIAL_CHARS, ''),
                is_string($data->linkTarget ?? null) ? $data->linkTarget : null,
            );
        } catch (\InvalidArgumentException) {
            return Translation::getString(key: 'ad_page_invalid_link');
        }

        $page
            ->setPublished($published)
            ->setExpires($expires)
            ->setExternalLink($link)
            ->setAllowComments(($data->allowComments ?? false) === true);

        return null;
    }

    /**
     * @return DateTime|false|null null for an empty value, false for a value that is not a date
     */
    private function dateFrom(mixed $value): DateTime|false|null
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (!is_string($value)) {
            return false;
        }

        $date = DateTime::createFromFormat('!Y-m-d\TH:i', $value);
        $errors = DateTime::getLastErrors();

        return $date === false || $errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)
            ? false
            : $date;
    }
}
