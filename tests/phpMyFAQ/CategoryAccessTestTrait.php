<?php

declare(strict_types=1);

namespace phpMyFAQ;

use phpMyFAQ\Database\DatabaseDriver;

/**
 * Seeds the category side of a readable FAQ.
 *
 * Readers only get a FAQ through a category they may enter, so a test that seeds a FAQ for a
 * reader has to put it into a category and say who may enter that category, exactly like the
 * administration does when a category and a FAQ are saved.
 */
trait CategoryAccessTestTrait
{
    /**
     * Opens a category to the given user and group; -1 stands for everyone.
     */
    protected function grantCategoryAccess(
        DatabaseDriver $database,
        int $categoryId,
        int $userId = -1,
        int $groupId = -1,
    ): void {
        $prefix = Database::getTablePrefix();

        foreach (['user' => $userId, 'group' => $groupId] as $dimension => $id) {
            $database->query(sprintf(
                'DELETE FROM %sfaqcategory_%s WHERE category_id = %d AND %s_id = %d',
                $prefix,
                $dimension,
                $categoryId,
                $dimension,
                $id,
            ));
            $database->query(sprintf(
                'INSERT INTO %sfaqcategory_%s (category_id, %s_id) VALUES (%d, %d)',
                $prefix,
                $dimension,
                $dimension,
                $categoryId,
                $id,
            ));
        }
    }

    /**
     * Puts a FAQ into a category everyone may enter.
     */
    protected function placeFaqInPublicCategory(
        DatabaseDriver $database,
        int $faqId,
        string $language = 'en',
        int $categoryId = 1,
    ): void {
        $prefix = Database::getTablePrefix();
        $escapedLanguage = $database->escape($language);

        $database->query(sprintf(
            "DELETE FROM %sfaqcategoryrelations WHERE category_id = %d AND record_id = %d AND record_lang = '%s'",
            $prefix,
            $categoryId,
            $faqId,
            $escapedLanguage,
        ));
        $database->query(sprintf(
            "INSERT INTO %sfaqcategoryrelations (category_id, category_lang, record_id, record_lang) VALUES (%d, '%s', %d, '%s')",
            $prefix,
            $categoryId,
            $escapedLanguage,
            $faqId,
            $escapedLanguage,
        ));

        $this->grantCategoryAccess($database, $categoryId);
    }
}
