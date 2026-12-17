<?php

/**
 * The main Sitemap class.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2007-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2007-03-30
 */

declare(strict_types=1);

namespace phpMyFAQ;

use Exception;
use League\CommonMark\CommonMarkConverter;
use League\CommonMark\Exception\CommonMarkException;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Faq\QueryHelper;
use phpMyFAQ\Faq\ReadScope;
use phpMyFAQ\Link\Util\TitleSlugifier;
use stdClass;

/**
 * Class Sitemap
 *
 * @package phpMyFAQ
 */
class Sitemap
{
    /**
     * User
     */
    private int $user = -1;

    /**
     * Groups.
     *
     * @var int[]
     */
    private array $groups = [];

    /**
     * Flag for Group support.
     */
    private bool $groupSupport = false;

    /**
     * Resolved by setUser(); null leaves the read gate off, as for anonymous requesters.
     */
    private ?ReadScope $readScope = null;

    /**
     * Constructor.
     */
    public function __construct(
        private readonly Configuration $configuration,
    ) {
        if ($this->configuration->get(item: 'security.permLevel') !== 'basic') {
            $this->groupSupport = true;
        }
    }

    public function setUser(int $userId = -1): void
    {
        $this->user = $userId;
        $this->readScope = ReadScope::forUserId($this->configuration, $userId);
    }

    /**
     * The sitemap builds its own permission clause instead of going through QueryHelper, so the
     * read scope has to be appended explicitly here.
     */
    private function readScopeFragment(): string
    {
        return ($this->readScope ?? ReadScope::unrestricted())->toSqlFragment();
    }

    /**
     * Renders the permissions of the categories, which override those of their FAQs.
     */
    private function queryHelper(): QueryHelper
    {
        return new QueryHelper($this->user, $this->groups, $this->readScope ?? ReadScope::unrestricted());
    }

    /**
     * @param int[] $groups
     */
    public function setGroups(array $groups): void
    {
        $this->groups = $groups;
    }

    /**
     * Returns all available first letters.
     * @return stdClass[]
     */
    public function getAllFirstLetters(): array
    {
        $groupList = $this->normalizeIdList($this->groups);
        $permPart = sprintf('( fdu.user_id = %d OR fdu.user_id = -1 )', $this->user);

        if ($this->groupSupport) {
            // Both dimensions have to match, same semantics as Faq\QueryHelper::queryPermission()
            $permPart = sprintf(
                '( fdg.group_id IN (%s) AND ( fdu.user_id = -1 OR fdu.user_id = %d ) )',
                $groupList,
                $this->user,
            );
        }

        $letters = [];
        $now = date(format: 'YmdHis');

        $query = sprintf(
            "
            SELECT
                DISTINCT UPPER(%s(fd.thema, 1, 1)) AS letters
            FROM
                %sfaqdata fd
            LEFT JOIN
                %sfaqdata_group AS fdg
            ON
                fd.id = fdg.record_id
            LEFT JOIN
                %sfaqdata_user AS fdu
            ON
                fd.id = fdu.record_id
            WHERE
                fd.lang = '%s'
            AND
                fd.status = '%s'
            AND
                fd.date_start <= '%s'
            AND
                fd.date_end >= '%s'
            AND
                %s
            ORDER BY
                letters",
            $this->configuration->getDb() instanceof Sqlite3 ? 'SUBSTR' : 'SUBSTRING',
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            $this->configuration->getDb()->escape($this->configuration->getLanguage()->getLanguage()),
            FaqStatus::Published->value,
            $now,
            $now,
            $permPart . $this->readScopeFragment() . ' '
                . $this->queryHelper()->queryAnyCategoryPermission($this->groupSupport),
        );

        $result = $this->configuration->getDb()->query($query);
        while (true) {
            $row = $this->configuration->getDb()->fetchObject($result);
            if (!$row instanceof stdClass) {
                break;
            }

            $letter = new stdClass();
            $letter->letter = Strings::strtoupper((string) $row->letters);

            if (Strings::preg_match("/^\w+/iu", $letter->letter) !== 0) {
                $letter->url = sprintf(
                    '%ssitemap/%s/%s.html',
                    $this->configuration->getDefaultUrl(),
                    $letter->letter,
                    $this->configuration->getLanguage()->getLanguage(),
                );
            }

            $letters[] = $letter;
        }

        return $letters;
    }

    /**
     * Returns all records from the current first letter.
     *
     * @param string $letter Letter
     * @return stdClass[]
     * @throws Exception
     * @throws CommonMarkException
     */
    public function getFaqsFromLetter(string $letter = 'A'): array
    {
        $groupList = $this->normalizeIdList($this->groups);
        $permPart = sprintf('( fdu.user_id = %d OR fdu.user_id = -1 )', $this->user);

        if ($this->groupSupport) {
            // Both dimensions have to match, same semantics as Faq\QueryHelper::queryPermission()
            $permPart = sprintf(
                '( fdg.group_id IN (%s) AND ( fdu.user_id = -1 OR fdu.user_id = %d ) )',
                $groupList,
                $this->user,
            );
        }

        $letter = Strings::strtoupper($this->configuration->getDb()->escape(Strings::substr($letter, 0, 1)));

        $faqs = [];
        $now = date(format: 'YmdHis');

        $query = sprintf(
            "
                    SELECT
                        fd.thema AS thema,
                        fd.id AS id,
                        fd.lang AS lang,
                        fcr.category_id AS category_id,
                        fd.content AS snap
                    FROM
                        %sfaqcategoryrelations fcr,
                        %sfaqdata fd
                    LEFT JOIN
                        %sfaqdata_group AS fdg
                    ON
                        fd.id = fdg.record_id
                    LEFT JOIN
                        %sfaqdata_user AS fdu
                    ON
                        fd.id = fdu.record_id
                    WHERE
                        fd.id = fcr.record_id
                    AND
                        fd.lang = fcr.record_lang
                    AND
                        fd.thema LIKE '%s%%'
                    AND
                        fd.lang = '%s'
                    AND
                        fd.status = '%s'
                    AND
                        fd.date_start <= '%s'
                    AND
                        fd.date_end >= '%s'
                    AND
                        %s",
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            $this->configuration->getDb()->escape($letter),
            $this->configuration->getDb()->escape($this->configuration->getLanguage()->getLanguage()),
            FaqStatus::Published->value,
            $now,
            $now,
            $permPart . $this->readScopeFragment() . ' '
                . $this->queryHelper()->queryCategoryPermission($this->groupSupport),
        );

        $result = $this->configuration->getDb()->query($query);
        $oldId = 0;
        $commonMarkConverter = new CommonMarkConverter([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);

        while (true) {
            $row = $this->configuration->getDb()->fetchObject($result);
            if (!$row instanceof stdClass) {
                break;
            }

            $faqId = (int) $row->id;
            if ($oldId !== $faqId) {
                $question = (string) $row->thema;
                $faq = new stdClass();
                $faq->question = $question;
                $faq->url = sprintf(
                    '%scontent/%d/%d/%s/%s.html',
                    $this->configuration->getDefaultUrl(),
                    (int) $row->category_id,
                    $faqId,
                    (string) $row->lang,
                    TitleSlugifier::slug($question),
                );

                $answer = strip_tags((string) $row->snap);
                if ($this->configuration->get(item: 'main.enableMarkdownEditor')) {
                    $answer = strip_tags($commonMarkConverter->convert((string) $row->snap)->getContent());
                }

                $faq->answer = Utils::chopString($answer, 25);

                $faqs[] = $faq;
            }

            $oldId = $faqId;
        }

        return $faqs;
    }

    /**
     * @param array<int|string> $ids
     */
    private function normalizeIdList(array $ids): string
    {
        $normalizedIds = array_map(static fn($id): int => (int) $id, $ids);

        return $normalizedIds === [] ? '-1' : implode(', ', $normalizedIds);
    }
}
