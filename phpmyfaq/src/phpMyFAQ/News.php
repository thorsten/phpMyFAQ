<?php

/**
 * The News class for phpMyFAQ news.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @author    Matteo Scaramuccia <matteo@scaramuccia.com>
 * @copyright 2006-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2006-06-25
 */

declare(strict_types=1);

namespace phpMyFAQ;

use Exception;
use phpMyFAQ\Entity\NewsMessage;
use phpMyFAQ\Link\Util\TitleSlugifier;
use phpMyFAQ\News\NewsEvents;
use phpMyFAQ\News\NewsRepository;
use phpMyFAQ\News\NewsRepositoryInterface;
use stdClass;

/**
 * Class News
 *
 * @package phpMyFAQ
 */
readonly class News
{
    /** @var string[] */
    private const array INFORMATION_LINK_SCHEMES = ['http', 'https', 'mailto'];

    /** @var string[] */
    private const array INFORMATION_LINK_TARGETS = ['_blank', '_self', '_parent', '_top'];

    private NewsRepositoryInterface $newsRepository;

    private NewsEvents $newsEvents;

    /**
     * Constructor.
     */
    public function __construct(
        private Configuration $configuration,
        ?NewsRepositoryInterface $newsRepository = null,
    ) {
        $this->newsEvents = new NewsEvents($this->configuration);
        $this->newsRepository = $newsRepository ?? new NewsRepository($this->configuration);
    }

    /**
     * Returns the current news as an array.
     *
     * @param bool $showArchive Show archived news
     * @param bool $active Show active news
     * @return stdClass[]
     * @throws Exception
     */
    public function getAll(bool $showArchive = false, bool $active = true): array
    {
        $output = [];
        $date = new Date($this->configuration);
        $language = $this->configuration->getLanguage()->getLanguage();
        $limit = null;
        if (!$showArchive && $active) {
            $limit = (int) $this->configuration->get(item: 'records.numberOfShownNewsEntries');
        }

        foreach ($this->newsRepository->getLatest($language, $active, $limit) as $row) {
            $entry = new stdClass();
            $entry->url = sprintf(
                '%snews/%d/%s/%s.html',
                $this->configuration->getDefaultUrl(),
                (int) $row->id,
                (string) $row->lang,
                TitleSlugifier::slug((string) $row->header),
            );
            $entry->header = $row->header;
            $entry->content = strip_tags((string) $row->artikel);
            $entry->date = $date->format((string) $row->datum);
            $output[] = $entry;
        }

        return $output;
    }

    /**
     * Return the latest news data.
     *
     * @param bool $showArchive Show archived news
     * @param bool $active Show active news
     * @param bool $forceConfLimit Force to limit in configuration
     * @return array<int, array>
     */
    public function getLatestData(bool $showArchive = false, bool $active = true, bool $forceConfLimit = false): array
    {
        $news = [];
        $language = $this->configuration->getLanguage()->getLanguage();
        $configuredLimit = (int) $this->configuration->get(item: 'records.numberOfShownNewsEntries');
        $limit = null;
        if ($configuredLimit > 0 && !$showArchive) {
            $limit = $configuredLimit;
        }

        foreach ($this->newsRepository->getLatest($language, $active, $limit) as $row) {
            $url = sprintf(
                '%snews/%d/%s/%s.html',
                $this->configuration->getDefaultUrl(),
                (int) $row->id,
                (string) $row->lang,
                TitleSlugifier::slug((string) $row->header),
            );
            $item = [
                'id' => (int) $row->id,
                'lang' => $row->lang,
                'date' => Date::createIsoDate((string) $row->datum, DATE_ATOM),
                'header' => $row->header,
                'content' => $row->artikel,
                'authorName' => $row->author_name,
                'authorEmail' => $row->author_email,
                'active' => 'y' === $row->active,
                'allowComments' => 'y' === $row->comment,
                'link' => $row->link,
                'linkTitle' => $row->linktitel,
                'target' => $row->target,
                'url' => $url,
            ];
            $news[] = $item;
        }

        return $news;
    }

    /**
     * Fetches paginated news data with sorting support for API.
     *
     * @param bool $active Filter by active status
     * @param int $limit Number of items per page
     * @param int $offset Starting offset
     * @param string $sortField Field to sort by
     * @param string $sortOrder Sort direction (ASC, DESC)
     * @return array
     */
    public function getLatestDataPaginated(
        bool $active = true,
        int $limit = 25,
        int $offset = 0,
        string $sortField = 'datum',
        string $sortOrder = 'DESC',
    ): array {
        $news = [];
        $language = $this->configuration->getLanguage()->getLanguage();

        foreach ($this->newsRepository->getLatestPaginated(
            $language,
            $active,
            $limit,
            $offset,
            $sortField,
            $sortOrder,
        ) as $row) {
            $url = sprintf(
                '%snews/%d/%s/%s.html',
                $this->configuration->getDefaultUrl(),
                (int) $row->id,
                (string) $row->lang,
                TitleSlugifier::slug((string) $row->header),
            );
            $item = [
                'id' => (int) $row->id,
                'lang' => $row->lang,
                'date' => Date::createIsoDate((string) $row->datum, DATE_ATOM),
                'header' => $row->header,
                'content' => $row->artikel,
                'authorName' => $row->author_name,
                'authorEmail' => $row->author_email,
                'active' => 'y' === $row->active,
                'allowComments' => 'y' === $row->comment,
                'link' => $row->link,
                'linkTitle' => $row->linktitel,
                'target' => $row->target,
                'url' => $url,
            ];
            $news[] = $item;
        }

        return $news;
    }

    /**
     * Counts total news entries for current language.
     *
     * @param bool $active Filter by active status
     * @return int Total count
     */
    public function countLatestData(bool $active = true): int
    {
        $language = $this->configuration->getLanguage()->getLanguage();
        return $this->newsRepository->countLatest($language, $active);
    }

    /**
     * Fetches all news headers.
     */
    public function getHeader(): array
    {
        $headers = [];
        $language = $this->configuration->getLanguage()->getLanguage();
        foreach ($this->newsRepository->getHeaders($language) as $header) {
            $headers[(int) $header->id] = [
                'id' => $header->id,
                'lang' => $header->lang,
                'header' => $header->header,
                'date' => Date::createIsoDate((string) $header->datum),
                'active' => $header->active,
            ];
        }

        return $headers;
    }

    /**
     * Fetches a news entry identified by its ID.
     *
     * @param int  $newsId ID of news
     * @param bool $admin Is admin
     * @return array<string, mixed>
     */
    public function get(int $newsId, bool $admin = false): array
    {
        $row = $this->newsRepository->getById($newsId, $this->configuration->getLanguage()->getLanguage());
        if (!$row) {
            return [];
        }

        $content = $row->artikel;
        $active = 'y' === $row->active;
        $allowComments = 'y' === $row->comment;
        if (!$admin && !$active) {
            $content = Translation::get(key: 'err_inactiveNews');
        }

        return [
            'id' => $row->id,
            'lang' => $row->lang,
            'date' => Date::createIsoDate((string) $row->datum),
            'header' => $row->header,
            'content' => $content,
            'authorName' => $row->author_name,
            'authorEmail' => $row->author_email,
            'active' => $active,
            'allowComments' => $allowComments,
            'link' => $row->link,
            'linkTitle' => $row->linktitel,
            'target' => $row->target,
        ];
    }

    /**
     * Adds a new news entry.
     *
     * @param NewsMessage $newsMessage NewsMessage object with news data
     */
    public function create(NewsMessage $newsMessage): bool
    {
        $created = $this->newsRepository->insert($this->sanitizeInformationLink($newsMessage));
        $this->newsEvents->created($created, $newsMessage);

        return $created;
    }

    /**
     * Updates a new news entry identified by its ID.
     *
     * @param NewsMessage $newsMessage NewsMessage object with news data
     */
    public function update(NewsMessage $newsMessage): bool
    {
        $updated = $this->newsRepository->update($this->sanitizeInformationLink($newsMessage));
        $this->newsEvents->updated($updated, $newsMessage);

        return $updated;
    }

    /**
     * Only http(s), mailto and site-relative links may be used as the information link;
     * javascript:, data: and friends are dropped. Control characters are rejected outright
     * because browsers strip them before parsing the scheme.
     */
    public static function isSafeInformationLink(string $link): bool
    {
        $link = trim($link);
        if ($link === '' || preg_match('/[\x00-\x1F\x7F]/', $link) === 1) {
            return false;
        }

        $scheme = parse_url($link, PHP_URL_SCHEME);
        if (is_string($scheme)) {
            return in_array(strtolower($scheme), self::INFORMATION_LINK_SCHEMES, strict: true);
        }

        return preg_match('#^(?:/|\./|\#)#', $link) === 1;
    }

    /**
     * Builds the information link HTML, returns an empty string if the link is not safe to render.
     */
    public function buildInformationLink(string $link, string $target, string $linkTitle): string
    {
        if (!self::isSafeInformationLink($link)) {
            return '';
        }

        // No double encoding: stored values are already filtered with FILTER_SANITIZE_SPECIAL_CHARS
        $flags = ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5;

        return sprintf(
            '</p><p>%s<a href="%s" target="%s">%s</a>',
            Translation::getString(key: 'msgInfo'),
            htmlspecialchars(trim($link), $flags, encoding: 'UTF-8', double_encode: false),
            self::normalizeInformationLinkTarget($target),
            htmlspecialchars($linkTitle, $flags, encoding: 'UTF-8', double_encode: false),
        );
    }

    private static function normalizeInformationLinkTarget(string $target): string
    {
        return in_array($target, self::INFORMATION_LINK_TARGETS, strict: true) ? $target : '_self';
    }

    /**
     * Drops unsafe information links and restricts the link target before the news entry is stored.
     */
    private function sanitizeInformationLink(NewsMessage $newsMessage): NewsMessage
    {
        $link = trim($newsMessage->getLink());

        return $newsMessage
            ->setLink(self::isSafeInformationLink($link) ? $link : '')
            ->setLinkTarget(self::normalizeInformationLinkTarget($newsMessage->getLinkTarget()));
    }

    /**
     * Deletes a news entry identified by its ID.
     *
     * @param int $newsId News ID
     * @todo   check if there are comments attached to the deleted news
     */
    public function delete(int $newsId): bool
    {
        $language = $this->configuration->getLanguage()->getLanguage();
        $deleted = $this->newsRepository->delete($newsId, $language);
        $this->newsEvents->deleted($deleted, $newsId, $language);

        return $deleted;
    }

    /**
     * Activates/Deactivates a news message
     *
     * @param int $newsId News ID
     */
    public function activate(int $newsId): bool
    {
        return $this->newsRepository->activate($newsId, status: true);
    }

    public function deactivate(int $newsId): bool
    {
        return $this->newsRepository->activate($newsId, status: false);
    }
}
