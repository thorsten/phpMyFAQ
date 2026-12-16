<?php

/**
 * Helper class for phpMyFAQ categories.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2009-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2009-09-07
 */

declare(strict_types=1);

namespace phpMyFAQ\Helper;

use phpMyFAQ\Category;
use phpMyFAQ\Category\Language\CategoryLanguageService;
use phpMyFAQ\Category\Relation;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Instance\ImageDirectory;
use phpMyFAQ\Language\LanguageCodes;
use phpMyFAQ\Link;
use phpMyFAQ\Link\Util\TitleSlugifier;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\Strings;
use phpMyFAQ\Translation;
use phpMyFAQ\User;

/**
 * Class CategoryHelper
 *
 * @package phpMyFAQ\Helper
 */
class CategoryHelper extends AbstractHelper
{
    /**
     * Renders the static tree with the number of records.
     */
    public function renderCategoryTree(int $parentId = 0): string
    {
        [$categoryTree, $normalizedCategoryNumbers, $aggregatedNumbers] = $this->gatherCategoryData();

        if ([] !== $categoryTree) {
            return sprintf('<ul class="pmf-category-overview">%s</ul>', $this->buildCategoryList(
                $categoryTree,
                $parentId,
                $aggregatedNumbers,
                $normalizedCategoryNumbers,
            ));
        }

        $languagesAvailable = $this->getCategory()->getCategoryLanguagesTranslated($parentId);
        return sprintf(
            '<p>%s</p><ul class="pmf-category-overview">%s</ul>',
            Translation::getString('msgCategoryMissingButTranslationAvailable'),
            $this->buildAvailableCategoryTranslationsList($languagesAvailable),
        );
    }

    /**
     * Gathers the raw category tree and FAQ-count arrays shared by the HTML
     * renderer and the structured-data builder.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>, 2: array<int, int>}
     */
    private function gatherCategoryData(): array
    {
        $categoryRelation = new Relation($this->getConfiguration(), $this->getCategory());
        $categoryRelation->setGroups($this->getCategory()->getGroups());

        $categoryTree = $this->getCategory()->getOrderedCategories();
        $categoryNumbers = $categoryRelation->getCategoryWithFaqs();
        $normalizedCategoryNumbers = $this->normalizeCategoryTree($categoryTree, $categoryNumbers);
        $aggregatedNumbers = $categoryRelation->getAggregatedFaqNumbers($normalizedCategoryNumbers);

        return [$categoryTree, $normalizedCategoryNumbers, $aggregatedNumbers];
    }

    /**
     * Returns the number of FAQs per category ID, the FAQs of all subcategories included.
     *
     * @return array<int, int>
     */
    public function getAggregatedFaqNumbers(): array
    {
        return $this->gatherCategoryData()[2];
    }

    /**
     * Returns the category tree as a nested data structure for Twig rendering.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getCategoryTreeData(int $parentId = 0): array
    {
        [$categoryTree, $normalizedCategoryNumbers, $aggregatedNumbers] = $this->gatherCategoryData();

        if ([] === $categoryTree) {
            return [];
        }

        return $this->buildCategoryNodes($categoryTree, $parentId, $aggregatedNumbers, $normalizedCategoryNumbers);
    }

    /**
     * Recursively builds the nested category node array.
     *
     * @param array<int, array<string, mixed>> $categoryTree
     * @param array<int, int> $aggregatedNumbers
     * @param array<int, array<string, mixed>> $categoryNumbers
     * @return array<int, array<string, mixed>>
     */
    public function buildCategoryNodes(
        array $categoryTree,
        int $parentId = 0,
        array $aggregatedNumbers = [],
        array $categoryNumbers = [],
    ): array {
        $nodes = [];
        $imageDirectory = ImageDirectory::ofCurrentInstance();

        foreach ($categoryTree as $categoryId => $node) {
            if ((int) $node['parent_id'] !== $parentId) {
                continue;
            }

            $faqCount = (int) ($aggregatedNumbers[$node['id']] ?? 0);
            $hasFaqs = (int) ($categoryNumbers[$categoryId]['faqs'] ?? 0) > 0;

            // Names and descriptions are stored entity-encoded, the Twig template escapes them on output
            $name = $this->decoded((string) ($node['name'] ?? ''));
            $description = trim($this->decoded((string) ($node['description'] ?? '')));
            $imageFile = trim((string) ($node['image'] ?? ''));
            $image = $imageFile !== ''
                ? $this->configuration->getDefaultUrl() . $imageDirectory->urlPathOf($imageFile)
                : null;

            $nodes[] = [
                'id' => (int) $node['id'],
                'name' => $name,
                'description' => $description === '' ? null : $description,
                'url' => sprintf(
                    '%scategory/%d/%s.html',
                    $this->configuration->getDefaultUrl(),
                    (int) $node['id'],
                    TitleSlugifier::slug($name),
                ),
                'image' => $image,
                'faqCount' => $faqCount,
                'faqCountLabel' => $this->plurals()->get(key: 'plmsgEntries', number: $faqCount),
                'hasFaqs' => $hasFaqs,
                'avatarColor' => sprintf('hsl(%d, 55%%, 45%%)', abs(crc32($name)) % 360),
                'children' => $this->buildCategoryNodes(
                    $categoryTree,
                    (int) $node['id'],
                    $aggregatedNumbers,
                    $categoryNumbers,
                ),
            ];
        }

        return $nodes;
    }

    /**
     * The category form stores its values entity-encoded (FILTER_SANITIZE_SPECIAL_CHARS), and Twig escapes
     * every value again: decoded once here, a stored value reaches the HTML with exactly one layer of escaping.
     */
    private function decoded(string $stored): string
    {
        return html_entity_decode($stored, ENT_QUOTES | ENT_HTML5, encoding: 'UTF-8');
    }

    /**
     * Builds a category list
     *
     * @param array<int, array<string, mixed>> $categoryTree
     * @param array<int, int> $aggregatedNumbers
     * @param array<int, array<string, mixed>> $categoryNumbers
     */
    public function buildCategoryList(
        array $categoryTree,
        int $parentId = 0,
        array $aggregatedNumbers = [],
        array $categoryNumbers = [],
    ): string {
        $html = '';
        foreach ($categoryTree as $categoryId => $node) {
            if ((int) ($node['parent_id'] ?? 0) !== $parentId) {
                continue;
            }

            $nodeId = (int) ($node['id'] ?? 0);
            $number = $aggregatedNumbers[$nodeId] ?? 0;

            $name = (string) ($node['name'] ?? '');
            if ((int) ($categoryNumbers[$categoryId]['faqs'] ?? 0) > 0) {
                $url = sprintf(
                    '%scategory/%d/%s.html',
                    $this->configuration->getDefaultUrl(),
                    $nodeId,
                    TitleSlugifier::slug($name),
                );

                $link = new Link($url, $this->configuration);
                $link->setTitle((string) ($node['name'] ?? ''));
                $link->text = (string) ($node['name'] ?? '');
                $link->tooltip = is_null($node['description'] ?? null) ? '' : (string) $node['description'];
                $name = $link->toHtmlAnchor();
            }

            $description = trim((string) ($node['description'] ?? ''));
            $descriptionHtml = '' === $description ? '' : sprintf('<br><small>%s</small>', $description);

            $html .= sprintf(
                '<li data-category-id="%d">%s <span class="badge text-bg-primary">%s</span>%s',
                $nodeId,
                $name,
                $this->plurals()->get(key: 'plmsgEntries', number: $number),
                $descriptionHtml,
            );
            $html .= sprintf('<ul>%s</ul>', $this->buildCategoryList(
                $categoryTree,
                $nodeId,
                $aggregatedNumbers,
                $categoryNumbers,
            ));
            $html .= '</li>';
        }

        return $html;
    }

    /**
     * Returns a list of items with linked translated categories
     *
     * @param array<string, string> $availableCategoryTranslations
     */
    public function buildAvailableCategoryTranslationsList(array $availableCategoryTranslations): string
    {
        $html = '';

        foreach ($availableCategoryTranslations as $language => $category) {
            $url = sprintf('%sshow-categories.html?lang=%s', $this->configuration->getDefaultUrl(), $language);
            $link = new Link($url, $this->configuration);
            $link->setTitle(Strings::htmlentities($category));
            $link->text = Strings::htmlentities($category);
            $name = $link->toHtmlAnchor();
            $html .= sprintf('<li><strong>%s</strong>: %s</li>', LanguageCodes::get($language), $name);
        }

        return $html;
    }

    /**
     * Normalizes the category tree with the number of FAQs per category
     *
     * @param array<int, array<string, mixed>> $categoryTree
     * @param array<int, array<string, mixed>> $categoryNumbers
     * @return array<int, array<string, mixed>>
     */
    public function normalizeCategoryTree(array $categoryTree, array $categoryNumbers): array
    {
        $normalizedCategoryTree = [];

        foreach ($categoryTree as $categoryId => $category) {
            $normalizedCategoryTree[(int) ($category['id'] ?? 0)] = [
                'category_id' => $categoryId,
                'parent_id' => (int) ($category['parent_id'] ?? 0),
                'name' => (string) ($category['name'] ?? ''),
                'description' => $category['description'] ?? null,
                'faqs' => (int) ($categoryNumbers[$categoryId]['faqs'] ?? 0),
            ];
        }

        return $normalizedCategoryTree;
    }

    /**
     * Returns an array with all moderators for the given categories.
     *
     * @param int[] $categories
     * @return string[]
     * @throws Exception
     */
    public function getModerators(array $categories): array
    {
        $recipients = [];

        // Ensure we have a valid Category instance before proceeding
        $categoryInstance = $this->Category;
        if (!$categoryInstance instanceof Category) {
            return $recipients;
        }

        $user = new User($this->configuration);

        // Track already added emails to avoid duplicates
        $seen = [];

        foreach ($categories as $category) {
            $userId = $categoryInstance->getOwner((int) $category);
            $groupId = $categoryInstance->getModeratorGroupId((int) $category);

            $user->getUserById($userId);
            $emailCategoryOwner = $user->getUserData('email');

            if (
                is_string($emailCategoryOwner)
                && $emailCategoryOwner !== ''
                && !array_key_exists($emailCategoryOwner, $seen)
            ) {
                $recipients[] = $emailCategoryOwner;
                $seen[$emailCategoryOwner] = true;
            }

            if ($groupId > 0 && $user->perm instanceof MediumPermission) {
                $moderators = $user->perm->getGroupMembers($groupId);
                foreach ($moderators as $moderator) {
                    $user->getUserById($moderator);
                    $moderatorEmail = $user->getUserData('email');
                    if (!is_string($moderatorEmail) || $moderatorEmail === '') {
                        continue;
                    }

                    if (array_key_exists($moderatorEmail, $seen)) {
                        continue;
                    }

                    $recipients[] = $moderatorEmail;
                    $seen[$moderatorEmail] = true;
                }
            }
        }

        return array_unique($recipients);
    }

    /**
     * Renders the <option> tags for the available translations for a given category.
     */
    public function renderAvailableTranslationsOptions(int $categoryId): string
    {
        $options = '';

        $categoryLanguageService = new CategoryLanguageService();
        $existingTranslations = $categoryLanguageService->getExistingTranslations($this->configuration, $categoryId);

        foreach ($existingTranslations as $code => $displayName) {
            $options .= sprintf('<option value="%s">%s</option>', $code, $displayName);
        }

        return $options;
    }
}
