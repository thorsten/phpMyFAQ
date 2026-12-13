<?php

/**
 * The Enhanced Example plugin uses every extension point of the plugin API once.
 *
 * Every created FAQ writes a note into the plugin's own table; the admin page
 * /admin/plugins/enhanced-example/notes lists the notes, a scheduled task deletes the notes older
 * than the setting "retentionDays", and "php bin/console enhanced-example:notes:count" prints
 * their number. Add
 *
 *     {{ phpMyFAQPlugin('enhanced.greeting', 'John Doe') | raw }}
 *
 * to a Twig template to see the greeting.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2025-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2025-12-28
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin\EnhancedExample;

use phpMyFAQ\Configuration;
use phpMyFAQ\Plugin\AdminNavigationEntry;
use phpMyFAQ\Plugin\EnhancedExample\Command\NotesCountCommand;
use phpMyFAQ\Plugin\EnhancedExample\Controller\NotesController;
use phpMyFAQ\Plugin\EnhancedExample\Migration\CreateNotesTable;
use phpMyFAQ\Plugin\EnhancedExample\Subscriber\FaqCreatedSubscriber;
use phpMyFAQ\Plugin\EnhancedExample\Subscriber\GreetingSubscriber;
use phpMyFAQ\Plugin\EnhancedExample\Task\PruneNotesTask;
use phpMyFAQ\Plugin\Plugin;
use phpMyFAQ\Plugin\PluginPermission;
use phpMyFAQ\Plugin\PluginRegistrar;
use phpMyFAQ\Plugin\PluginServices;
use phpMyFAQ\Plugin\PluginSetting;
use phpMyFAQ\Plugin\PluginSettingType;
use phpMyFAQ\Plugin\RouteContext;

final class EnhancedExamplePlugin implements Plugin
{
    private const string SLUG = 'enhanced-example';

    public function register(PluginRegistrar $registrar): void
    {
        $configuration = Configuration::getConfigurationInstance();
        $noteRepository = new NoteRepository($configuration);
        $manageNotes = new PluginPermission(
            self::SLUG,
            'manage_notes',
            'Right to see the notes of the Enhanced Example plugin',
        );

        // Data: a table, a setting and a right. Uninstalling the plugin removes all three.
        $registrar->addMigration(new CreateNotesTable($configuration));
        $registrar->addSetting(
            new PluginSetting(
                'retentionDays',
                (string) PruneNotesTask::DEFAULT_RETENTION_DAYS,
                'plugin.enhanced-example.retentionDays',
                PluginSettingType::Number,
            ),
        );
        $registrar->addPermission($manageNotes);

        // Code: a service, a controller that needs it, two subscribers, a command and a scheduled task
        $registrar->addService('notes', static fn(): NoteRepository => $noteRepository);
        $registrar->addService(
            NotesController::class,
            static fn(PluginServices $services): NotesController => new NotesController($services->get(
                'plugin.enhanced-example.notes',
            )),
        );
        $registrar->addSubscriber(new GreetingSubscriber());
        $registrar->addSubscriber(new FaqCreatedSubscriber($noteRepository, $registrar->context()->logger()));
        $registrar->addCommand(new NotesCountCommand($noteRepository));
        $registrar->addScheduledTask(new PruneNotesTask($noteRepository, $registrar->context()));

        // Pages: an admin route, its template, a navigation entry, assets and translations
        $registrar->addControllers('Controller', RouteContext::Admin);
        $registrar->addTemplatePath('templates');
        $registrar->addAdminNavigation(new AdminNavigationEntry(
            'plugin.enhanced-example.navigation',
            'plugin.enhanced-example.notes',
            $manageNotes,
        ));
        $registrar->addStylesheet('assets/style.css');
        $registrar->addStylesheet('assets/admin-style.css');
        $registrar->addScript('assets/script.js');
        $registrar->addScript('assets/admin-script.js');
        $registrar->addTranslations('translations');
    }
}
