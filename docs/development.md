# 12. Developer documentation

## 12.1 Customizing phpMyFAQ

phpMyFAQ users have even more customization opportunities. The key feature is the user-selectable template sets, there
is an assets/templates/default directory where the default layouts get shipped.

In phpMyFAQ code and layout are separated. The layout is based on several template files, that you can modify to suit
your own needs. All files for phpMyFAQ's default layout can be found in the directory _assets/templates/default/_.

### 12.1.1 Creating a custom layout

Follow these steps to create a custom template set:

- copy the directory assets/templates/default to e.g., assets/templates/example
- adjust template files in assets/templates/example to fit your needs
- adjust the CSS theme in assets/templates/example/theme.css to fit your needs
- activate your "example" template set within Admin → Configuration → Layout (`layout.templateSet`)

**Note:** There is a magic variable _{{ tplSetName }}_ containing the name of the actual layout available in each
template file.

**Inline scripts need a nonce.** The Content-Security-Policy that phpMyFAQ sends allows no `'unsafe-inline'` for
scripts. Every inline `<script>` in a template must carry the nonce of the current request, otherwise the browser
refuses to run it:

```twig
<script nonce="{{ cspNonce() }}">
  // ...
</script>
```

Inline event handler attributes such as `onclick` or `onchange` cannot be allowed by a nonce at all and never run.
Bind the behaviour with `addEventListener()` from a nonced inline script or from a script file instead. The default
template set uses the data attributes `data-pmf-submit-on-change`, `data-pmf-navigate-on-change` and
`data-pmf-reload-on-click` for the three cases it needs; they are bound in
`assets/src/utils/declarative-actions.ts`.

A template set copied from an older phpMyFAQ release keeps its inline scripts without the nonce attribute, so add
`nonce="{{ cspNonce() }}"` to each of them after an update.

### 12.1.2 Environment configuration

phpMyFAQ 4.1 and later reads its runtime configuration from environment variables. They are loaded from the file
`phpmyfaq/.env` if it exists; variables set in the process environment (e.g., in Docker) are used as well.
Create the file from the shipped template:

    cp phpmyfaq/.env.example phpmyfaq/.env

The most important variables are:

| Variable                  | Description                                                                 | Default             |
|---------------------------|-----------------------------------------------------------------------------|---------------------|
| `APP_ENV`                 | Application environment: `production`, `development`, `staging`, or `demo` | `production`        |
| `DEBUG`                   | Enables debug mode with detailed error messages; disables all caches        | `false`             |
| `DEBUG_LOG_QUERIES`       | Logs all database queries (performance impact)                              | `false`             |
| `ERROR_LOG`               | Target for error logs                                                       | `php://stderr`      |
| `TRUSTED_PROXIES`         | Comma-separated IPs or CIDR ranges of reverse proxies allowed to set `X-Forwarded-*` headers, or `REMOTE_ADDR` | empty |
| `ROUTING_CACHE_ENABLED`   | Caches the compiled routes                                                  | `true`              |
| `CONFIG_CACHE_ENABLED`    | Caches the `faqconfig` table in the filesystem cache                       | `true`              |
| `CONTAINER_CACHE_ENABLED` | Caches the compiled service container                                       | `true`              |
| `TWIG_CACHE_ENABLED`      | Caches compiled Twig templates                                              | `true`              |
| `ELASTICSEARCH_BASE_URI`  | Base URI of the Elasticsearch server                                        | `http://127.0.0.1:9200` |
| `OPENSEARCH_BASE_URI`     | Base URI of the OpenSearch server                                           | `http://127.0.0.1:9201` |
| `SEARCH_WAIT_TIMEOUT`     | Seconds a command line process (console command, queue worker) waits for the search engine to become available; web requests never wait | `15` |
| `SEARCH_REQUEST_TIMEOUT`  | Seconds a web request waits for an answer of the search engine before the search falls back to the database (connecting is limited to 2 seconds); creating, importing and dropping the index in the admin panel are not limited by it | `5` |

The cache directories can be overridden with `ROUTING_CACHE_DIR`, `CONTAINER_CACHE_DIR`, and `TWIG_CACHE_DIR` (absolute
paths). All caches are disabled automatically in debug mode and on development versions. See `phpmyfaq/.env.example`
for the full, commented list.

### 12.1.3 Adding new language strings and translations

Please add at least the English translation for your new language string, the translation files are located in the folder **phpmyfaq/translations**.

The English translation file is named **language_en.php**.

To add new language strings and translations to phpMyFAQ, follow these steps:

1. Open the English translation file **language_en.php** in a text editor.
2. Add your new language string in the following format:
   `$PMF_LANG['your_new_language_string_key'] = 'Your new language string value';`
3. Save the file.
4. If you want to add translations for other languages, open the corresponding translation file (e.g., 
   **language_de.php** for German) and add the translation in the same format as above.

English is always the fallback language in phpMyFAQ, so make sure to add the English translation first.
Every translation file must contain some language description variables at the beginning of the file:

```php
$PMF_LANG['metaCharset'] = 'UTF-8';  // Character set, only use 'UTF-8'
$PMF_LANG['metaLanguage'] = 'en';    // Language code, e.g., 'en' for English, 'de' for German
$PMF_LANG['language'] = 'English';   // Language name in English
$PMF_LANG['direction'] = 'ltr';      // Text direction, 'ltr' for left-to-right, 'rtl' for right-to-left
$PMF_LANG['nplurals'] = '2';         // Number of plural forms, e.g., '2' for English
```

## 12.2 Templating

### 12.2.1 Introduction

phpMyFAQ v4 and later uses Twig, a modern template engine for PHP. It is fast, secure, and flexible.
This documentation provides an overview of how to use Twig in phpMyFAQ.

The default layout of phpMyFAQ is saved in the **assets/templates/default/index.twig** file.

### 12.2.2 Template files

#### Variables

In Twig templates, variables are enclosed in double curly braces.

```twig
Hello, {{ name }}!
```

#### Filters

Filters modify the value of a variable. They are applied using the pipe (`|`) symbol.

```twig
{{ name | upper }}
```

#### Functions

Functions are used to perform tasks. Twig comes with many built-in functions.

```twig
{{ date('now') }}
```

#### Control Structures

##### If Statement

The `if` statement evaluates a condition and renders content based on its truthiness.

```twig
{% if name %}
    Hello, {{ name }}!
{% else %}
    Hello, Stranger!
{% endif %}
```

##### For Loop

The `for` loop iterates over arrays or objects.

```twig
{% for user in users %}
    <p>{{ user.name }}</p>
{% endfor %}
```

#### Debugging

To enable debugging in Twig, set the `DEBUG` option in the file .env to `true`.
You can then use the `dump` function in your templates.

```twig
{{ dump(variable) }}
```

#### Conclusion

For more detailed information, visit the [Twig documentation](https://twig.symfony.com/doc/).

### 12.2.3 Admin backend templates

The admin backend templates are located in the **assets/templates/admin** directory.
Usually, you don't need to modify these templates, but if you want to, you can do so.
Please be aware that changes to the admin backend templates can break the functionality of phpMyFAQ.

### 12.2.4 Dynamic template set and theme upload

phpMyFAQ v4.2 introduced dynamic template set loading and a storage-backed `ThemeManager`.

- Runtime template set is read from configuration key `layout.templateSet`.
- `TwigWrapper` now validates the requested set and falls back to `default` if the
  configured set is invalid or missing on disk.
- Tenant provisioning can skip physical template copies and only persist the
  template reference in `faqconfig` (`layout.templateSet`).

Theme uploads use `phpMyFAQ\Template\ThemeManager`:

- Input format: ZIP archive.
- Theme name: 2 to 64 characters, letters, numbers, `_` and `-` only.
- Requires the PHP `zip` extension.
- Required file: `index.twig` (theme root or `<themeName>/index.twig`).
- `index.twig` is the only Twig file allowed in the archive, and it must be static: Twig syntax (`{{`, `{%`, `{#`)
  is rejected.
- Allowed file extensions:
  `.twig`, `.css`, `.js`, `.json`, `.png`, `.jpg`, `.jpeg`, `.svg`, `.webp`, `.gif`,
  `.woff`, `.woff2`, `.ttf`, `.otf`.
- Upload target: `StorageInterface` at `<themeRootPath>/<themeName>/...`
  (default root path: `themes`).
- Activation: `layout.templateSet` is updated via `ThemeManager::activateTheme()`, which fails if the theme has no
  `index.twig` in the storage. `ThemeManager::activateDefaultTheme()` switches back to `default`.

Example usage:

```php
use phpMyFAQ\Template\ThemeManager;

$themeManager = new ThemeManager($configuration, $storage, 'themes');
$themeManager->uploadTheme('tenant-theme', '/tmp/tenant-theme.zip');
$themeManager->activateTheme('tenant-theme');
```

Admin UI:

- Open `/admin/configuration`
- Use the `layout` tab
- Upload ZIP in the `layout` tab
- Select the template in `layout.templateSet` and save configuration

Security checks:

- Requires `CONFIGURATION_EDIT` permission
- CSRF token (`theme-manager`) is required for upload/activation

## 12.3 Themes

The default CSS theme is located in the **assets/templates/default** directory and is stored in the file **theme.css**.
You can create your own CSS theme by copying the default theme and modifying it to suit your needs.
The CSS theme is based on Bootstrap’s CSS custom properties for fast and forward-looking design and development.
phpMyFAQ officially supports three modes in the default theme: **Light**, **Dark**, and **High Contrast**.
**Accessibility Guidelines:**
The High Contrast mode is specifically engineered for users with visual impairments and features the __Atkinson 
Hyperlegible Next__ font to maximize character recognition.

*   **Prioritize Legibility:** When customizing this mode, avoid "visual noise" such as text-shadows, transitions, or decorative gradients that could interfere with assistive technologies.
*   **Contrast Standards:** Customizations **must** adhere to the [WCAG 2.2 Contrast Guidelines](https://www.w3.org/TR/WCAG22/). For the High Contrast theme, we aim for **Level AAA**, requiring a contrast ratio of at least **7:1** for normal text and **4.5:1** for large text.

**Defining Mode-Specific CSS:**
phpMyFAQ uses Bootstrap’s color mode architecture. You can target specific modes using the **data-bs-theme** attribute in your CSS:

```css
/* Default (Light) Mode */
:root {
    --primary-text: #212529;
}

/* Dark Mode */
[data-bs-theme='dark'] {
    --primary-text: #eceff9;
}

/* High Contrast Mode (A11y focused) */
[data-bs-theme='high-contrast'] {
    /* Enforce maximum contrast ratio (WCAG AAA) */
    --primary-text: #ffff00;
    --primary-bg: #000000;
    
    /* 
       We use !important here to ensure that accessibility-critical styles 
       cannot be accidentally overridden by decorative styles or third-party 
       plugins, maintaining the integrity of the high-contrast interface.
    */
    text-shadow: none !important;
    box-shadow: none !important;
}
```

For more information, check out the documentation on [Bootstrap](https://getbootstrap.com/docs/5.3/customize/css-variables/).

## 12.4 Custom CSS

You can add custom CSS to your phpMyFAQ installation by adding the CSS code in the admin configuration in the layout
tab.
This way, you can customize the look and feel of your phpMyFAQ installation, and you don't want to modify the SCSS
files.

## 12.5 REST APIs

phpMyFAQ offers interfaces to access phpMyFAQ installations with other clients like the iPhone App. phpMyFAQ includes a
REST API and offers APIs for various services like fetching the phpMyFAQ version or doing a search against the
phpMyFAQ installation.

The API documentation can be found at [https://api-docs.phpmyfaq.de/](https://api-docs.phpmyfaq.de/).

## 12.6 phpMyFAQ development

Since phpMyFAQ is an Open Source project, we encourage developers to contribute patches and code for us to include in
the main package of phpMyFAQ.
However, there are a few rules and limitations when doing so and this page lists them.

1. Contributed code will be licensed under the MPL 2.0 license.
2. Copyright notices will be changed to phpMyFAQ Team. But contributors will get credit for their work!
3. All third party code will be reviewed, tested, and possibly modified before being released.

These basic rules make it possible for us to earn a living of the phpMyFAQ project, but it also ensures that the code
remains Open Source and under the MPL 2.0 license.
All contributions will be added to the changelog and on the phpMyFAQ website.

### 12.6.1 How to contribute?

Contributing to phpMyFAQ is quite easy: just fork the [project on GitHub](https://github.com/thorsten/phpMyFAQ),
work on your copy, and send pull requests.

### 12.6.2 Setup a local phpMyFAQ development environment

Before working on phpMyFAQ, set up a local environment with the following software:

- Git
- PHP 8.5 or later
- Composer (installs PHPUnit 13, Mago, and Rector into `phpmyfaq/src/libs/bin/`)
- Node.js 26+
- PNPM 12 (installs TypeScript, Vitest, oxlint, oxfmt, and Stylelint)
- Docker with Docker Compose

### 12.6.3 Configure your Git installation

Set up your user information with your real name and a working e-mail address:

    $ git config --global user.name "Your Name"
    $ git config --global user.email you@example.com
    $ git config --global core.autocrlf true # if you're on Windows

### 12.6.4 Background jobs during development

phpMyFAQ uses an internal, database-backed queue for asynchronous tasks. The worker has handlers for mail delivery,
FAQ search indexing, exports, and backups (see `phpmyfaq.queue.worker` in `phpmyfaq/src/services.php`).
Mail delivery only uses the queue if `mail.useQueue` is enabled (it is disabled by default). Run the worker locally
while testing queued email delivery:

```bash
php bin/worker.php
```

Optionally limit processing to a fixed number of jobs or to a time budget:

```bash
php bin/worker.php --max-jobs=10
php bin/worker.php --time-limit=60
```

The worker processes all queues by default. Use `--queues` to restrict it, e.g., to the `mail` queue used for email
delivery:

```bash
php bin/worker.php --queues=mail
```

The 4.2 form `php bin/worker.php [maxJobs] [queue]` still works. Without cron, the in-request fallback processes the
queue after public page views if your PHP setup supports it, and `GET /api/cron/run` with the web cron token processes
it on demand; see [Background jobs](administration.md#7612-background-jobs). The Background jobs page in the
administration shows the queue, failed jobs, and the scheduled tasks.

Recurring maintenance tasks (session cleanup, search index optimization, statistics aggregation, removal of old failed
jobs, and backups) run via the task scheduler. Only the tasks that are due run; `--force` runs all of them:

```bash
php bin/scheduler.php run
php bin/scheduler.php run --force
```

For your own tasks, see [Scheduled tasks](plugins.md#1412-scheduled-tasks); for your own jobs, see
[Queue jobs](plugins.md#1413-queue-jobs).

### 12.6.5 How to get the phpMyFAQ source code?

Clone your forked phpMyFAQ repository locally:

    $ git clone git@github.com:USERNAME/phpMyFAQ.git

Add the upstream repository as remote:

    $ cd phpMyFAQ
    $ git remote add upstream https://github.com/thorsten/phpMyFAQ.git

Please check our [coding standards](#1269-coding-standards) before sending patches or pull requests.
Every PR on GitHub will check the coding standards and tests as well.

### 12.6.6 Run the Docker Compose development stacks

The repository ships a `docker-compose.yml` for development. It does not contain any code: the local `phpmyfaq`
folder is mounted as `/var/www/html` into the web server containers, so you always run your current source code.

The `apache`, `nginx` and `frankenphp` containers use a local TLS certificate (`.docker/cert.pem` and
`.docker/cert-key.pem`), which is not committed to the repository. If the files are missing, `bin/dev` generates a
self-signed certificate with openssl. For a certificate your browser trusts, generate it with
[mkcert](https://github.com/FiloSottile/mkcert) before the first start:

    $ mkcert -install
    $ mkcert -cert-file .docker/cert.pem -key-file .docker/cert-key.pem localhost 127.0.0.1 ::1

Every service is gated behind a Compose profile. The `bin/dev` script lets you pick the combination you need, for
example a web server, a database and a search engine:

    $ bin/dev up nginx mariadb opensearch
    $ bin/dev up apache postgres elasticsearch --tools
    $ bin/dev preset default

The available profiles are:

- web servers: `nginx` (nginx with PHP-FPM 8.5), `apache` (Apache with PHP 8.5), `frankenphp` (FrankenPHP with
  worker mode)
- databases: `mariadb`, `postgres`, `mssql` (Azure SQL Edge)
- search engines: `elasticsearch`, `opensearch`
- others: `redis`, `phpmyadmin`, `pgadmin`, `tools` (phpMyAdmin and pgAdmin), `build` (one-off `composer` and `pnpm`
  containers that install the dependencies)

`bin/dev up` adds Redis automatically (skip it with `--no-redis`) and installs the Composer and PNPM dependencies
before the first start (skip it with `--no-build`). `--tools` adds phpMyAdmin or pgAdmin for the selected database.
The presets are `default` (nginx,
MariaDB, OpenSearch, Redis, phpMyAdmin), `mysql-es`, `postgres`, `apache`, `frankenphp`, and `full`. Run
`bin/dev presets` and `bin/dev help` for details.

The most common commands are also available as PNPM scripts:

    $ pnpm dev:up nginx mariadb   # bin/dev up <profile...>
    $ pnpm dev:down      # stop and remove the containers
    $ pnpm dev:build     # install the Composer and PNPM dependencies
    $ pnpm dev:ps        # show the running services
    $ pnpm dev:logs      # follow the logs
    $ pnpm dev:default   # start the default preset
    $ pnpm dev:full      # start the full preset

The web servers all bind the same host ports, so start only one of them at a time. The services are available at:

- phpMyFAQ with nginx or FrankenPHP: https://localhost (port 443) or http://localhost (port 80)
- phpMyFAQ with Apache: https://localhost (port 443) or http://localhost:8080
- phpMyAdmin: http://localhost:8000
- pgAdmin: http://localhost:8008

### 12.6.7 Fetch third party libraries and install phpMyFAQ

`bin/dev up` installs the dependencies automatically. Without Docker, fetch the 3rd party libraries used in phpMyFAQ
after cloning your forked repository:

    $ cd phpMyFAQ
    $ curl -s https://getcomposer.org/installer | php
    $ php composer.phar install
    $ pnpm install
    $ pnpm build

Composer installs the PHP dependencies into `phpmyfaq/src/libs`, not into `vendor/`.
Then start a normal, local phpMyFAQ installation.

If you change TypeScript or SCSS code, rebuild the assets with `pnpm build`, or use `pnpm build:watch` during
development. The most important PNPM scripts are:

| Script                                | Description                                              |
|---------------------------------------|----------------------------------------------------------|
| `build`, `build:watch`, `build:prod`  | Build the TypeScript and SCSS assets with Vite, and the embeddable widget (`phpmyfaq/assets/public/widget.js`) |
| `build:widget`                        | Build only the embeddable widget                         |
| `test`, `test:watch`, `test:coverage` | Run the Vitest tests                                     |
| `tsc`                                 | Type-check the TypeScript code                           |
| `oxlint`                              | Lint the TypeScript code                                 |
| `oxfmt`, `oxfmt:fix`                  | Check or fix the TypeScript/JSON/YAML/HTML formatting    |
| `stylelint`, `stylelint:fix`          | Lint the SCSS code                                       |
| `e2e:local`, `e2e:docker`             | Run the Playwright end-to-end tests (SQLite or MariaDB)  |
| `docs:build`                          | Build this documentation with MkDocs                     |

The PHP tests and checks are available as Composer scripts, see below.

The Git hooks (installed by `pnpm install` via Husky) run `bin/run-checks`: the pre-commit hook checks the
pipelines affected by the staged files, the pre-push hook runs the full PHP and JavaScript pipelines. This can take a
few minutes.

### 12.6.8 Composer scripts

phpMyFAQ provides a set of Composer scripts to simplify common development tasks. Run them with `composer <script>`.

#### Code quality

| Script             | Description                                                              |
|--------------------|--------------------------------------------------------------------------|
| `check`            | Run `format:dry-run`, `lint` and `analyze`, exactly like the CI Mago step |
| `lint`             | Run Mago linter against the lint baseline                                |
| `lint:fix`         | Run Mago linter and automatically fix issues                             |
| `format`           | Format the PHP code with Mago                                            |
| `format:dry-run`   | Check PHP code formatting with Mago without changing files               |
| `analyze`          | Run Mago static analysis against the analyze baseline                    |
| `analyze:all`      | Run Mago static analysis without the baseline                            |
| `analyze:baseline` | Remove outdated entries from the analyze baseline                        |

Mago lint and analyze run against baseline files (`mago-lint-baseline.toml`, `mago-analyze-baseline.toml`) that
suppress pre-existing findings. Editing a baselined line resurfaces its finding: fix it instead of re-baselining it.

#### Testing

| Script                 | Description                                                              |
|------------------------|--------------------------------------------------------------------------|
| `test`                 | Run PHPUnit tests in parallel with ParaTest, without coverage            |
| `test:sequential`      | Run PHPUnit tests in one process, without coverage                       |
| `test:ci`              | Run PHPUnit exactly like the git hooks and CI (`bin/phpunit-ci`)         |
| `test:coverage`        | Run PHPUnit tests with text coverage output                              |
| `test:coverage-html`   | Run PHPUnit tests with HTML coverage report in `coverage/`               |
| `test:coverage-clover` | Run PHPUnit tests with a Clover coverage report in `coverage/clover.xml` |
| `coverage:classes`     | Report classes below 80% coverage from the Clover report                 |
| `coverage:gate`        | Fail if a class is below 80% coverage in the Clover report               |

A single test file runs much faster than the whole suite: `composer test -- tests/phpMyFAQ/Path/SomeTest.php`.

#### API documentation

| Script         | Description                                      |
|----------------|--------------------------------------------------|
| `openapi:json` | Generate OpenAPI specification in JSON format    |
| `openapi:yaml` | Generate OpenAPI specification in YAML format    |
| `docs:build`   | Build this documentation with MkDocs in strict mode |

#### Refactoring

| Script            | Description                                   |
|-------------------|-----------------------------------------------|
| `refactor`        | Run Rector automated refactoring              |
| `refactor:dryrun` | Preview Rector refactoring without applying   |

#### Version management

| Script          | Description                                     |
|-----------------|-------------------------------------------------|
| `version:get`   | Print the current phpMyFAQ version              |
| `version:sync`  | Sync the version from PHP to package.json       |
| `version:check` | Verify that PHP and package.json versions match |

### 12.6.9 Coding standards

The following coding standards are used in phpMyFAQ:

- PHP: [PER Coding Style 3.0](https://www.php-fig.org/per/coding-style/)
- TypeScript with oxlint recommendations

### 12.6.10 Rebase your Patch

Before submitting your patch, please update your local branch:

    $ git checkout main
    $ git fetch upstream
    $ git merge upstream/main
    $ git checkout YOUR_BRANCH_NAME
    $ git rebase main

### 12.6.11 Make a Pull Request

You can now make a pull request on the phpMyFAQ GitHub repository.

### 12.6.12 Route access declarations

Every routed controller method declares who may call it with exactly one attribute from
`phpMyFAQ\Security\Attribute`:
`#[IsGranted(PermissionType::X)]`, `#[IsGrantedAny(...)]`, `#[Authenticated]`, `#[SuperAdmin]` or
`#[PublicAccess]`. A route without one is refused with 403 and fails
`tests/phpMyFAQ/Security/RouteAccessDeclarationTest.php`. A `#[PublicAccess]`, `#[Authenticated]`
or `#[SuperAdmin]` route also has to be added to `public-routes.txt` /
`authenticated-only-routes.txt` / `super-admin-routes.txt` next to that test. Do not check the route's right with a call
in the method body; the only access checks that belong there are the object check described in
the next section and `userMay()` for single data elements.

`#[SuperAdmin]` admits only a logged-in user whose super admin flag is set. No right and no group
membership can replace the flag; a guest is answered like on any protected route (401 or the login
page), a logged-in user who is not a super admin with 403. A plugin route may carry it in the admin
and admin API contexts only. No route of phpMyFAQ itself carries it at the moment: plugin management
needs the rights `plugin_install`, `plugin_activate`, `plugin_uninstall` and `plugin_settings`.

### 12.6.13 Object access

The route attribute decides whether a user may call a route at all. Rights such as `FAQ_EDIT`,
`CATEGORY_DELETE` or `ATTACHMENT_ADD` can also be limited to categories and languages, so a
route that acts on an FAQ, a category or an attachment asks a second question in the method
body: may this user do this with exactly this object? The classes for that question live in
`phpMyFAQ\Security\ObjectAccess`. An action (`FaqAction`, `CategoryAction`, `AttachmentAction`)
names the right it needs, and a voter judges it against a subject:

```php
$this->denyUnlessGranted(FaqAction::Edit, new StoredFaqInLanguage($faqId, $language));
```

`denyUnlessGranted()` throws (401 for a guest, 403 otherwise) and is the normal call.
`isGranted()` returns a boolean for code that chooses between two valid outcomes, such as
showing or hiding a control, keeping or dropping a row, or saving an FAQ without changing its
publication state. Both first check that the user holds the action's right at all and refuse
with `User has no "X" permission.` when not.

A subject is either a stored object or a placement. `new StoredFaq($faqId)` is an FAQ in every
language it is translated into; use it for what all translations share, such as the record
itself, its permissions or its tags. `new StoredFaqInLanguage($faqId, $language)` is one
translation; a route that acts on one translation, such as the edit page or the translate
route, passes this one. For `FaqAction::Translate` the source translation is checked by its
categories only, because the translate right is scoped to the target language.
`new StoredAttachment($attachmentId)` lives where its FAQ lives; the voter supports it, but the
attachment routes currently pass the `StoredFaqInLanguage` of the FAQ the attachment belongs
to. A `StoredFaq` without any translation is refused for a right restricted by category or
language; only an unrestricted right lets the controller answer that it does not exist. The
voters look up the categories and languages of a stored object themselves. One call may pass
several subjects, and every one of them has to be granted: saving an FAQ asks about the stored
FAQ and about the categories and language the request asks for in one call.

A `Placement` describes where content is or is about to be, and is also how a category is
asked about: there is no stored-category subject, a category is the placement of its own id
(or of its parent id when it is about to be created). There are three questions:

- `Placement::in($categoryIds, $language)`: content in all of these categories in this
  language. This is the question to ask whenever both are known.
- `Placement::inAnyLanguage($categoryIds)`: these categories, where no language is involved.
- `Placement::inLanguage($language)`: this language, where no category is known yet. It is
  never enough to authorize an action in a category.

Reordering the category tree persists every category at once, so it asks about
`new WholeCategoryTree()` instead of a placement. Only a right without any restriction covers
it: the order applies to every language, so a right restricted to languages alone is refused
just like a right restricted to categories.

Every question is answered by `RightHolder::mayActIn()`. One grant has to cover the category
and the language together: a user who may edit German in every category through one grant and
category 1 in every language through another may not edit category 2 in English. Content
without a category is covered only by a grant without category restriction. A language code
that phpMyFAQ does not support is covered for superadmins only, so a made-up code cannot pass
as "unrestricted".

Every route that asks declares the actions it asks for. `#[ChecksObject(FaqAction::Edit)]`
says that every successful request asks; `#[MayCheckObject(FaqAction::Publish)]` says that only
some requests ask, for example publishing on a save that changes the publication state, or a
check once per row of a list that may be empty. Asking for an action the route does not declare
is a violation too. `tests/phpMyFAQ/Security/ObjectAccessDeclarationTest.php` requires every
route of the object controllers, and every non-public route with `{faqId}`, `{categoryId}` or
`{attachmentId}` in its path, to carry one of the two attributes or to be listed in
`tests/phpMyFAQ/Security/no-object-routes.txt` next to it. Outside the object controllers the
test recognises an object route only by those three path parameters and cannot see an id taken
from the body or the query. A new controller that acts on a single FAQ, category or attachment
therefore has to be added to `OBJECT_CONTROLLERS` in that test. The list of exempt routes holds
the routes of the object controllers that name no single object and public read routes that
follow the visibility rules of the model. It is reviewed like `public-routes.txt`. Never
authorize an action by reading a right's scope in a controller.

`ObjectCheckListener` is a net, not the protection. It runs after the controller: when it
finds that a successful request did not ask for an action its route declares, the write has
already happened. What protects the object is the call to `denyUnlessGranted()`. The listener
turns a forgotten call into a failing web test and a logged error instead of a silent gap. With
debug mode on (`DEBUG=true`, and in the test suite, whose kernel runs in debug mode) it logs the
violation and throws, so the request fails with HTTP 500. In production it only logs the
violation at error level and lets the response through, because the work is already done and a
500 would only hide that from the user.

The listener judges only successful responses (status 2xx or 3xx) that were not built from an
exception. A request that was refused, or that failed before it knew its object, is never
judged.

### 12.6.14 Rights delegation

An administrator who holds a right that lets them manage accounts or groups may hand out only
what they hold themselves: nobody grants, revokes or changes more than they hold, and never
outside their scope (the categories and languages the right is restricted to). Superadmins hold
every right in every scope. This rule lives in `phpMyFAQ\Security\Delegation`; the controllers of
the rights administration do not apply it themselves.

- `DelegationRule` is the pure rule. It reads and writes nothing and judges the values it is
  given, answering with a `DelegationVerdict`: allowed, or refused with a `Refusal`.
- `Delegator` is the acting user as the rule sees them. It answers whether they hold a right and
  in which scope. The superadmin special case lives there and nowhere else.
- `UserRightsDelegation` handles accounts and their direct rights. It writes through the
  permission object of the target account. Its operations are `mayHandOutUserRights()`,
  `mayHandOutUserRight()`, `replaceUserRights()`, `restrictUserRight()`, `mayTouchAccount()`,
  `mayManageAccount()` and `mayAssignStatus()`.
- `GroupRightsDelegation` handles groups. It writes through the permission store it is
  constructed with. Its operations are `replaceGroupRights()`,
  `restrictGroupRightToCategories()`, `restrictGroupRightToLanguages()`,
  `replaceGroupMembers()`, `changeGroup()` and `deleteGroup()`.

Two permission objects are involved and never merged: what the acting user holds is read through
`Delegator::permission()`, every write goes through the store of the service. The members of a
group are the exception: a member change reads them once through the store, and that one list is
judged and written against. An operation asks
the rule first and writes only when it allows. A write operation answers with a
`DelegationOutcome` that is done, refused (before any write, with the `DelegationVerdict`),
failed before writing (`failedBeforeWriting()`, for instance when the member list of a group
cannot be read, so nothing could be judged and nothing was written) or failed while writing
(`failed()`, a write did not succeed and what was written before it stays written). Both failures
answer `isFailed()`; `mayHaveWritten()` tells them apart, and a controller logs an incomplete
change, and ends the account's session after a rights save, only when it is true. The `may...`
operations return the `DelegationVerdict` itself.
Within one operation the order of writes is fixed: stored restrictions are captured, then rights
are revoked, then restricted, then granted. A right is restricted before it is granted, so a
failed restriction never leaves an unrestricted right behind.

A controller validates the request, calls one operation with `$this->userRights()`,
`$this->groupRights()` and `$this->delegator()` from `AbstractAdministrationApiController`, and
maps the `Refusal` of a refused outcome to a response. The `Refusal` cases mean:

- `RightNotHeld`: the acting user does not hold the right they want to hand out.
- `SeparateGrants`: the right is held through separate grants that do not add up to one grant,
  for example German in every category through one grant and category 1 in every language
  through another.
- `HandOutExceedsScope`: a new grant would reach beyond the acting user's scope.
- `ChangeExceedsScope`: a change or removal would touch something outside the acting user's
  scope.
- `TargetRightsNotHeld`: the target account or group holds a right the acting user does not
  cover. Taking over an account (activating it, changing its e-mail address, resetting its second
  factor, deleting it) and changing, deleting or changing the members of a group need all of
  them.
- `TargetPrivileged`: the target is a superadmin or protected account, which a non-superadmin
  never alters, nor adds to or removes from the member list of a group. Deleting a group takes
  every member out of it, so a non-superadmin does not delete a group with a superadmin or
  protected member either. Replacing the rights of a group is judged by the rights of the group
  alone, whoever its members are. For the same reason `group/users`, the list of accounts offered
  as group members, leaves superadmin and protected accounts out for a non-superadmin.
- `StatusReserved`: the status `protected` may only be assigned by a superadmin.
- `GroupSupportMissing`: the permission backend of the acting user cannot enumerate group
  rights, so the rights of the group cannot be proven to be held and the operation is refused.
- `GroupsDisabled`: the permission store has no groups.
- `GroupUnknown`: the group does not exist. Rights, restrictions and members written for an unknown
  group id would be inherited by a group created with that id later.
- `AccountUnknown`: an account to be added to a group does not exist. A membership written for an
  unknown account id would be inherited by an account created with that id later, so this binds a
  superadmin as well. Removing a leftover membership of an account that no longer exists stays
  allowed.

The rights of auto-join groups are handed to every new account, including self-registered ones.
They count as generally granted, so the delegation rule does not judge them when an account is
created (`user/add`). Putting a right into an auto-join group therefore hands it to everyone, which
is why `changeGroup()` judges switching the auto-join flag on by the rights of the group.

Do not read a right's scope or call a write method of the permission classes (`grantUserRight()`,
`setCategoryRestrictions()`, `addToGroup()`, `changeGroup()` and the like) in a controller.
`tests/phpMyFAQ/Security/Delegation/DelegationContractTest.php` fails when a controller does. It
scans every controller for the write methods of the permission layer and accepts three kinds of
calls only:

- `changeGroup()` and `deleteGroup()` on `$this->groupRights()` in the `GroupController` of the
  admin API, the service's own operations of the same name;
- `addGroup()` in `Administration/GroupController`: a new group holds no right and has no member,
  so creating it hands out nothing;
- `removeFromAllGroups()` in `Administration/Api/UserController`: it clears the memberships of an
  account that `mayManageAccount()` allowed to delete.

The check that no controller reads a right's scope itself (`getScopeForRight()`) covers the
`UserController` and the `GroupController` of the admin API only. `User::setStatus()` and
`User::setSuperAdmin()` are not checked: the `UserController` writes them after asking
`mayAssignStatus()` and `mayTouchAccount()` (through `mayManageAccount()`), and sets the
super-admin flag to true only when the acting user is a superadmin.

## 12.7 Builtin Twig Extensions

phpMyFAQ v4 and later use the Twig template engine for the frontend and the backend.
We have added some custom extensions to Twig to make it easier to work with phpMyFAQ. They are located in
`phpmyfaq/src/phpMyFAQ/Twig/Extensions`.

### Category Name Twig Extension

The category name extension is used to get the name of a category by its ID. It is available as a filter and as a
function.

Example:

    {{ categoryId | categoryName }}
    {{ categoryName(categoryId) }}

### Create Link Twig Extension

The create link extension is used to create a link to a category or FAQ entry by its ID.

Example for a category link:

    {{ categoryLink(categoryId) }}

Example for a FAQ entry link:

    {{ faqLink(categoryId, faqId, faqLanguage) }}

Both are available as functions and as filters.

### FAQ question Twig Extensions

The FAQ question extension is used to get the question of a FAQ entry by its ID.

Example:

    {{ faqId | faqQuestion }}

### Formatting bytes Twig Extensions

The format bytes extension is used to format a number of bytes to a human-readable format. The optional argument
sets the number of decimals (default: 2).

Example:

    {{ bytes | formatBytes }}
    {{ bytes | formatBytes(1) }}

### Format date Twig Extensions

The format date extension is used to format a date to a human-readable format.

Example:

    {{ date | formatDate }}

### ISO date format Twig Extensions

The ISO date format extension is used to format a date to an ISO date format.

Example:

    {{ date | createIsoDate }}

### Language code Twig Extensions

The language code extension is used to get the language name by its language code.

Example:

    {{ languageCode | getFromLanguageCode }}

### Permission translation Twig Extensions

The permission translation extension is used to get the permission name by its permission string.

Example:

    {{ permissionString | permission }}

### Translation Twig Extensions

The translation extension is used to get the translation of a string.

Example:

    {{ 'string' | translate }}

### Title slugify Twig Extensions

The title slugify extension is used to create a slug from a string.

Example:

     {{ "Hello World"|slugify }}  {# outputs: hello-world #}

### User name Twig Extensions

The username extension is used to get the login name of a user by its ID.

Example:

    {{ userId | userName }}

The real name filter returns the display name of a user, falls back to the login name if no display name is stored,
and returns a neutral placeholder if the user no longer exists.

Example:

    {{ userId | realName }}

### Tag name Twig Extension

The tag name extension is used to get the name of a tag by its ID.

Example:

    {{ tagId | tagName }}

### Asset version Twig Extension

The asset function appends the modification time of a file as a `?v=` query parameter, so browsers fetch updated
scripts and stylesheets after an upgrade while unchanged files stay cacheable. The path is relative to the phpMyFAQ
root directory.

Example:

    <link href="{{ baseHref }}{{ asset('assets/public/styles.css') }}" rel="stylesheet">

### Plugin Twig Extension

The plugin function renders a template extension point: the output of all active plugins listening to it. See
[Template extension points](plugins.md#146-template-extension-points) for details.

Example:

    {{ phpMyFAQPlugin('hello.world', 'Hello, World!') | raw }}

## 12.8 Working with the Docker containers

### 12.8.1 Create a new SSL certificate

The `mkcert` commands in the Docker Compose section above create a locally trusted certificate. If
`.docker/cert.pem` or `.docker/cert-key.pem` is missing or empty, `bin/dev up` generates a self-signed certificate
for `localhost` with `openssl` before it starts the `nginx` or `frankenphp` profile. Browsers do not trust this
certificate, so use `mkcert` if you want to avoid the certificate warning.

To create a new certificate, replace both files. The `apache` image copies the certificate files at build time, so
rebuild it afterwards with `bin/dev rebuild apache`; `nginx` and `frankenphp` mount the files and only need a
restart.

For more information, please visit the [mkcert](https://github.com/FiloSottile/mkcert) website.

### 12.8.2 Using an OpenLDAP docker container for testing

To test phpMyFAQ during development with an OpenLDAP docker container, you can use the following test setup:

    $ docker pull rroemhild/test-openldap
    $ docker run --rm -p 10389:10389 -p 10636:10636 rroemhild/test-openldap

The credentials for the OpenLDAP container are stored in the file `phpmyfaq/content/core/config/ldap.php`
(you can use `ldap.php.original` in the same directory as a template):

    <?php
    $PMF_LDAP['ldap_server'] = 'ldap://<your ip address>';
    $PMF_LDAP['ldap_port'] = 10389;
    $PMF_LDAP['ldap_user'] = 'cn=admin,dc=planetexpress,dc=com';
    $PMF_LDAP['ldap_password'] = 'GoodNewsEveryone';
    $PMF_LDAP['ldap_base'] = 'ou=people,dc=planetexpress,dc=com';

After activating the LDAP authentication in the admin backend, you can use the following credentials to log in:

    Username: professor
    Password: professor

More information about the OpenLDAP docker container can be found on the [Docker Hub](https://hub.docker.com/r/rroemhild/test-openldap).
