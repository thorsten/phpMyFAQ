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
 * @copyright 2026 phpMyFAQ Team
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

        $link = ExternalLink::tryFromStrings(
            $this->nullableString($news->link ?? null),
            $this->nullableString($news->linktitel ?? null),
            $this->nullableString($news->target ?? null),
        );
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
                $db->escape((string) $news->artikel),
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

    /**
     * The date of a news entry is "YmdHis"; an entry with an unreadable date gets the time of the migration.
     */
    private function dateOf(string $datum): string
    {
        $date = DateTime::createFromFormat('!YmdHis', $datum);

        return ($date === false ? new DateTime() : $date)->format('Y-m-d H:i:s');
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
