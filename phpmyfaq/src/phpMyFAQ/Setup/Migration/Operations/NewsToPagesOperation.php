<?php

/**
 * Copies the news entries and their comments into custom pages of the type "news".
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

namespace phpMyFAQ\Setup\Migration\Operations;

use DateTime;
use phpMyFAQ\Configuration;
use phpMyFAQ\CustomPage\ExternalLink;
use phpMyFAQ\Database;
use phpMyFAQ\Link\Util\TitleSlugifier;
use stdClass;
use Throwable;

/**
 * Copies every faqnews row that has no page yet into faqcustompages and moves its comments.
 *
 * Nothing is deleted: the news table stays until the news module is removed. The operation runs
 * without a transaction, so it is safe to run twice and safe to run after a run that stopped half
 * way. A news entry counts as copied when a page carries its id in legacy_news_id, and a comment
 * counts as moved when it no longer has the type "news"; type and record id change in one statement.
 * The copy is written before its comments are moved, so every partial state is completed by the next run.
 */
final readonly class NewsToPagesOperation implements OperationInterface
{
    /** Length of the slug column of faqcustompages */
    private const int SLUG_LENGTH = 255;

    /** The range a TIMESTAMP column of MySQL and MariaDB stores in every time zone */
    private const string EARLIEST_DATE = '1970-01-02 00:00:00';

    private const string LATEST_DATE = '2037-12-31 23:59:59';

    public function __construct(
        private Configuration $configuration,
    ) {
    }

    public function getType(): string
    {
        return 'news_to_pages';
    }

    public function getDescription(): string
    {
        return 'Copy the news entries and their comments to custom pages of the type "news"';
    }

    public function execute(): bool
    {
        try {
            return $this->convert();
        } catch (Throwable $throwable) {
            $this->configuration
                ->getLogger()
                ->error(sprintf('News could not be converted to pages: %s', $throwable->getMessage()));

            return false;
        }
    }

    public function toArray(): array
    {
        return [
            'type' => $this->getType(),
            'description' => $this->getDescription(),
        ];
    }

    private function convert(): bool
    {
        $db = $this->configuration->getDb();
        $prefix = Database::getTablePrefix();

        $newsRows = $db->fetchAll($db->query(sprintf('SELECT * FROM %sfaqnews ORDER BY id', $prefix))) ?? [];
        $nextPageId = $this->highestPageId() + 1;

        foreach ($newsRows as $news) {
            $newsId = (int) $news->id;

            $pageId = $this->pageIdOfNews($newsId, (string) $news->lang);
            if ($pageId === null) {
                $pageId = $nextPageId++;
                if (!$this->copy($news, $pageId)) {
                    $this->configuration
                        ->getLogger()
                        ->error(sprintf('News %d could not be copied to a page.', $newsId));

                    return false;
                }
            }

            if (!$this->moveComments($newsId, $pageId)) {
                $this->configuration->getLogger()->error(sprintf('Comments of news %d could not be moved.', $newsId));

                return false;
            }
        }

        return true;
    }

    private function highestPageId(): int
    {
        $db = $this->configuration->getDb();
        $row = $db->fetchObject($db->query(sprintf(
            'SELECT MAX(id) AS highest FROM %sfaqcustompages',
            Database::getTablePrefix(),
        )));

        return $row instanceof stdClass ? (int) $row->highest : 0;
    }

    private function pageIdOfNews(int $newsId, string $language): ?int
    {
        $db = $this->configuration->getDb();
        $row = $db->fetchObject($db->query(sprintf(
            "SELECT id FROM %sfaqcustompages WHERE legacy_news_id = %d AND lang = '%s'",
            Database::getTablePrefix(),
            $newsId,
            $db->escape($language),
        )));

        return $row instanceof stdClass ? (int) $row->id : null;
    }

    private function moveComments(int $newsId, int $pageId): bool
    {
        $db = $this->configuration->getDb();

        return (
            $db->query(sprintf(
                "UPDATE %sfaqcomments SET type = 'page', id = %d WHERE type = 'news' AND id = %d",
                Database::getTablePrefix(),
                $pageId,
                $newsId,
            )) !== false
        );
    }

    private function copy(stdClass $news, int $pageId): bool
    {
        $db = $this->configuration->getDb();
        $language = (string) $news->lang;

        // The input filter of 4.2 stored quotes as entities: decoded once, the link is validated as it was meant
        $storedLink = $this->decoded($news->link ?? null);
        $link = ExternalLink::tryFromStrings(
            $storedLink,
            $this->nullableString($news->linktitel ?? null),
            $this->nullableString($news->target ?? null),
        );
        $content = (string) $news->artikel;
        if (!$link instanceof ExternalLink) {
            $content .= $this->linkInText((int) $news->id, $storedLink, $this->decoded($news->linktitel ?? null));
        }

        $date = $this->dateOf((string) $news->datum);
        $quoted = static fn(?string $value): string => $value === null ? 'NULL' : sprintf("'%s'", $db->escape($value));

        return (
            $db->query(sprintf(
                'INSERT INTO %sfaqcustompages (id, lang, page_title, slug, content, author_name, author_email, active, '
                . 'created, updated, seo_title, seo_description, seo_robots, page_type, published, expires, link, '
                . 'link_title, link_target, allow_comments, legacy_news_id) '
                . "VALUES (%d, '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', NULL, NULL, NULL, 'index,follow', 'news', "
                . "'%s', NULL, %s, %s, %s, %d, %d)",
                Database::getTablePrefix(),
                $pageId,
                $db->escape($language),
                $db->escape((string) $news->header),
                $db->escape($this->uniqueSlug((string) $news->header, (int) $news->id, $language)),
                $db->escape($content),
                $db->escape((string) ($news->author_name ?? '')),
                $db->escape((string) ($news->author_email ?? '')),
                (string) $news->active === 'y' ? 'y' : 'n',
                $date,
                $date,
                $quoted($link?->url),
                $quoted($link?->title),
                $quoted($link?->target),
                (string) $news->comment === 'y' ? 1 : 0,
                (int) $news->id,
            )) !== false
        );
    }

    private function nullableString(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }

    private function decoded(mixed $value): string
    {
        return html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, encoding: 'UTF-8');
    }

    /**
     * phpMyFAQ 4.2 also rendered mailto: and site-relative links, which a page cannot carry as its external link:
     * they move into the text as a paragraph of their own. Every other link is dropped and logged.
     *
     * @return string the paragraph to append to the content, empty when there is nothing to append
     */
    private function linkInText(int $newsId, string $link, string $title): string
    {
        if (trim($link) === '') {
            return '';
        }

        // Invalid UTF-8 is replaced, not emptied; a link that still encodes to nothing is no link
        $href = $this->isMailOrSiteRelative($link) ? $this->encoded(trim($link)) : '';
        if ($href === '') {
            $this->configuration->getLogger()->warning('The link of a news entry is no http(s), mailto or site-relative link and was dropped.', [
                'news_id' => $newsId,
                'link' => $link,
            ]);

            return '';
        }

        $title = trim($title);

        return sprintf('<p><a href="%s">%s</a></p>', $href, $title === '' ? $href : $this->encoded($title));
    }

    private function encoded(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, encoding: 'UTF-8');
    }

    /**
     * A mailto: address or a reference within the site ("/", "./" or "#", but not the protocol-relative "//").
     * Browsers read a backslash like a slash ("/\host" is "//host"), so a link with a backslash is none of them.
     */
    private function isMailOrSiteRelative(string $link): bool
    {
        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $link) === 1) {
            return false;
        }

        $link = trim($link);
        if (preg_match('/^mailto:.+/i', $link) === 1) {
            return true;
        }

        return preg_match('#^(?:/(?!/)|\./|\#)#', $link) === 1;
    }

    /**
     * The date of a news entry is "YmdHis". An entry with a date that does not parse or that a TIMESTAMP column of
     * MySQL and MariaDB cannot store gets the time of the migration.
     */
    private function dateOf(string $datum): string
    {
        $date = DateTime::createFromFormat('!YmdHis', $datum);
        $errors = DateTime::getLastErrors();
        $parsed = $date !== false && ($errors === false || ($errors['warning_count'] + $errors['error_count']) === 0);
        if (!$parsed || $date < new DateTime(self::EARLIEST_DATE) || $date > new DateTime(self::LATEST_DATE)) {
            $date = new DateTime();
        }

        return $date->format('Y-m-d H:i:s');
    }

    /**
     * The public route of a page only matches [a-z0-9\-_]+, and a slug is unique within its language.
     */
    private function uniqueSlug(string $header, int $newsId, string $language): string
    {
        $slug = strtolower(TitleSlugifier::slug($header));
        $slug = trim((string) preg_replace('/[^a-z0-9\-_]/', replacement: '', subject: $slug), characters: '-');
        $slug = trim(substr($slug, offset: 0, length: self::SLUG_LENGTH), characters: '-');
        if ($slug === '') {
            $slug = 'news-' . $newsId;
        }

        $candidate = $slug;
        for ($suffix = 1; $this->slugExists($candidate, $language); ++$suffix) {
            // The suffix has to fit, so the base is cut, not the finished slug
            $ending = '-' . $suffix;
            $base = trim(substr($slug, offset: 0, length: self::SLUG_LENGTH - strlen($ending)), characters: '-');
            $candidate = ($base === '' ? 'news-' . $newsId : $base) . $ending;
        }

        return $candidate;
    }

    private function slugExists(string $slug, string $language): bool
    {
        $db = $this->configuration->getDb();
        $row = $db->fetchObject($db->query(sprintf(
            "SELECT COUNT(*) AS taken FROM %sfaqcustompages WHERE slug = '%s' AND lang = '%s'",
            Database::getTablePrefix(),
            $db->escape($slug),
            $db->escape($language),
        )));

        return $row instanceof stdClass && (int) $row->taken > 0;
    }
}
