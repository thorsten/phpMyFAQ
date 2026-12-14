# 14. Plugins

phpMyFAQ has a plugin system. A plugin can add event subscribers, routes and controllers, services,
database tables, Twig templates, stylesheets and scripts, translations, settings, permissions, admin
navigation entries, console commands and scheduled tasks, without changing a file of phpMyFAQ.

This chapter describes the plugin API v2, introduced with phpMyFAQ 4.3. Plugins written for
phpMyFAQ 4.0 to 4.2 are not loaded any more; section 14.11 shows how to migrate them.

## 14.1 Installing and managing plugins

Managing plugins needs one of four rights. A super admin holds all of them; grant them to other
users and groups like every other right:

| Right                              | Allows                                                         |
| ---------------------------------- | -------------------------------------------------------------- |
| Install and update plugins         | **Install** and **Update**                                     |
| Activate and deactivate plugins    | **Activate** and **Deactivate**                                |
| Uninstall plugins                  | **Uninstall**: deletes the tables, settings and files          |
| Change plugin settings             | the settings page of an active plugin                          |

Any of the four opens the plugin page; it offers only what the user holds the right for. A new
installation gives the rights to the first administrator. The update to 4.3 gives them to the user
with the id 1 if that account is still called `admin`, and to nobody else.

> **Warning:** a plugin is PHP code that runs with every right of phpMyFAQ. A user who may activate
> or install plugins can run the code of every plugin that lies in the plugin directory, and so
> reach every FAQ, every user record and the configuration. Grant these rights only to people you
> would also make a super admin, see [Security model](#148-security-model).

1. Copy the plugin directory into the `plugins` directory of the content directory
   (`content/plugins/` in a default installation), for example `content/plugins/ReadingTime/`.
   The directory name is the plugin name. phpMyFAQ has no upload for plugins.
2. Install and activate it on the page **Configuration → Plugins** of the administration, or on the
   command line in the directory that holds `bin/` and the web root `phpmyfaq/`:

```bash
php bin/console phpmyfaq:plugin:list
php bin/console phpmyfaq:plugin:install ReadingTime
php bin/console phpmyfaq:plugin:activate ReadingTime
```

**Docker images.** In `docker-compose.prod.yml` the plugin directory
`/var/www/html/content/plugins` is the volume `phpmyfaq_plugins`, so a plugin you copy into it
survives the recreation of the container. Copy the plugin directory into the running container and
give it to the user of the web server; uninstalling the plugin on the plugin page deletes the
files, and that needs write access:

```bash
docker cp ./FaqBadges phpmyfaq-apache:/var/www/html/content/plugins/FaqBadges
docker exec phpmyfaq-apache chown -R www-data:www-data /var/www/html/content/plugins/FaqBadges
```

Docker fills the new, empty volume once, with the bundled plugins and the `.htaccess` and
`web.config` files of the image. A newer image does not replace them: the volume keeps the bundled
plugins of the image that created it. To take the bundled plugins of a newer image, copy them into
the volume (`docker volume ls` shows its exact name) and then update every installed one of them
on the plugin page or with `phpmyfaq:plugin:update`:

```bash
docker run --rm --entrypoint sh -v phpmyfaq_phpmyfaq_plugins:/target \
  ghcr.io/thorsten/phpmyfaq:<version> -c 'cp -a /var/www/html/content/plugins/. /target/'
```

Without the volume, for example with a plain `docker run` that does not mount it, a plugin you copy
into the container is lost when the container is recreated. Its row in the database stays, so the
plugin page then lists it as "files missing". Do not bind-mount a host directory over the whole
`content/plugins` directory: unlike a named volume it is not filled from the image, so it hides the
bundled plugins and the `.htaccess` and `web.config` files the image ships there.

### 14.1.1 States

A plugin has one of these states:

| State           | Meaning                                                                                    |
| --------------- | ------------------------------------------------------------------------------------------ |
| available       | The directory exists and has a valid `plugin.json`. Nothing of the plugin has run.         |
| needs migration | The directory has no `plugin.json`. It is a plugin of the API v1, see section 14.11.       |
| invalid         | The `plugin.json` cannot be used, or another directory claims the same slug.               |
| installed       | Tables, settings and permissions exist. The plugin is not loaded.                          |
| active          | The plugin is loaded on every request.                                                     |
| deactivated     | The plugin was active and is not loaded any more. The plugin page shows the reason.        |
| files missing   | The plugin is installed, but its directory is gone. It can only be uninstalled.            |

The plugin page offers the actions that fit the state: **Install** for an available plugin,
**Deactivate** for an active one, **Activate** and **Uninstall** for an installed or deactivated
one, **Uninstall** for one whose files are missing, and **Update** when the files on disk have a
higher version than the installed one. Deactivate an active plugin before you uninstall it there;
the console command `phpmyfaq:plugin:uninstall` deactivates it itself. An active plugin that declares
settings has a link to its settings page.

### 14.1.2 Console commands

| Command                                                | What it does                                                         |
| ------------------------------------------------------ | -------------------------------------------------------------------- |
| `phpmyfaq:plugin:list`                                 | Lists the plugins in `content/plugins` and their state.              |
| `phpmyfaq:plugin:install <Name>`                       | Runs the migrations, adds the permissions and stores the defaults.   |
| `phpmyfaq:plugin:activate <Name>`                      | Activates an installed or deactivated plugin.                        |
| `phpmyfaq:plugin:deactivate <Name>`                    | Deactivates an active plugin. Its data is kept.                      |
| `phpmyfaq:plugin:update <Name>`                        | Updates an installed plugin to the version of its files.             |
| `phpmyfaq:plugin:uninstall <Name> [--force]`           | Removes the plugin, its data and its directory.                      |
| `phpmyfaq:plugin:hash <directory>`                     | Writes the `files` block of `plugin.json`, see section 14.2.         |
| `phpmyfaq:plugin:create <Name> [--dir] [--author]`     | Writes the skeleton of a new plugin, see section 14.9.               |

`phpmyfaq:plugin:hash` and `phpmyfaq:plugin:create` need no database: they work before phpMyFAQ is
installed. The other commands exist once phpMyFAQ is installed.

Every install, activate, deactivate, update and uninstall started in the administration is written to
the admin log with its outcome. On the command line nobody is logged in, so there is no admin log
entry; the command writes the transition and its outcome to the phpMyFAQ log. In both cases a
successful transition is also written to the phpMyFAQ log. A change of plugin settings is not
logged.

### 14.1.3 Updating and uninstalling a plugin

To update a plugin, deactivate it, replace its files with the new version, run
`phpmyfaq:plugin:update`, and activate it again. If you replace the files of an active plugin,
phpMyFAQ notices the changed `plugin.json` or entry file on the next request and deactivates the
plugin; run the update and activate it then. A plugin cannot be downgraded.

**Uninstalling deletes data.** It removes the plugin's tables (through the `down()` of its
migrations), its settings, its permissions together with every grant of them to users and groups,
the records of its migrations, its row in the plugin registry and the plugin directory. Deactivate a
plugin if you only want to switch it off. On the command line, `phpmyfaq:plugin:uninstall` asks for
confirmation; in a script, pass `--force`. If the web server cannot delete the directory, the
uninstallation removes everything else and says so: delete the directory by hand.

A plugin that another installed plugin names in its `requires` cannot be deactivated or
uninstalled. Deactivate and uninstall the other plugin first.

When you update phpMyFAQ, every active plugin that does not support the new version is deactivated
with a reason instead of breaking the installation. Often the first request of the new code
switches it off, before the database update runs; the update itself catches the rest. Either way,
the database update names every plugin deactivated because it does not support the new version: as
a warning on the update page and on the console of `phpmyfaq:update`. Install a compatible version
of the plugin and activate it again.

### 14.1.4 Web server configuration

The files in `content/plugins/` are never served directly. Plugin pages and plugin assets are
delivered by phpMyFAQ below `/plugin/<slug>/`. The configuration files shipped with phpMyFAQ contain
the rules: `.htaccess` for Apache, `web.config` for IIS, `nginx.conf` for nginx, and the Caddyfiles
of the Docker images for FrankenPHP.

The rules below assume that phpMyFAQ is installed at the root of the web server. If it lives below a
path such as `/faq`, put that path in front of every location (`/faq/content/plugins/`,
`/faq/plugin/`).

If you maintain your own nginx configuration, add these blocks to every `server` block of phpMyFAQ.
The regular expression location covers file systems that ignore letter case (macOS, Windows, SMB or
NFS mounts), for the plugin directory and for the other denied directories below `content/`; it has
to be the first regular expression location of the `server` block, above the locations for PHP and
static files:

```nginx
location ~* ^/content/(core|upgrades|plugins|user/attachments)(/|$) {
    deny all;
    return 403;
}

location ^~ /content/plugins/ {
    deny all;
    return 403;
}

location ^~ /plugin/ {
    rewrite ^ /index.php last;
}
```

Without the `/plugin/` block nginx answers requests for plugin stylesheets and scripts from its
location for static files and never reaches phpMyFAQ.

Apache applies the shipped `.htaccess` files only with `AllowOverride All` for the phpMyFAQ
directory. Without it, deny the directory in the server configuration yourself, as the Apache image
does:

```apache
<DirectoryMatch "^/var/www/html/content/plugins/">
    Require all denied
</DirectoryMatch>
```

Replace `/var/www/html` with the directory of your installation. If you maintain your own IIS or
Caddy configuration, deny every request below `/content/plugins/` as the shipped files do. On a file system that ignores letter case, deny every
spelling of the path. The Caddyfiles of the Docker images use:

```caddy
@plugin_files path /content/plugins/*
respond @plugin_files 403
```

### 14.1.5 Long-running processes

A normal PHP request (PHP-FPM, CGI, Apache module) reads the active plugins anew. Two kinds of
process keep state across requests:

- **FrankenPHP worker mode.** The worker reads the active plugins again for every request, so an
  activated or deactivated plugin takes effect with the next request. PHP cannot unload a class: a
  worker that has loaded classes of a plugin refuses to load other files of that plugin. After you
  replaced the files of a plugin, the plugin page refuses the update (and the activation) in such a
  worker with a message that the PHP process has to be restarted, and the requests skip the plugin
  and log the same. Restart the FrankenPHP workers after you replaced the files, then update and
  activate the plugin. `phpmyfaq:plugin:update` and `phpmyfaq:plugin:activate` on the command line
  run in a new process and are not affected, but the workers still need the restart before they
  load the new version.
- **The queue worker** (`php bin/worker.php`) loads the plugins it needs once, processes the jobs
  that are due and exits when no job is left or its `--max-jobs` or `--time-limit` budget is spent.
  Jobs processed in one run use the plugins of the start of that run; the next run reads them anew.

### 14.1.6 Using an active plugin

An installed plugin does nothing. An active plugin runs from the next page view on; there is nothing
else to switch on. The **Help** button of the plugin page shows these steps as well.

Where a plugin shows up depends on the plugin. Its description and the capabilities in the plugin
list give a hint:

| Capability         | What you get                                                                          |
| ------------------ | ------------------------------------------------------------------------------------- |
| `subscribers`      | output at an extension point of a page, or a reaction to an event such as a new FAQ   |
| `settings`         | the button **Settings** in the row of the active plugin                               |
| `routes`           | pages of its own, in the administration or on the public site                         |
| `admin-navigation` | an entry in the navigation of the administration                                      |
| `permissions`      | rights of its own, which you grant to users and groups like every other right         |
| `commands`         | commands for `php bin/console`, named `<plugin-slug>:…`                               |
| `scheduled-tasks`  | tasks the scheduler runs                                                              |

The bundled plugins:

| Plugin            | After the activation                                                                                                                                                              |
| ----------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `ReadingTime`     | Every FAQ page shows the estimated reading time above the answer, for example "~ 3 min". The settings are the words read per minute (200 by default) and the clock icon.            |
| `HelloWorld`      | Nothing, until you place its extension point in a template (see below). It then prints "phpMyFAQ says World".                                                                       |
| `EnhancedExample` | The administration gets the page "Enhanced Example notes" for super admins and users with the right `plugin.enhanced-example.manage_notes`. Every new FAQ stores a note there.     |

**Extension points in the templates.** A plugin prints into a page where the template calls
`phpMyFAQPlugin()`. The default templates contain five such calls, so a plugin like `ReadingTime`
needs no change of a template:

| Template                          | Call                                                                                                                             |
| --------------------------------- | -------------------------------------------------------------------------------------------------------------------------------- |
| `default/index.twig`              | `{{ phpMyFAQPlugin('template.page.header') \| raw }}`, below the main navigation                                                  |
| `default/index.twig`              | `{{ phpMyFAQPlugin('template.page.footer') \| raw }}`, above the footer                                                           |
| `default/faq.twig`                | `{{ phpMyFAQPlugin('template.faq.before_answer', { faqId: id, language: lang, question: question, answer: answer }) \| raw }}`    |
| `default/faq.twig`                | `{{ phpMyFAQPlugin('template.faq.after_answer', { faqId: id, language: lang, question: question, answer: answer }) \| raw }}`     |
| `admin/dashboard.twig`            | `{{ phpMyFAQPlugin('template.admin.dashboard') \| raw }}`, below the page header                                                  |

The two calls in `faq.twig` are two different points, above and below the answer; a point no active
plugin listens to prints nothing. If you use a template set of your own, copy these calls into its
templates: without them a plugin that uses the point is active, but shows nothing.

A plugin can also bring a point of its own. Such a plugin prints only where you add its call to a
template of your template set. For `HelloWorld`:

```twig
{{ phpMyFAQPlugin('hello.world', 'World') | raw }}
```

The documentation of the plugin names the call. Section 14.6 describes the extension points for
plugin authors.

## 14.2 The manifest

Every plugin has a `plugin.json` in its directory. This is the manifest of the bundled plugin
`ReadingTime`:

```json
{
  "name": "ReadingTime",
  "version": "2.0.0",
  "description": "Shows the estimated reading time of an FAQ.",
  "author": "phpMyFAQ Team",
  "phpmyfaq": ">=4.3 <5.0",
  "entry": "phpMyFAQ\\Plugin\\ReadingTime\\ReadingTimePlugin",
  "requires": {},
  "capabilities": ["subscribers", "settings", "translations"],
  "files": {
    "ReadingTimePlugin.php": "sha256:a6baef4d57847c4321155e41eceb61df1d3a2ca063e1817e666efb41fe20c7c7",
    "ReadingTimeSubscriber.php": "sha256:5c37e8d44bf1a4b85f9086b67f2b22be68cdb6601754ae316a6e9c30c92b5935",
    "translations/language_en.php": "sha256:36249aa421484b2fb0f49b1a993d5ef1d148423e1834319000109f31614d9eb7"
  }
}
```

| Key            | Required | Meaning                                                                                                                                                                                                                                       |
| -------------- | -------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `name`         | yes      | 2 to 64 letters and digits, starting with an upper-case letter. Equals the directory name. `Testing`, `Phpmyfaq`, `Help`, `List`, `Completion`, `Core` and `Unknown` are reserved.                                                           |
| `version`      | yes      | Semantic version of the plugin, such as `1.0.0` or `1.0.0-beta.1`, at most 32 characters.                                                                                                                                                     |
| `description`  | no       | Shown on the plugin page.                                                                                                                                                                                                                     |
| `author`       | no       | Shown on the plugin page.                                                                                                                                                                                                                     |
| `phpmyfaq`     | yes      | The phpMyFAQ versions the plugin supports: comparisons separated by spaces, with `>=`, `>`, `<=`, `<`, `=`, `^` or `~`, for example `>=4.3 <5.0`, at most 128 characters. A pre-release of phpMyFAQ counts as its version number: `4.3.0-dev` satisfies `>=4.3`. |
| `entry`        | yes      | Fully qualified name of the entry class, directly in the namespace `phpMyFAQ\Plugin\<name>`. Its namespace is mapped to the plugin directory, so `phpMyFAQ\Plugin\EnhancedExample\Task\PruneNotesTask` is loaded from `Task/PruneNotesTask.php`. |
| `requires`     | no       | Other plugins this plugin needs, as `"Name": "version constraint"`, each constraint at most 128 characters. Install needs them installed, activate needs them active.                                                                      |
| `capabilities` | no       | What the plugin registers, see section 14.3. Each capability once. Without a capability every `add*()` method of the registrar fails.                                                                                                                    |
| `files`        | yes      | The SHA-256 hash of every file of the plugin except `plugin.json`, as `"relative/path": "sha256:<hex>"`. Install refuses an empty block.                                                                                                       |

The plugin name in lower kebab case is the **slug**: `ReadingTime` has the slug `reading-time`.
phpMyFAQ prefixes everything a plugin registers with it. Two plugins with the same slug cannot be
installed side by side. `plugin.<slug>.<version>` must not be longer than 50 characters, so keep the
name short. A `plugin.json` larger than 256 KiB is not read.

Never write the `files` block by hand. After every change to a file of the plugin, run this in the
directory that holds `bin/` and the web root `phpmyfaq/`:

```bash
php bin/console phpmyfaq:plugin:hash phpmyfaq/content/plugins/ReadingTime
```

The command lists every regular file below the plugin directory, hidden files such as `.DS_Store`
included. Check what it lists before you ship the plugin. Install, activate and update refuse a
plugin when a file is not listed, a listed file is missing or has another hash, the directory holds
a symbolic link, or the plugin has more than 5,000 files and directories or more than 64 MiB of
files.

## 14.3 The entry class and the registrar

The entry class implements `phpMyFAQ\Plugin\Plugin`. phpMyFAQ creates it without constructor
arguments. Its only method receives the registrar. This is the entry class of `ReadingTime`:

```php
<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\ReadingTime;

use phpMyFAQ\Plugin\Plugin;
use phpMyFAQ\Plugin\PluginRegistrar;
use phpMyFAQ\Plugin\PluginSetting;
use phpMyFAQ\Plugin\PluginSettingType;

final class ReadingTimePlugin implements Plugin
{
    public function register(PluginRegistrar $registrar): void
    {
        $registrar->addTranslations('translations');
        $registrar->addSetting(new PluginSetting(
            'wordsPerMinute',
            (string) ReadingTimeSubscriber::DEFAULT_WORDS_PER_MINUTE,
            'plugin.reading-time.wordsPerMinute',
            PluginSettingType::Number,
        ));
        $registrar->addSetting(new PluginSetting(
            'showIcon',
            'true',
            'plugin.reading-time.showIcon',
            PluginSettingType::Toggle,
        ));
        $registrar->addSubscriber(new ReadingTimeSubscriber($registrar->context()));
    }
}
```

The registrar is the only way a plugin extends phpMyFAQ. Every `add*()` method needs its capability
in `plugin.json`; without it the call throws `UndeclaredCapability`. After `register()` returned,
phpMyFAQ calls `registrations()` and the registrar accepts no further calls.

Every `add*()` method throws a `PluginException` when it refuses a registration: a missing
capability, a name outside the plugin's prefix, a permission or label of another plugin, a
duplicate, or a path outside the plugin directory. The constructors of `PluginSetting` and
`PluginPermission` throw an `InvalidArgumentException` for an invalid key. Unless the plugin catches
the exception, `register()` fails and nothing of the plugin is wired: a request skips the plugin and
counts a load failure (after three failures in a row the plugin is deactivated: three failed
requests, which one page view that sends several requests can produce within a second), and
install, activate and update are refused. Some rules can only be checked when a registration is used; such a
registration is skipped and written to the log, and the rest of the plugin works (section 14.4.1).

| Method                                     | Capability         | What it does                                                                                                                                                                                                   |
| ------------------------------------------ | ------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `addSubscriber($subscriber)`               | `subscribers`      | Adds a subscriber. A `TemplateExtensionSubscriber` receives template extension points (section 14.6); every other `EventSubscriberInterface` receives domain events (section 14.5).                          |
| `addControllers($directory, $context)`     | `routes`           | Loads the `#[Route]` controllers of a directory into the `RouteContext` `PublicPages`, `Admin`, `Api` or `AdminApi`, see section 14.3.2.                                                                     |
| `addService($id, $factory)`                | `services`         | Registers a service as `plugin.<slug>.<id>`, see section 14.3.1.                                                                                                                                             |
| `addMigration($migration)`                 | `migrations`       | Runs a `MigrationInterface` on install and update, and its `down()` on uninstall, see section 14.3.3.                                                                                                        |
| `addTemplatePath($directory)`              | `templates`        | Makes the directory available to Twig as `@plugin_<slug>/…`.                                                                                                                                                 |
| `addStylesheet($path)`, `addScript($path)` | `assets`           | Adds a `.css` or `.js` file of the plugin to the public pages and the administration, see section 14.3.4.                                                                                                    |
| `addTranslations($directory)`              | `translations`     | Loads `language_<code>.php` files; read a key as `plugin.<slug>.<key>`, see section 14.7.                                                                                                                    |
| `addSetting($setting)`                     | `settings`         | Declares a setting, stored as `plugin.<slug>.<key>` and editable on the plugin's settings page, see section 14.7.                                                                                            |
| `addPermission($permission)`               | `permissions`      | Adds the right `plugin.<slug>.<key>`, see section 14.7.                                                                                                                                                       |
| `addAdminNavigation($entry)`               | `admin-navigation` | Adds an entry to the "Plugins" section of the admin navigation, see section 14.3.5.                                                                                                                          |
| `addCommand($command)`                     | `commands`         | Adds a Symfony console command whose name starts with `<slug>:`, see section 14.3.6.                                                                                                                         |
| `addScheduledTask($task)`                  | `scheduled-tasks`  | Adds a `ScheduledTaskInterface` to the scheduler, see section 14.12.                                                                                                                                         |

All paths are relative to the plugin directory and must stay inside it. `context()` returns the
`PluginContext` of the plugin with `setting($key)`, `saveSetting($key, $value)`, `logger()` and
`directory()`; it can be used during `register()`.

Not possible in this version: overriding a core template, replacing a core service, registering a
queue job handler, and building TypeScript or SCSS of a plugin with the phpMyFAQ build. A plugin
ships built assets.

### 14.3.1 Services

A service factory runs when the service is asked for, at most once per request. It receives
`PluginServices`, which hands out the services of this plugin by their full id and the services of
phpMyFAQ by theirs; the services of other plugins are refused. A service registered under the class
name of a controller of the plugin gives that controller its constructor arguments. A controller
without constructor arguments needs no service. From `EnhancedExample`:

```php
$registrar->addService('notes', static fn(): NoteRepository => $noteRepository);
$registrar->addService(
    NotesController::class,
    static fn(PluginServices $services): NotesController => new NotesController($services->get(
        'plugin.enhanced-example.notes',
    )),
);
```

A service id has up to 128 letters, digits, `_`, `.`, `-` and `\`, and starts with a letter or `_`.

### 14.3.2 Routes and controllers

`addControllers()` reads the `#[Route]` attributes of the controller classes in a directory. A
directory belongs to one routing context. A route that breaks one of these rules is not added, and
the reason is written to the log with the plugin, the route and the controller method:

- The route name starts with `plugin.<slug>.` and has only letters, digits, `.`, `_` and `-`.
- The path is `/plugin/<slug>` or starts with `/plugin/<slug>/` for the contexts `PublicPages` and
  `Api`, and `/plugins/<slug>` or `/plugins/<slug>/` for `Admin` and `AdminApi`. The path is relative
  to the entry point of the context, so the admin route `/plugins/enhanced-example/notes` is the URL
  `admin/plugins/enhanced-example/notes`. A public path below `/plugin/<slug>/assets` is reserved for
  the assets of the plugin.
- A route name that is taken already is refused, so a plugin never replaces a core route or the
  route of another plugin.
- The route sets no host, schemes or condition, no default that starts with `_`, and no path
  placeholder that starts with `_`.
- Every route declares exactly one access attribute, as in the core: `#[PublicAccess]`,
  `#[Authenticated]`, `#[IsGranted(...)]`, `#[IsGrantedAny(...)]` or `#[SuperAdmin]`.
  `#[PublicAccess]` is not allowed in the admin contexts, `#[SuperAdmin]` only there. A route may
  require core rights and the rights its own plugin registered with `addPermission()`. Use the
  plugin's own right with `#[IsGranted(new PluginPermission('<slug>', '<key>'))]`.
- A form handler is a POST route and verifies a CSRF token, as in the core.

The admin route of `EnhancedExample`:

```php
#[Route(path: '/plugins/enhanced-example/notes', name: 'plugin.enhanced-example.notes', methods: ['GET'])]
#[IsGranted(new PluginPermission('enhanced-example', 'manage_notes'))]
public function index(Request $request): Response
{
    $page = [...$this->getHeader($request), ...$this->getFooter()];

    try {
        $notes = $this->noteRepository->latest(self::NOTES_SHOWN);
        $total = $this->noteRepository->count();
    } catch (Throwable $throwable) {
        // The log gets the details; the page only says that the notes are unavailable
        $this->configuration->getLogger()->error('Enhanced Example: the notes page could not read the notes.', [
            'exception' => $throwable,
        ]);

        return $this->render(
            '@plugin_enhanced-example/notes.twig',
            [...$page, 'notesUnavailable' => true],
            new Response(status: Response::HTTP_INTERNAL_SERVER_ERROR),
        );
    }

    return $this->render('@plugin_enhanced-example/notes.twig', [
        ...$page,
        'notesUnavailable' => false,
        'notes' => $notes,
        'total' => $total,
    ]);
}
```

### 14.3.3 Database tables

A migration of a plugin implements `phpMyFAQ\Setup\Migration\MigrationInterface`, usually by
extending `AbstractMigration`, like the core migrations. phpMyFAQ records it as
`plugin.<slug>.<version>`, so that key must not be longer than 50 characters. Install and update run
the migrations that are not recorded yet; uninstall runs their `down()` in reverse order.

phpMyFAQ has no database transactions before version 5.0. Guard every step so that it can run
again: check whether a table or column exists before you create it, as `CreateNotesTable` of
`EnhancedExample` does. Choose table names that cannot collide with the core; `EnhancedExample` uses
`faqplugin_enhanced_example_notes`. Tables of plugins are not part of a phpMyFAQ backup.

### 14.3.4 Templates, stylesheets and scripts

`addTemplatePath('templates')` makes `templates/notes.twig` available as
`@plugin_<slug>/notes.twig`. A plugin template can only be reached through this namespace and is
only rendered when it is listed in `files` with its current hash.

`addStylesheet()` and `addScript()` add a file to every public page and every page of the
administration; scope rules for one of them with suitable selectors. Scripts are loaded as classic
scripts at the end of the page. phpMyFAQ delivers the files of an active plugin at
`plugin/<slug>/assets/<path>`, where `<path>` is the path inside the plugin directory:
`addStylesheet('assets/style.css')` of `EnhancedExample` becomes
`plugin/enhanced-example/assets/assets/style.css`.

The asset route serves every file of an active plugin that is listed in `files` with its current
hash and has one of these extensions: `.css`, `.js`, `.mjs`, `.map`, `.png`, `.jpg`, `.jpeg`,
`.gif`, `.webp`, `.svg`, `.ico`, `.woff`, `.woff2` and `.ttf`. A file larger than 8 MiB is not
served. Do not put anything into such a file that must stay private.

The Content-Security-Policy of phpMyFAQ allows no `'unsafe-inline'` and no `'unsafe-eval'` for
scripts. Put your code into a script file, never into an inline `<script>` or an `onclick`
attribute of a plugin template. An inline `<script>` in a plugin template needs
`nonce="{{ cspNonce() }}"`; bind event handlers with `addEventListener()`.

### 14.3.5 Admin navigation

```php
$registrar->addAdminNavigation(new AdminNavigationEntry(
    'plugin.enhanced-example.navigation',
    'plugin.enhanced-example.notes',
    $manageNotes,
));
```

An `AdminNavigationEntry` has a translation key as its label, the name of a route and a
`PluginPermission`. The entry appears in the section "Plugins" of the admin navigation for users who
may open the route. `addAdminNavigation()` throws when the label key or the route name does not
start with `plugin.<slug>.` or the permission belongs to another plugin. When the navigation is
built, phpMyFAQ hides the entry unless the label has a translation, the permission was registered
with `addPermission()`, and the route is an `Admin` route of the plugin without path placeholders
that requires that permission. An entry for a `#[SuperAdmin]` route is never shown, because no right
expresses it. A hidden entry is written to the log.

### 14.3.6 Console commands

`addCommand()` takes a Symfony console command. Its name and aliases start with `<slug>:`, for
example `enhanced-example:notes:count`. `addCommand()` throws for a name or alias outside that
prefix, a name that cannot be read and a name registered twice. A command never replaces a command
that exists already: such a command is skipped when the console starts, with a warning.

The console does not load the active plugins to start a core command; a core command that dispatches
a domain event loads them for that event (section 14.5). The console loads them for `list`, `help`
and shell completion, and for a command name that is not a core command; then the commands of the
plugins are added. A plugin that cannot be loaded does not stop the core commands; the problem is
printed as a warning. An exception in a plugin command ends that command with an error, as in every
Symfony console application.

## 14.4 Lifecycle

A plugin that has to do something when its state changes implements
`phpMyFAQ\Plugin\PluginLifecycle` in its entry class:

| Hook                             | Called                                                                                      | Typical use                                 |
| -------------------------------- | ------------------------------------------------------------------------------------------- | ------------------------------------------- |
| `install($context)`              | after the migrations ran, the permissions exist and the default settings are stored         | create files or seed data                   |
| `activate($context)`             | before the plugin becomes active                                                            | warm a cache                                |
| `deactivate($context)`           | after the plugin became inactive; also on uninstall of an active plugin                     | stop external registrations                 |
| `update($context, $fromVersion)` | after the new migrations ran, the permissions exist and new default settings are stored     | convert data                                |
| `uninstall($context)`            | before tables, settings and permissions are removed                                         | delete files outside the plugin directory   |

You do not remove tables, settings or permissions yourself: phpMyFAQ knows them from the registrar
and removes them on uninstall, together with the plugin directory (section 14.1.3).

Before any code of the plugin runs, install, activate and update check the files against the
manifest, the supported phpMyFAQ versions and the required plugins. Deactivate and uninstall run the
plugin's code only when its files are still the installed ones. A hook that throws is written to the
log and the operation is refused at that step; the plugin page and the console show the reason.

phpMyFAQ has no database transactions before version 5.0. A step that fails stops the operation and
is reported; nothing is rolled back. The steps are ordered so that a plugin becomes installed or
active only after every step succeeded, and is switched off before its code runs on the way down.
Repeat a refused operation after you fixed the cause. A hook can therefore run more than once: write
hooks and migrations so that they can run again.

### 14.4.1 When a plugin fails

Plugin code runs with its output discarded. What a plugin throws, an `Error` such as a `TypeError`
included, is written to the phpMyFAQ log with the name of the plugin, and the request goes on. An
exception in a controller of the plugin is the exception of that request: phpMyFAQ answers with its
normal error response, as for a core controller.

| Where it fails                               | What happens                                                                                                                                       |
| -------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------- |
| loading or `register()`, a refused `add*()`  | The plugin is skipped in this request. A plugin that fails to load three times in a row is deactivated with the reason. These are three failed requests: one page view that sends several requests can produce them within a second. |
| changed `plugin.json` or entry file          | The plugin is deactivated at the next request.                                                                                                     |
| unsupported phpMyFAQ version                 | The plugin is deactivated at the next request.                                                                                                     |
| required plugin not loaded                   | The plugin is skipped in this request.                                                                                                             |
| a subscriber that cannot be added            | The subscriber is skipped; the other subscribers and plugins are wired.                                                                            |
| a domain event listener                      | The other listeners still run. An asynchronous listener fails its job, and the queue retries it.                                                   |
| a template extension listener                | The listener renders nothing; the other listeners still render.                                                                                    |
| a route, a navigation entry, a command, a scheduled task that breaks a rule checked on use | It is skipped; the reason is written to the log. Routes are checked when they are loaded, navigation entries when the menu is built, command names when the console starts, task names and intervals when the scheduler reads the tasks. |
| a scheduled task while it runs               | The run is recorded as failed; the other tasks still run.                                                                                          |
| a lifecycle hook                             | The operation is refused at the step "Hook".                                                                                                       |

PHP cannot catch every error. `exit()`, an exhausted memory limit or a fatal compile error in a
plugin still stops the request. When a plugin breaks every page, deactivate it on the command line:

```bash
php bin/console phpmyfaq:plugin:deactivate ReadingTime
```

The `phpmyfaq:plugin:*` commands do not load the active plugins. `phpmyfaq:plugin:deactivate`
stores the new state before it runs the plugin's `deactivate()` hook, so the plugin is switched off
even when its own code stops the command. Do not run `php bin/console list` for this: it loads the
active plugins.

Without a shell, rename or delete the directory of the plugin below `content/plugins/`, for example
over FTP. From the next request on the plugin is skipped, because its `plugin.json` cannot be read,
and after three failed requests in a row it is deactivated. Then restore the directory and activate
the plugin again, or remove it on the plugin page; without its files the plugin's tables stay in
the database.

## 14.5 Domain events

phpMyFAQ dispatches a domain event after the last write of an operation succeeded, for example
`faq.created` or `user.logged_in`. [The event catalogue](events.md) lists every event with its
payload and explains the delivery and naming rules. A subscriber that does not implement
`TemplateExtensionSubscriber` receives domain events. This subscriber of `EnhancedExample` writes a
note for every new FAQ (shortened):

```php
<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\EnhancedExample\Subscriber;

use phpMyFAQ\Event\DomainEvent;
use phpMyFAQ\Event\Faq\FaqCreated;
use phpMyFAQ\Plugin\EnhancedExample\NoteRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final readonly class FaqCreatedSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private NoteRepository $noteRepository,
        private LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [FaqCreated::NAME => 'onFaqCreated'];
    }

    public function onFaqCreated(DomainEvent $event): void
    {
        if (!$this->noteRepository->add($event->name(), $event->occurredAt()->getTimestamp())) {
            $this->logger->warning('Enhanced Example could not store a note.');
        }
    }
}
```

- A domain event is a notification. A listener cannot stop it, cannot change the write and cannot
  roll it back.
- A listener can be called more than once for one logical operation, for example when a form saves
  a user profile twice or a queued job is retried. Make it idempotent.
- An exception in a listener is written to the log with the event name and the plugin slug and does
  not reach the user.
- A subscriber runs in the request by default. Implement the marker interface
  `phpMyFAQ\Event\AsynchronousSubscriber` to let the background job runner call it instead; the event
  is then rebuilt from its `toArray()` payload. Use this for anything slow, such as an HTTP call.
- Events dispatched while the plugins are loading, for example from `register()`, reach the core
  subscribers only.
- A domain event subscriber must not listen to a template extension point: phpMyFAQ refuses it.

## 14.6 Template extension points

A template extension point lets a plugin render HTML into a page. phpMyFAQ triggers these points in
its own templates:

| Name                         | Where                                    | Data                                                                                            |
| ---------------------------- | ---------------------------------------- | ----------------------------------------------------------------------------------------------- |
| `template.page.header`       | public pages, below the main navigation  | `null`                                                                                          |
| `template.page.footer`       | public pages, above the footer           | `null`                                                                                          |
| `template.faq.before_answer` | FAQ page, above the answer               | array with `faqId` (int), `language`, `question` and `answer` (strings; the answer is HTML)     |
| `template.faq.after_answer`  | FAQ page, below the answer               | the same array                                                                                  |
| `template.admin.dashboard`   | admin dashboard, below the page header   | `null`                                                                                          |

The names are the cases of the enum `phpMyFAQ\Plugin\TemplateExtensionPoint`. The subscriber
implements `phpMyFAQ\Plugin\TemplateExtensionSubscriber`, receives a `PluginEvent`, reads the data
with `getData()` and adds HTML with `setOutput()`. This is the subscriber of `ReadingTime`
(shortened); it renders a number it computed and no text of the FAQ:

```php
final readonly class ReadingTimeSubscriber implements TemplateExtensionSubscriber
{
    public static function getSubscribedEvents(): array
    {
        return [TemplateExtensionPoint::FaqBeforeAnswer->value => 'addReadingTime'];
    }

    public function addReadingTime(PluginEvent $event): void
    {
        $data = $event->getData();
        $answer = is_array($data) ? $data['answer'] ?? null : null;
        if (!is_string($answer)) {
            return;
        }

        $icon = $this->showsIcon() ? '<i class="bi bi-clock"></i> ' : '';
        $event->setOutput(sprintf('%s ~ %d min', $icon, $this->minutesFor($answer)));
    }
}
```

A plugin can also listen to a point of its own, as the bundled plugins `HelloWorld` (`hello.world`)
and `EnhancedExample` (`enhanced.greeting`) do. The site owner adds the call to a template of the
theme:

```twig
{{ phpMyFAQPlugin('hello.world', 'World') | raw }}
```

`phpMyFAQPlugin()` renders a core point or a point an active plugin listens to; any other name
renders nothing. Rules for the names:

- A name that starts with `template.` and is not a case of `TemplateExtensionPoint` is refused: the
  prefix is reserved for phpMyFAQ.
- A subscriber that is not a `TemplateExtensionSubscriber` and listens to a core point is refused.
- A class is a template extension subscriber or a domain event subscriber, never both: every listener
  of a `TemplateExtensionSubscriber` receives template extension points only. A point of your own
  named like a domain event, for example `faq.created`, is accepted but never receives that domain
  event.
- A subscriber that is refused is not added, and the reason is written to the log.

The output of a listener is printed unescaped. Escape everything you did not write yourself, as
`HelloWorld` does:

```php
public function onContentLoaded(PluginEvent $event): void
{
    $data = $event->getData();
    if (!is_scalar($data)) {
        return;
    }

    // The output of a listener is printed raw: escape what the plugin did not create itself
    $name = htmlspecialchars((string) $data, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $event->setOutput('phpMyFAQ says ' . $name . '<br>');
}
```

## 14.7 Settings, permissions and translations

**Settings.** `new PluginSetting('retentionDays', '30', 'plugin.enhanced-example.retentionDays',
PluginSettingType::Number)` declares the setting `plugin.enhanced-example.retentionDays` with a
default and the translation key of its label. A key starts with a letter and has up to 64 letters,
digits, `.`, `_` and `-`. The types are `Text`, `Number` and `Toggle` (`true` or `false`).

- The default is stored when the plugin is installed, or when an update adds the setting.
- A user with the right "Change plugin settings" changes the value on the settings page of the
  plugin, linked on the plugin page.
  The page checks each value against its type.
- Read the value with `$registrar->context()->setting('retentionDays')` and write it with
  `saveSetting()`. Fall back to your default when the value is `null` or invalid.
- The general configuration page and its API neither show nor change keys below `plugin.`. The
  migration recorder's `updateConfig()` ignores them too.
- There is no type for secrets. Settings are stored in plain text in the table `faqconfig` and are
  part of every backup.

**Permissions.** `new PluginPermission('enhanced-example', 'manage_notes', 'Right to see the notes of
the Enhanced Example plugin')` declares the right `plugin.enhanced-example.manage_notes`. The first
argument is the slug of the plugin itself. A key starts with a lower-case letter and has only
lower-case letters, digits and `_`. The right name must not be longer than 50 characters. A super
admin grants the right to users and groups like every other right.

**Translations.** Put `language_en.php`, `language_de.php` and so on into a directory and register
it with `addTranslations()`:

```php
<?php

$PMF_LANG['greeting'] = 'Hello';
```

Read the text with `Translation::get('plugin.enhanced-example.greeting')` in PHP and
`{{ 'plugin.enhanced-example.greeting' | translate }}` in Twig: the key is `plugin.<slug>.<key>`.
English is the fallback for a language the plugin does not ship. A plugin cannot change a
translation of phpMyFAQ.

## 14.8 Security model

A plugin is trusted code. It runs with all rights of phpMyFAQ: it can read and change every table,
every file the web server may access and every setting. The checks of phpMyFAQ protect against
tampering with a plugin after its installation, not against a malicious plugin.

- **Four rights, as powerful as a super admin.** The plugin page needs one of the rights
  `plugin_install`, `plugin_activate`, `plugin_uninstall` and `plugin_settings`; each transition
  and the settings need their own right (section 14.1). No right is implied by another. Whoever
  may activate or install a plugin decides which PHP code of the plugin directory runs, so these
  rights are as powerful as the super admin flag: a holder cannot bring code onto the server, but
  can start every plugin that someone with access to the server copied there. The update gives
  the rights only to the user with the id 1 named `admin`. Nobody can grant a right they do not
  hold themselves. On the command line, whoever may run `bin/console` may manage plugins. Every
  transition is logged with the user who started it (section 14.1.2); a change of settings is
  not.
- **Installation is a manual copy.** A plugin directory is copied into `content/plugins/` by someone
  with access to the server, then installed. From then on phpMyFAQ includes no PHP file of the
  plugin, renders no template of it and serves no asset of it unless the file is listed in `files`
  with a matching hash. Install, activate and update also refuse a file that is not listed and a
  symbolic link anywhere in the plugin directory.
- **No code from inactive plugins.** phpMyFAQ includes PHP files only of plugins that are active, and
  of the one plugin an install, activate, deactivate, update or uninstall is working on. The plugin
  page and `phpmyfaq:plugin:list` read `plugin.json` as data.
- **No direct web access.** The shipped web server configurations deny every request below
  `content/plugins/` (section 14.1.4). Plugin assets are delivered only by phpMyFAQ, at
  `/plugin/<slug>/assets/<path>`, for an active plugin, for listed files with an allowed extension
  (section 14.3.4), with a fixed content type and within the size limit of that section.
- **Changed files.** phpMyFAQ hashes each PHP file of a plugin right before it includes it and does
  not include a file whose hash differs from the listed one. A plugin whose `plugin.json` or entry
  file changed while it is active is deactivated on the next request.
- **Limit of the checksums.** The hashes detect a change after the plugin was packaged. They do not
  protect against a malicious author: install only plugins from a source you trust, and read the
  code.
- **The window between hash and include.** PHP cannot include exactly the bytes that were hashed. An
  attacker who can already write below `content/plugins/` and replaces a file between the check and
  the include gets their code run; OPcache can keep such code. Templates and assets are not affected:
  phpMyFAQ compiles or sends the bytes it hashed. Make the plugin files writable only for the user
  who deploys them, never for other system users. After an installation, update, activation or
  uninstallation phpMyFAQ invalidates the cached opcodes of the plugin's listed PHP files, as far
  as `opcache.restrict_api` allows it, but only in the OPcache of the process that ran the
  transition. If you run OPcache with `opcache.validate_timestamps=0`, reset OPcache yourself when
  you replace plugin files outside these transitions, when the console ran the transition (the
  command line has its own OPcache), and when other worker processes do not share that OPcache.
- **Twig is not sandboxed.** A plugin template runs with the rights of the application, like the
  PHP code of the plugin.
- **Escaping.** The output of a template extension listener is printed unescaped (section 14.6).
  A plugin has to escape every value it did not write itself.

## 14.9 Creating a plugin

```bash
php bin/console phpmyfaq:plugin:create FaqBadges --author "Jane Doe"
```

writes `phpmyfaq/content/plugins/FaqBadges/` with a manifest, the entry class, a subscriber for the
plugin's own template point `faq-badges.example`, an English translation file and a test. `--dir`
writes the plugin into another existing directory. The `files` block of the new manifest is complete. After
every change to a file, write it again:

```bash
php bin/console phpmyfaq:plugin:hash phpmyfaq/content/plugins/FaqBadges
php bin/console phpmyfaq:plugin:install FaqBadges
php bin/console phpmyfaq:plugin:activate FaqBadges
```

The bundled plugins are examples to read:

| Plugin            | Shows                                                                                                                                                                                       |
| ----------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `HelloWorld`      | the smallest plugin: one template extension point of its own                                                                                                                                |
| `ReadingTime`     | a template extension point of phpMyFAQ, settings and translations                                                                                                                           |
| `EnhancedExample` | every capability: an admin route with its own permission and navigation entry, a table, services, a setting, a domain event subscriber, a console command, a scheduled task, a template, assets and translations |

## 14.10 Testing a plugin

phpMyFAQ ships test utilities in `phpMyFAQ\Plugin\Testing`:

- `PluginTestCase` reads your manifest, runs `register()` and gives you `registrations()`,
  `triggerTemplatePoint($name, $data)` (to the template extension subscribers) and
  `deliver($domainEvent)` (to the other subscribers). It refuses a subscriber with the same message
  as production. Save settings with `$this->context()->saveSetting()` before the first of these
  calls.
- `InMemoryPluginContext` is a `PluginContext` without a database.
- `RecordingEventDispatcher` collects domain events instead of delivering them. Install it with
  `$configuration->setDomainEventDispatcher($dispatcher)` and assert with `assertDispatched()`,
  `assertNotDispatched()` and `assertNothingDispatched()`.

This is the test the generator writes for `FaqBadges`, shortened to two of its four tests:

```php
<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\FaqBadges\Tests;

use phpMyFAQ\Plugin\Testing\PluginTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
final class FaqBadgesPluginTest extends PluginTestCase
{
    protected function manifestFile(): string
    {
        return dirname(__DIR__) . '/plugin.json';
    }

    public function testItRegistersItsSubscriber(): void
    {
        $this->assertCount(1, $this->registrations()->subscribers);
    }

    public function testMarkupInTheDataIsEscaped(): void
    {
        $this->assertSame(
            'plugin.faq-badges.greeting, &lt;b&gt;&quot;x&quot;&lt;/b&gt;!',
            $this->triggerTemplatePoint('faq-badges.example', '<b>"x"</b>'),
        );
    }
}
```

`tests/phpMyFAQ/Plugin/ReadingTimePluginTest.php` shows a test with settings. Run the tests of a
plugin from a development checkout of phpMyFAQ (`composer install` provides PHPUnit):

```bash
php phpmyfaq/src/libs/bin/phpunit --no-configuration --no-coverage --bootstrap tests/bootstrap.php phpmyfaq/content/plugins/FaqBadges/tests
```

A test differs from production in these points:

- Plugin classes are loaded without the integrity check, so you do not have to update the `files`
  block before every test run. Install and activate still check every file.
- An exception of a listener fails the test; production writes it to the log.
- Listeners of an `AsynchronousSubscriber` run at once; production queues them.
- The output of a listener is not discarded.
- No translations are loaded: a translation key renders as the key itself.

A test file in the plugin directory is a file of the plugin: it is listed in `files` like every
other file.

## 14.11 Migrating a plugin from API v1

A plugin of the API v1 is a class that implements `phpMyFAQ\Plugin\PluginInterface`. phpMyFAQ 4.3
does not load it; the plugin page lists it as "needs migration".

1. Add a `plugin.json` (section 14.2). Take `name`, `description` and `author` from the getters of
   the class. `getDependencies()` returned a list of plugin names; `requires` maps each name to a
   version constraint, for example `{"HelloWorld": ">=2.0"}`. `getVersion()` returned the plugin
   API version; `version` is the version of your plugin.
2. Replace `implements PluginInterface` with `implements Plugin` and move everything into
   `register()`, as the table below shows.
3. Run `php bin/console phpmyfaq:plugin:hash phpmyfaq/content/plugins/<Name>`.
4. Install and activate the plugin. Values of a v1 configuration class were never stored, so there
   is no data to convert.

A file of the v1 plugin that the new version no longer lists in `plugin.json` has to be removed
before the plugin can be installed: the integrity check refuses every file it does not list. The
update to 4.3 removes the one such file of the bundled `ReadingTime`,
`ReadingTimePluginConfiguration.php`, when it is unchanged; an edited copy stays and the update logs
a warning that names it.

What becomes of each part of a v1 plugin:

| v1                                                              | v2                                                                                                                                                                                                                                           |
| --------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `getName()`, `getVersion()`, `getDescription()`, `getAuthor()`  | keys of `plugin.json`                                                                                                                                                                                                                        |
| `getDependencies()`                                             | `requires` in `plugin.json`, with a version constraint per plugin                                                                                                                                                                            |
| `registerEvents($dispatcher)` with `addListener()`              | `addSubscriber()` with a `TemplateExtensionSubscriber`, capability `subscribers`. If the plugin rendered above or below the answer of an FAQ, listen to `template.faq.before_answer` or `template.faq.after_answer` (section 14.6) and drop the Twig call. To react to something that happened, subscribe to a domain event (section 14.5). |
| `getStylesheets()`, `getScripts()`                              | `addStylesheet()`, `addScript()`, capability `assets`                                                                                                                                                                                       |
| `getTranslationsPath()`                                         | `addTranslations()`, capability `translations`. The middle part of a key changes from the plugin name to the slug: `plugin.<slug>.<key>`, for example `plugin.enhanced-example.greeting` for the plugin `EnhancedExample`.                    |
| `getConfig()` with a `PluginConfigurationInterface` class       | one `addSetting()` per property, capability `settings`; read with `$registrar->context()->setting()`                                                                                                                                         |
| a listener for the event `scheduler.register_tasks`             | `addScheduledTask()`, capability `scheduled-tasks`. The event and the class `RegisterTasksEvent` no longer exist.                                                                                                                            |
| `require_once` of the plugin's own files                        | remove it: the namespace of `entry` is autoloaded                                                                                                                                                                                            |

Before, the `HelloWorld` plugin of phpMyFAQ 4.2:

```php
<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\HelloWorld;

use phpMyFAQ\Plugin\PluginEvent;
use phpMyFAQ\Plugin\PluginInterface;
use phpMyFAQ\Plugin\PluginConfigurationInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

class HelloWorldPlugin implements PluginInterface
{
    public function getName(): string
    {
        return 'HelloWorld';
    }

    public function getVersion(): string
    {
        return '0.2.0';
    }

    public function getDescription(): string
    {
        return 'A simple Hello World plugin';
    }

    public function getAuthor(): string
    {
        return 'phpMyFAQ Team';
    }

    public function getDependencies(): array
    {
        return [];
    }

    public function getConfig(): ?PluginConfigurationInterface
    {
        return null;
    }

    public function getStylesheets(): array
    {
        return [];
    }

    public function getTranslationsPath(): ?string
    {
        return null;
    }

    public function getScripts(): array
    {
        return [];
    }

    public function registerEvents(EventDispatcherInterface $eventDispatcher): void
    {
        $eventDispatcher->addListener('hello.world', [$this, 'onContentLoaded']);
    }

    public function onContentLoaded(PluginEvent $event): void
    {
        $content = $event->getData();
        $output = 'phpMyFAQ says ' . $content . '<br>';
        $event->setOutput($output);
    }
}
```

After, `plugin.json`:

```json
{
  "name": "HelloWorld",
  "version": "2.0.0",
  "description": "A simple Hello World plugin",
  "author": "phpMyFAQ Team",
  "phpmyfaq": ">=4.3 <5.0",
  "entry": "phpMyFAQ\\Plugin\\HelloWorld\\HelloWorldPlugin",
  "requires": {},
  "capabilities": ["subscribers"],
  "files": {
    "HelloWorldPlugin.php": "sha256:6a3b35d7f83717536368c77f362ee8323e97f5e4c2b5204d6c5630b1b8fea93f"
  }
}
```

and `HelloWorldPlugin.php`, which now escapes the data it renders:

```php
<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\HelloWorld;

use phpMyFAQ\Plugin\Plugin;
use phpMyFAQ\Plugin\PluginEvent;
use phpMyFAQ\Plugin\PluginRegistrar;
use phpMyFAQ\Plugin\TemplateExtensionSubscriber;

final class HelloWorldPlugin implements Plugin, TemplateExtensionSubscriber
{
    public function register(PluginRegistrar $registrar): void
    {
        $registrar->addSubscriber($this);
    }

    public static function getSubscribedEvents(): array
    {
        return ['hello.world' => 'onContentLoaded'];
    }

    public function onContentLoaded(PluginEvent $event): void
    {
        $data = $event->getData();
        if (!is_scalar($data)) {
            return;
        }

        // The output of a listener is printed raw: escape what the plugin did not create itself
        $name = htmlspecialchars((string) $data, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $event->setOutput('phpMyFAQ says ' . $name . '<br>');
    }
}
```

The Twig call `{{ phpMyFAQPlugin('hello.world', 'World') | raw }}` stays as it is.

## 14.12 Scheduled tasks

A plugin can add recurring tasks to the task scheduler. The scheduler runs the tasks that are due
whenever a background job runner runs, see [Background jobs](administration.md#7612-background-jobs).

A task implements `phpMyFAQ\Scheduler\ScheduledTaskInterface`:

| Method                      | Description                                                                                |
| --------------------------- | ------------------------------------------------------------------------------------------ |
| `getName(): string`         | Unique name of 1 to 100 characters of `a-z`, `0-9`, `_`, `.` and `-`                       |
| `getIntervalSeconds(): int` | Minimum seconds between two runs, at least 60                                              |
| `run(): TaskResult`         | Does the work and returns `new TaskResult(success: true)` or `TaskResult::failed($error)`  |

Register the task in `register()` with `addScheduledTask()`; the manifest must declare the capability
`scheduled-tasks`, and the task name must start with `plugin.<slug>.`, for example
`plugin.enhanced-example.prune_notes`. From `EnhancedExample`:

```php
$registrar->addScheduledTask(new PruneNotesTask($noteRepository, $registrar->context()));
```

`addScheduledTask()` throws a `PluginException` for a name outside `plugin.<slug>.`, a name
registered twice by the plugin and a name that cannot be read. Unless the plugin catches it,
`register()` fails and the plugin is not loaded (section 14.3). The scheduler checks the other rules
when it reads the tasks: a task whose name has other characters than `a-z`, `0-9`, `_`, `.` and `-`
or more than 100 of them, whose interval is below 60 seconds, or whose name another task has
already, is skipped and written to the log; it does not stop the other tasks. A task that throws
while it runs is recorded as failed and written to the log. A task must be quick, because a web
request can run it: keep the work of one run small, or process a bounded batch per run.

## 14.13 Queue jobs

A job is a message class implementing `phpMyFAQ\Queue\Message\QueueMessageInterface` (`toArray()`
and the static `fromArray()`), plus a handler that the worker knows. Handlers are registered with
`Worker::registerHandler()` in `phpmyfaq/src/services.php`. The plugin API cannot register a
handler, so this section applies to code that is part of phpMyFAQ. Everything in a job must be in
its message, because a job never runs with the permissions of a logged-in user.

Two rules apply to every job:

- **Idempotent.** A job, or one chunk of it, may run twice, for example after a crash. Running it
  twice must not send a second e-mail or write a second row. Check before you act, or write to a
  location derived from the job's own data.
- **Time-budgeted and resumable.** A job that can take longer than a few seconds uses a handler
  implementing `phpMyFAQ\Queue\Handler\ResumableHandler`. It works until `$context->timeLeft()`
  reaches zero and returns `JobOutcome::continue($cursor, $done, $total)`. The next chunk receives
  the cursor in `$context->cursor`. Finish at least one unit of work per chunk. A job that asks to
  continue more than 1000 times is marked as failed.

```php
use phpMyFAQ\Queue\Handler\ResumableHandler;
use phpMyFAQ\Queue\JobContext;
use phpMyFAQ\Queue\JobOutcome;
use phpMyFAQ\Queue\Message\QueueMessageInterface;

final class ReindexHandler implements ResumableHandler
{
    public function handle(QueueMessageInterface $message, JobContext $context): JobOutcome
    {
        $offset = (int) ($context->cursor ?? '0');
        $total = $this->index->count();

        do {
            $this->index->reindexBatch($offset, 50);
            $offset = min($offset + 50, $total);
        } while ($offset < $total && $context->timeLeft() > 0.0);

        return $offset >= $total
            ? JobOutcome::finished()
            : JobOutcome::continue((string) $offset, $offset, $total);
    }
}
```

A handler that is a plain callable receives only the message and runs in one piece. Besides
`finished()` and `continue()`, a `ResumableHandler` can return `JobOutcome::retry()` or
`JobOutcome::failed()`.

A message sets its own retry policy by implementing `phpMyFAQ\Queue\Message\HasRetryPolicy`:

```php
public function retryPolicy(): RetryPolicy
{
    return new RetryPolicy(maxAttempts: 5, backoffSeconds: 30, multiplier: 2.0);
}
```

Without it a job gets 3 attempts, 60 seconds apart. After the last attempt the job is kept as
failed and shown on the Background jobs page. Dispatch a job with
`DatabaseMessageBus::dispatch($message, $queue, $headers, $priority)`; jobs with a higher priority
number run first.

A subscriber for a domain event does not need its own job: implement
`phpMyFAQ\Event\AsynchronousSubscriber` and the background job runner calls it, see section 14.5.

## 14.14 Plugin API versions

| phpMyFAQ   | Plugin API                                            |
| ---------- | ----------------------------------------------------- |
| 4.0 to 4.2 | v1, class based; migrate such a plugin (section 14.11) |
| 4.3        | v2, manifest based, stable                            |
