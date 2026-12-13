<?php

/**
 * Helper class for the administration menu.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @author    Anatoliy Belsky <anatoliy.belsky@mayflower.de>
 * @copyright 2010-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2010-01-19
 */

declare(strict_types=1);

namespace phpMyFAQ\Administration;

use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Enums\ReleaseType;
use phpMyFAQ\Translation;
use phpMyFAQ\User;
use phpMyFAQ\User\CurrentUser;

/**
 * Class Administration
 *
 * @package phpMyFAQ\AdminMenuBuilder
 */
class AdminMenuBuilder
{
    /**
     * Array with permissions.
     */
    private array $permission = [];

    /**
     * Adds a menu entry according to user permissions.
     * ',' stands for 'or', '*' stands for 'and'.
     *
     * @param string $restrictions Restrictions
     * @param string $caption      Caption
     * @param string|null $route   Route will be used if it's not empty
     * @param bool   $checkPerm    Check permission (default: true)
     */
    public function addMenuEntry(
        string $restrictions = '',
        string $caption = '',
        ?string $route = null,
        bool $checkPerm = true,
    ): string {
        $renderedCaption = Translation::get($caption);
        if (!is_string($renderedCaption)) {
            $renderedCaption = 'No string for ' . $caption;
        }

        // The captions of the core are trusted and some languages write them with HTML entities
        // (language_lv.php): only the text of a plugin is escaped.
        if (str_starts_with($caption, 'plugin.')) {
            $renderedCaption = htmlspecialchars($renderedCaption, flags: ENT_QUOTES, encoding: 'UTF-8');
        }

        $output = sprintf(
            '<a class="nav-link" href="./%s">%s</a>%s',
            htmlspecialchars((string) $route, flags: ENT_QUOTES, encoding: 'UTF-8'),
            $renderedCaption,
            "\n",
        );

        if ($checkPerm) {
            return $this->evaluatePermission($restrictions) ? $output : '';
        }

        return $output;
    }

    /**
     * Parse and check a permission string.
     * Permissions are glued with each other as follows
     * - '+' stands for 'or'
     * - '*' stands for 'and'
     * No braces will be parsed, only simple expressions
     *
     * @example right1*right2+right3+right4*right5
     */
    private function evaluatePermission(string $restrictions): bool
    {
        if (str_contains($restrictions, '+')) {
            return array_any(explode('+', $restrictions), $this->evaluatePermission(...));
        }

        if (str_contains($restrictions, '*')) {
            foreach (explode('*', $restrictions) as $restriction) {
                if (($this->permission[$restriction] ?? false) === true) {
                    continue;
                }

                return false;
            }

            return true;
        }

        return $restrictions !== '' && (bool) ($this->permission[$restrictions] ?? false);
    }

    /**
     * Setter for a permission array.
     */
    public function setUser(User $user): void
    {
        // read all rights, set them FALSE
        $allRights = $user->perm->getAllRightsData();
        foreach ($allRights as $right) {
            $this->permission[(string) $right['name']] = false;
        }

        // check user rights, set them TRUE
        $allUserRights = $user->perm->getAllUserRights($user->getUserId());
        foreach ($allRights as $allRight) {
            if (!in_array((int) $allRight['right_id'], $allUserRights, strict: true)) {
                continue;
            }

            $this->permission[(string) $allRight['name']] = true;
        }

        // If a user is super admin, give all rights
        if ($user->isSuperAdmin()) {
            foreach ($allRights as $allRight) {
                $this->permission[(string) $allRight['name']] = true;
            }
        }
    }

    public static function renderMetaRobotsDropdown(string $metaRobots): string
    {
        $output = '';
        $options = [
            'index, follow',
            'index, nofollow',
            'noindex, follow',
            'noindex, nofollow',
        ];

        foreach ($options as $option) {
            $output .= sprintf('<option%s>%s</option>', $option === $metaRobots ? ' selected' : '', $option);
        }

        return $output;
    }

    /**
     * Returns all key sorting possibilities for FAQ records.
     */
    public static function sortingKeyOptions(string $current): string
    {
        $options = ['id', 'thema', 'visits', 'updated', 'author'];
        $output = '';

        foreach ($options as $option) {
            $output .= AdminMenuBuilder::generateOption($current, $option, 'ad_conf_order_' . $option);
        }

        return $output;
    }

    /**
     * Returns all order sorting possibilities for FAQ records.
     */
    public static function sortingOrderOptions(string $current): string
    {
        $options = ['ASC', 'DESC'];
        $output = '';

        foreach ($options as $option) {
            $output .= AdminMenuBuilder::generateOption($current, $option, 'ad_conf_' . strtolower($option));
        }

        return $output;
    }

    public static function sortingPopularFaqsOptions(string $current): string
    {
        $options = ['visits', 'voting'];
        $output = '';

        foreach ($options as $option) {
            $output .= AdminMenuBuilder::generateOption($current, $option, 'records.orderingPopularFaqs.' . $option);
        }

        return $output;
    }

    public static function searchRelevanceOptions(string $current): string
    {
        $output = '';
        $output .= AdminMenuBuilder::generateOption(
            $current,
            'thema,content,keywords',
            'search.relevance.thema-content-keywords',
        );
        $output .= AdminMenuBuilder::generateOption(
            $current,
            'thema,keywords,content',
            'search.relevance.thema-keywords-content',
        );
        $output .= AdminMenuBuilder::generateOption(
            $current,
            'content,thema,keywords',
            'search.relevance.content-thema-keywords',
        );
        $output .= AdminMenuBuilder::generateOption(
            $current,
            'content,keywords,thema',
            'search.relevance.content-keywords-thema',
        );
        $output .= AdminMenuBuilder::generateOption(
            $current,
            'keywords,content,thema',
            'search.relevance.keywords-content-thema',
        );

        return $output
        . AdminMenuBuilder::generateOption(
            $current,
            'keywords,thema,content',
            'search.relevance.keywords-thema-content',
        );
    }

    public static function renderReleaseTypeOptions(string $current): string
    {
        $releaseTypes = [ReleaseType::DEVELOPMENT, ReleaseType::STABLE, ReleaseType::NIGHTLY];
        $output = '';

        foreach ($releaseTypes as $releaseType) {
            $value = $releaseType->value;

            $output .= sprintf(
                '<option value="%s"%s>%s</option>',
                $value,
                $value === $current ? ' selected' : '',
                ucfirst($releaseType->value),
            );
        }

        return $output;
    }

    public static function renderTranslationProviderOptions(string $current): string
    {
        $providers = [
            'none' => 'None',
            'google' => 'Google Cloud Translation',
            'deepl' => 'DeepL',
            'azure' => 'Azure Translator',
            'amazon' => 'Amazon Translate',
            'libretranslate' => 'LibreTranslate',
        ];
        $output = '';

        foreach ($providers as $value => $label) {
            $output .= sprintf(
                '<option value="%s"%s>%s</option>',
                $value,
                $value === $current ? ' selected' : '',
                $label,
            );
        }

        return $output;
    }

    public static function renderMailProviderOptions(string $current): string
    {
        $providers = [
            'none' => 'None',
            'smtp' => 'SMTP',
            'sendgrid' => 'SendGrid',
            'ses' => 'Amazon SES',
            'mailgun' => 'Mailgun',
        ];
        $output = '';

        foreach ($providers as $value => $label) {
            $output .= sprintf(
                '<option value="%s"%s>%s</option>',
                $value,
                $value === $current ? ' selected' : '',
                $label,
            );
        }

        return $output;
    }

    public static function renderCacheAdapterOptions(string $current): string
    {
        $adapters = [
            'filesystem' => 'Filesystem (default)',
            'redis' => 'Redis',
        ];
        $output = '';

        foreach ($adapters as $value => $label) {
            $output .= sprintf(
                '<option value="%s"%s>%s</option>',
                $value,
                $value === $current ? ' selected' : '',
                $label,
            );
        }

        return $output;
    }

    public static function renderLayoutModeOptions(string $current): string
    {
        return self::renderModeOptions($current, 'ad_layout_mode_auto');
    }

    public static function renderForceLayoutModeOptions(string $current): string
    {
        return self::renderModeOptions($current, 'ad_layout_force_mode_none');
    }

    private static function renderModeOptions(string $current, string $autoLabelKey): string
    {
        $modes = [
            'auto' => $autoLabelKey,
            'light' => 'ad_layout_mode_light',
            'dark' => 'ad_layout_mode_dark',
            'high-contrast' => 'ad_layout_mode_highContrast',
        ];
        $output = '';

        foreach ($modes as $value => $labelKey) {
            $label = Translation::get($labelKey);
            $output .= sprintf(
                '<option value="%s"%s>%s</option>',
                $value,
                $value === $current ? ' selected' : '',
                is_string($label) ? $label : '',
            );
        }

        return $output;
    }

    /**
     * Checks if the current user can access the content: super admins and users holding at least
     * one administrative right. The right to read FAQs is granted to every registered user and
     * opens nothing in the administration, so it does not count.
     */
    public function canAccessContent(CurrentUser $currentUser): bool
    {
        if (!$currentUser->isLoggedIn()) {
            return false;
        }

        if ($currentUser->isSuperAdmin()) {
            return true;
        }

        $readOnlyRightId = $currentUser->perm->getRightId(PermissionType::FAQS_VIEW->value);
        $administrativeRights = array_filter(
            $currentUser->perm->getAllUserRights($currentUser->getUserId()),
            static fn(mixed $rightId): bool => (int) $rightId !== $readOnlyRightId,
        );

        return $administrativeRights !== [];
    }

    private static function generateOption(string $current, string $value, string $label): string
    {
        return sprintf(
            '<option value="%s"%s>%s</option>',
            $value,
            $value === $current ? ' selected' : '',
            Translation::getString($label),
        );
    }
}
