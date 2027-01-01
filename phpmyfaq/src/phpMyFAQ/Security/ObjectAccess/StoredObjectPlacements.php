<?php

/**
 * Database-backed resolver of the placements of stored FAQs and attachments.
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
 * @since     2026-12-12
 */

declare(strict_types=1);

namespace phpMyFAQ\Security\ObjectAccess;

use phpMyFAQ\Attachment\AttachmentException;
use phpMyFAQ\Attachment\AttachmentFactory;
use phpMyFAQ\Category;
use phpMyFAQ\Category\Relation;
use phpMyFAQ\Configuration;

/**
 * Reads the placements of stored FAQs and attachments from the database.
 */
final class StoredObjectPlacements implements ObjectPlacementResolver
{
    private ?Relation $categoryRelation = null;

    public function __construct(
        private readonly Configuration $configuration,
    ) {
    }

    /**
     * @throws AttachmentException
     */
    #[\Override]
    public function placementsOf(StoredFaq|StoredFaqInLanguage|StoredAttachment $subject): array
    {
        return match (true) {
            $subject instanceof StoredFaq => $this->ofFaq($subject->id),
            $subject instanceof StoredFaqInLanguage => [$this->ofTranslation($subject->id, $subject->language)],
            $subject instanceof StoredAttachment => [$this->ofAttachment($subject->id)],
        };
    }

    /**
     * Record permissions, tags and the like are shared by every translation, so each language
     * is paired with the categories of all translations.
     *
     * @return list<Placement>
     */
    private function ofFaq(int $faqId): array
    {
        // Language::isLanguageAvailable(0) answers for all records, not for "no record".
        if ($faqId < 1) {
            return [];
        }

        $languages = array_values(array_unique($this->configuration->getLanguage()->isLanguageAvailable($faqId)));
        if ($languages === []) {
            return [];
        }

        $categoryIds = $this->categoryRelation()->getCategoryIdsForAllLanguages($faqId);

        return array_map(static fn(string $language): Placement => Placement::in($categoryIds, $language), $languages);
    }

    /**
     * A translation that does not exist has no category: it is judged like uncategorized
     * content in that language.
     */
    private function ofTranslation(int $faqId, string $language): Placement
    {
        return Placement::in(array_keys($this->categoryRelation()->getCategories($faqId, $language)), $language);
    }

    /**
     * @throws AttachmentException
     */
    private function ofAttachment(int $attachmentId): Placement
    {
        $attachment = AttachmentFactory::create($attachmentId);

        return $this->ofTranslation($attachment->getRecordId(), $attachment->getRecordLang());
    }

    /**
     * Building a Category loads the whole category tree, so the relation is built once and
     * reused for every placement this resolver is asked for.
     */
    private function categoryRelation(): Relation
    {
        return $this->categoryRelation ??= new Relation(
            $this->configuration,
            new Category($this->configuration, [], withPermission: false),
        );
    }
}
