# Project Overview

This project is a web application that allows users to manage FAQs. 
It is built using HTML5, CSS, TypeScript, and PHP and supports various databases for data storage.

## Folder Structure

- `/bin`: Contains the developer and CI scripts (`dev`, `e2e`, `run-checks`, `phpunit-ci`, `console`).
- `/docs`: Contains documentation for the project, including API specifications and user guides.
- `/phpmyfaq/`: The web root: the four entry points (see Routing System), the assets and the PHP source.
- `/phpmyfaq/admin`: Contains the admin entry point and the admin frontend.
- `/phpmyfaq/admin/assets`: Contains the TypeScript and SCSS source files for the admin frontend. The tests are located in the same directory as the source files to ensure they are always updated together.
- `/phpmyfaq/assets`: Contains the TypeScript and SCSS source files for the frontend. The tests are located in the same directory as the source files to ensure they are always updated together.
- `/phpmyfaq/content/plugins`: The bundled example plugins (`HelloWorld`, `ReadingTime`, `EnhancedExample`), one directory with a `plugin.json` each.
- `/phpmyfaq/src/phpMyFAQ`: Contains the source code for the PHP backend.
- `/phpmyfaq/src/libs`: Composer's vendor directory (not `vendor/`). Never edit it. CLI tools live in
  `phpmyfaq/src/libs/bin/` (`phpunit`, `mago`, `rector`, etc.).
- `/phpmyfaq/translations`: Contains the translation files, one `language_<code>.php` per language.
- `/tests`: Contains PHPUnit v13 based unit and integration tests.
- `/tests/e2e`: Contains the Playwright based end-to-end tests.
- `/.docker`: Contains the Docker files for the development stacks and the production image.

## Agent Workflow

When implementing changes:

1. Read existing code before modifying it.
2. Run `composer check` / `pnpm oxlint` after PHP/TypeScript changes — `composer lint` alone does not run the static analysis that CI enforces.
3. Run `composer test` / `pnpm test` — all tests must pass before finishing.
4. Never commit with `--no-verify`.
5. Clear route cache (`rm -rf phpmyfaq/cache/routes`) after adding or modifying routes.
6. After editing anything under `.github/workflows/`, run `actionlint` (CI runs it too) — a broken
   workflow file otherwise only fails once it runs. Install it with `brew install actionlint` or the
   download script pinned in `.github/workflows/actionlint.yml`.
7. After changing the `OA\` attributes of an API controller, regenerate the specification with
   `composer openapi:json` and `composer openapi:yaml` and commit `docs/openapi.json` / `docs/openapi.yaml`.
8. After changing the version in `phpMyFAQ\System`, run `composer version:sync`; the build fails
   `composer version:check` when `package.json` disagrees.

## Do Not

- Do not write SQL in controllers, services or templates. SQL belongs in a `*Repository` class and runs
  through the `DatabaseDriver` from `$configuration->getDb()`: prefix tables with
  `Database::getTablePrefix()`, pass strings through `$databaseDriver->escape()` and integers through
  `%d`, and keep the statement portable across all supported databases
  (see `phpmyfaq/src/phpMyFAQ/Glossary/GlossaryRepository.php`).
- Do not add database transactions, locks or revision columns before phpMyFAQ 5.0: `DatabaseDriver`
  has none until the native drivers are removed. Order the statements of a multi-statement write so
  that every partial state is the safer one, and report the failure instead of rolling back
  (see "Planned for phpMyFAQ 5.0: transactions" in `docs/architecture.md`).
- Do not hard-code strings — use the translation system.
- Do not bypass CSRF protection on form handlers. A template renders the token with
  `Token::getInstance($session)->getTokenInput('page-name')` (or `getTokenString()` for a data
  attribute), and the handler rejects the request unless
  `Token::getInstance($this->session)->verifyToken('page-name', $csrfToken)` passes
  (see `Controller/Administration/Api/GlossaryController.php`).
- Do not add new npm/composer dependencies without checking for existing alternatives.

## Development Setup

    composer install
    pnpm install
    pnpm build

## Tech stack, libraries, and frameworks

- HTML 5, SCSS, TypeScript, Bootstrap, and Bootstrap Icons for the frontend. TypeScript in strict mode.
- PHP 8.5 and later with Symfony components for the backend.
- MySQL, MariaDB, PostgreSQL, SQLite3, and MS SQL for data storage. This option is configurable.
- Elasticsearch and OpenSearch for search functionality. This option is configurable.
- Apache, Nginx, IIS, and FrankenPHP as supported web servers. This option is configurable.
- Composer for PHP dependencies, PNPM for JavaScript/TypeScript dependencies.
- Twig as the templating engine.
- PHPUnit v13 for PHP-based unit testing, vitest for TypeScript-based unit testing.
- Mago for code quality and static analysis.

## Testing

- Always write tests for new features and bug fixes.
- Always run tests before committing code. All tests must pass. CI must stay green: do not introduce new warnings or errors.
- Linting, formatting and TypeScript errors must be fixed before committing code.
- PHP code: composer test (ParaTest, one worker per CPU core)
- PHP code sequentially in one process (to tell a parallel-only failure from a real one): composer test:sequential
- PHP single test file (much faster than the full suite): composer test -- tests/phpMyFAQ/Path/SomeTest.php
- Tests run in parallel, so a test must never write to the shared `tests/test.db` or rely on the
  Configuration singleton an earlier test left behind: use `TestDatabaseTrait` (`connectToTestDatabaseCopy()`,
  `createTestConfiguration()`) for a private database copy. `tests/bootstrap.php` gives each ParaTest
  worker (identified by `TEST_TOKEN`) its own copy of `tests/content`, so config-file tests stay isolated.
- Readers only get a FAQ through a category that admits them (`QueryHelper::queryPermission()`), so a test that
  seeds a FAQ for a reader also has to put it into a category and open that category: use
  `CategoryAccessTestTrait` (`placeFaqInPublicCategory()`, `grantCategoryAccess()`).
- PHP code with coverage: composer test:coverage
- PHP linting: composer lint
- PHP lint auto-fix: composer lint:fix
- PHP static analysis: composer analyze
- PHP formatting check: composer format:dry-run
- PHP formatting auto-fix: composer format
- PHP CI parity (format check + lint + static analysis, same as the GitHub Actions Mago step): composer check
- TypeScript code: pnpm test
- TypeScript code with coverage: pnpm test:coverage
- TypeScript code in watch mode: pnpm test:watch
- TypeScript type check: pnpm tsc
- TypeScript linting: pnpm oxlint
- TypeScript/JSON/YAML/HTML code formatting check: pnpm oxfmt
- TypeScript/JSON/YAML/HTML code formatting auto-fix: pnpm oxfmt:fix
- SCSS linting: pnpm stylelint
- SCSS lint auto-fix: pnpm stylelint:fix
- End-to-end tests (Playwright, fully automated setup via bin/e2e): pnpm e2e:local (SQLite + built-in PHP server) or pnpm e2e:docker (MariaDB container)
- PHP code exactly as CI runs it, with coverage: composer test:ci (wraps `bin/phpunit-ci`)
- PHP per-class coverage floor (every class covers at least 80 % of its own methods; not part of the
  hooks or CI): composer test:coverage-clover, then composer coverage:gate (composer coverage:classes
  only lists the classes below the floor)
- PHPUnit is strict about coverage metadata (`beStrictAboutCoverageMetadata` + `failOnRisky`): a test
  that executes a class it does not declare via `#[CoversClass]` or `#[UsesClass]` is risky and fails
  the run, but only while coverage is collected. `composer test` skips coverage and cannot catch this.
  The git hooks and the GitHub Actions build both run `bin/phpunit-ci`, which needs a coverage driver
  (pcov, or Xdebug with `xdebug.mode=coverage`); without one it warns and falls back to no coverage.
  In the JUnit report such a failure shows as exit code 1 with "0 failed".

### Mago baselines

Mago lint and analyze run against baseline files (`mago-lint-baseline.toml`,
`mago-analyze-baseline.toml`) that suppress pre-existing findings. Editing a
baselined line invalidates its entry and resurfaces the old finding — fix the
finding rather than re-baselining it. Only error-level analyze findings fail CI;
regenerate the analyze baseline with `composer analyze:baseline` when entries go stale.

## Building

- TypeScript and CSS build: pnpm build
- TypeScript and CSS build in watch mode: pnpm build:watch
- TypeScript and CSS production build: pnpm build:prod

## Running the Application

`bin/dev` starts selectable Docker Compose development stacks (web server, database,
search engine — every service is gated behind a Compose profile):

- Start / stop: pnpm dev:up / pnpm dev:down
- Status / logs: pnpm dev:ps / pnpm dev:logs
- Presets: pnpm dev:default, pnpm dev:full

The production image is built from `.docker/production/Dockerfile` (targets `apache` and `frankenphp`)
and published by `.github/workflows/docker-publish.yml` on every GitHub release. Build and verify
it locally with:

    docker build -f .docker/production/Dockerfile --target apache -t ghcr.io/thorsten/phpmyfaq:local .
    .docker/production/smoke-test.sh ghcr.io/thorsten/phpmyfaq:local

`docker-compose.prod.yml` and `.env.production.example` are the user-facing deployment files
(see `docs/deployment.md`); keep the volume paths in sync with the writable directories the
entrypoint creates.

## Console

`php bin/console list` shows the commands. Only `phpmyfaq:install`, `phpmyfaq:hashes:create`,
`phpmyfaq:plugin:hash` and `phpmyfaq:plugin:create` exist before installation; the others are registered
once a database configuration is found: `phpmyfaq:update`, `phpmyfaq:seed-testdata`, `phpmyfaq:mcp:server`,
`phpmyfaq:backup:create|list|restore|prune` and
`phpmyfaq:plugin:list|install|activate|deactivate|update|uninstall`, followed by the commands of the active plugins
(`<plugin-slug>:…`). Commands live in `phpmyfaq/src/phpMyFAQ/Command/` and are registered in `bin/console`.

## Git Hooks and Commit Messages

- Commit messages must follow Conventional Commits (`fix:`, `feat:`, `test:`, `chore:`, `docs:`, `refactor:`, ...);
  the commit-msg hook runs commitlint and rejects non-conforming messages.
- Both hooks run `bin/run-checks`, which runs the PHP pipeline (Mago format/lint/analyze,
  composer validate, PHPUnit with coverage) and the JS pipeline (oxfmt, oxlint, stylelint, tsc,
  vitest) concurrently, each buffered to its own log that is printed when it finishes. It can take
  a few minutes — that is expected, not a hang.
- The pre-commit hook runs `bin/run-checks --staged`: a pipeline is skipped when no staged file
  can affect it (see the scope lists at the top of the script). The pre-push hook always runs both.
- Hooks and CI run PHPUnit through the same `bin/phpunit-ci` script; change the PHPUnit invocation
  there, never in the hooks or the workflow directly. Change the check pipelines in `bin/run-checks`.

## Changelog

`CHANGELOG.md` is, in its own words, "a log of major user-visible changes in each phpMyFAQ release".
Not every fix belongs there: add an entry only for a change a user or administrator would notice
(a new feature, a changed requirement, a removed behaviour, a notable bug fix). Internal refactoring,
test and CI changes, dependency bumps and minor fixes are recorded by their commit message alone.

## Coding Standards

- Use PER Coding Style 3.0 for PHP code.
- Use semicolons at the end of each statement.
- Use single quotes for strings.
- Use arrow functions for callbacks.
- Always add the copyright header to new PHP, TypeScript and SCSS files, but not to test files: the
  MPL 2.0 docblock as in `phpmyfaq/src/phpMyFAQ/Glossary.php`, with a one-line description of the
  file, `@copyright <current year> phpMyFAQ Team` and `@since <today's date>`.

## Coding Patterns

- Prefer guard clauses and early returns over deep conditional nesting
- Name classes and methods after domain concepts, not technical mechanics (e.g. `Subscription.renew()`, not `DataRecord.update()`)
- Isolate external dependencies behind an interface you own, so they can be swapped or mocked at the boundary
- Make illegal states unrepresentable — encode invariants in types and constructors instead of re-validating them everywhere
- Separate decisions (pure logic that computes *what* to do) from actions (side effects that carry it out)
- Keep functions small and single-purpose
- Fail loudly and specifically: errors state what went wrong, where, and what to do next — structured enough for machines to parse, readable enough for humans to act on
- Implement only what the task requires — no speculative abstractions, extra options, or "future-proofing" that wasn't asked for
- Before writing new code, check whether an existing class or helper already does the job
- Duplication is acceptable until a real third use case appears; don't build abstractions from two examples
- Never fix a failing test by deleting, skipping, or loosening it — fix the code, or state explicitly why the test's expectation is wrong
- Any change to the database schema must ship in both places: the fresh-install schema in
  `phpMyFAQ\Setup\Installation\DatabaseSchema` and an upgrade step in the migration of the current
  version under `phpmyfaq/src/phpMyFAQ/Setup/Migration/Versions/` (a new migration class also has to be
  registered in `MigrationRegistry`). Guard each step (e.g. `columnExists()`) so the migration stays safe to re-run
- Keep unrelated refactoring, reformatting, and renaming out of a change — separate commits for separate concerns
- When in doubt, mirror the patterns, naming, and structure of the surrounding code rather than introducing a new style

## Making illegal states unrepresentable in PHP

- Use `enum` for fixed sets instead of string/int constants or magic values (e.g. `enum FaqStatus { case Draft; case Published; case Archived; }`)
- Push validation into the constructor and throw on bad input, so an object cannot exist in an invalid state — never construct first and validate later
- Use named constructors (private `__construct` + static `fromString()`, `create()`) when there are several distinct, valid ways to build an object
- Make value objects `readonly` so invariants checked at construction can't be mutated away afterward (`final readonly class EmailAddress`)
- Prefer required, typed, non-nullable constructor arguments over nullable properties with setters; if a value is optional, model that explicitly rather than leaning on `null`
- Replace pervasive `null` checks with a Null Object or a typed result/option where it removes branching
- Mark classes `final` by default; open them for extension only when you mean to

## Dependency Updates

Dependabot opens the PRs. Minor and patch updates are merged automatically once every check on the
PR is green (`.github/workflows/dependabot-auto-merge.yml`). Major updates are never auto-merged and
need a review with a green build before a manual merge. When handling a major update:

1. Read the upstream changelog or release notes for the new major version.
2. Grep the code base for the old namespace, removed classes, or changed exception hierarchy
   (e.g. phpseclib 4 renamed `phpseclib3\` to `phpseclib4\` and dropped the SPL `LengthException` base).
3. Run `composer check` and `composer test` (or `pnpm oxlint` / `pnpm tsc` / `pnpm test`) against the
   new lockfile — static analysis catches missing classes, only tests catch changed behaviour.
4. Never merge with a red build, even if the failure looks unrelated.

## Rights Delegation

Rights, restrictions, groups and memberships are written on behalf of an acting user only by
`phpMyFAQ\Security\Delegation\UserRightsDelegation` (accounts and their direct rights) and
`phpMyFAQ\Security\Delegation\GroupRightsDelegation` (groups, their rights, restrictions and
members). A controller validates the request, calls one operation with `$this->userRights()` or
`$this->groupRights()` and `$this->delegator()`, and maps the `Refusal` of a refused
`DelegationOutcome` to a response. The rule itself ("nobody grants, revokes or changes more than
they hold themselves, and never outside their scope") lives in `DelegationRule`; do not read a
right's scope or call a write method of the permission classes in a controller.
`tests/phpMyFAQ/Security/Delegation/DelegationContractTest.php` fails when a controller calls such
a write method. It exempts `changeGroup()`/`deleteGroup()` on `$this->groupRights()` in the admin
API `GroupController` and, in `NOT_DELEGATED`, `Administration/GroupController::addGroup` and
`Api/UserController::removeFromAllGroups`. Its check against reading a right's scope covers the
admin API `UserController` and `GroupController` only.

## Plugins and Domain Events

`docs/plugins.md` (plugin API v2) and `docs/events.md` (domain event catalogue) are the contracts for
plugin authors; `PluginDocumentationTest` and `EventCatalogueDocumentationTest` keep them in step
with the code.

- A plugin extends phpMyFAQ only through `phpMyFAQ\Plugin\PluginRegistrar`, and only with a
  capability its `plugin.json` declares. Do not add a second way in (a new hook in `PluginManager`,
  a scan of `content/plugins`, a `triggerEvent()` call that hands out a mutable core object): add a
  registrar method and a `PluginCapability` case instead, and document both in `docs/plugins.md`
  (`tests/phpMyFAQ/Plugin/PluginDocumentationTest.php` fails otherwise).
- phpMyFAQ includes a PHP file of a plugin only when the plugin is `Active` in `faqplugins`, or when
  a lifecycle operation works on that plugin. Code that lists plugins reads `plugin.json` as data.
  The plugin root is `PMF_CONTENT_DIR . '/plugins'`.
- `IncludablePluginFile` is the only gate for a plugin file that is included, rendered or served:
  listed in `files`, hash matching, no symbolic link, inside the plugin directory. Every new path
  that reads a plugin file for execution or delivery goes through it.
- The `phpmyfaq:plugin:*` commands never load the active plugins: they are the way back when a
  plugin breaks every request. Keep it so in `bin/console` and `PluginConsoleLoading`.
- A subscriber of a plugin is a `TemplateExtensionSubscriber` (template extension points, cases of
  `TemplateExtensionPoint`, or a point of its own) or a plain `EventSubscriberInterface` (domain
  events), never both. Plugin translation keys are `plugin.<slug>.<key>`. Example plugins escape
  every value they render (`htmlspecialchars(..., ENT_QUOTES | ENT_HTML5, 'UTF-8')`): listener
  output is printed raw.
- State changes of a plugin go through `PluginLifecycleManager`. Each plugin management route carries
  the right `PluginTransition::permission()` names (`PLUGIN_INSTALL`, `PLUGIN_ACTIVATE`,
  `PLUGIN_UNINSTALL`) or `PLUGIN_SETTINGS`; the update grants these rights to nobody but the user
  with the id 1 named `admin`, because a holder decides which plugin code runs.
- A service dispatches a domain event (`phpMyFAQ\Event\…`, catalogue in `docs/events.md`) through
  `$configuration->getDomainEventDispatcher()` after the last statement of its write succeeded;
  controllers and repositories never dispatch. A new or changed event needs its section in
  `docs/events.md`.
- Every bundled plugin needs a current `files` block: after changing a file under
  `phpmyfaq/content/plugins/`, run `php bin/console phpmyfaq:plugin:hash phpmyfaq/content/plugins/<Name>`
  (`BundledPluginsIntegrityTest` fails otherwise). Mago does not cover that directory: run `php -l`
  on the changed files and the plugin's test in `tests/phpMyFAQ/Plugin/`.
- Tests of plugin code use `phpMyFAQ\Plugin\Testing\PluginTestCase`; tests of a dispatching service
  use `RecordingEventDispatcher`.

## Dependency Injection

Services are registered in `phpmyfaq/src/services.php`.
Add new services there when creating classes that need constructor injection.

## Templates

- Frontend templates: `phpmyfaq/assets/templates/default/`
- Admin templates: `phpmyfaq/assets/templates/admin/`
- Setup / Update templates: `phpmyfaq/assets/templates/setup/`
- Fatal error templates: `phpmyfaq/assets/templates/error/`
- All templates use Twig syntax. Never use raw PHP for HTML output.

## Routing System

The application uses Symfony Router with PHP 8+ Route attributes for modern, controller-based routing.

### Architecture

1. **Entry Points**:
   - `phpmyfaq/index.php`: Frontend entry point
   - `phpmyfaq/admin/index.php`: Admin panel entry point
   - `phpmyfaq/api/index.php`: API entry point
   - `phpmyfaq/admin/api/index.php`: Admin API entry point
2. **AttributeRouteLoader**: Automatically discovers routes from controller #[Route] attributes
3. **RouteCollectionBuilder**: Builds route collections for different contexts (public, admin, api, admin-api)
4. **RouteCacheManager**: Caches compiled routes for production performance
5. **Controllers**: Modern Controller classes extending AbstractController
6. **services.php**: Dependency injection configuration for services and classes

### Adding New Routes

All routes are defined using PHP 8+ #[Route] attributes directly on controller methods. No separate route definition files are needed.

To add a new route:

1. Create a Controller in the appropriate directory:
   - Frontend routes: `phpmyfaq/src/phpMyFAQ/Controller/Frontend/`
   - Admin routes: `phpmyfaq/src/phpMyFAQ/Controller/Administration/`
   - API routes: `phpmyfaq/src/phpMyFAQ/Controller/Api/`
   - Admin API routes: `phpmyfaq/src/phpMyFAQ/Controller/Administration/Api/`
2. Add the #[Route] attribute to your controller method. Path parameters in curly braces
   (`/faq/{categoryId}/{faqId}`) are injected as typed method arguments (`int $categoryId, int $faqId`).
3. Declare who may call it with exactly one attribute from `phpMyFAQ\Security\Attribute`:
   `#[IsGranted(PermissionType::X)]`, `#[IsGrantedAny(...)]`, `#[Authenticated]`, `#[SuperAdmin]` or
   `#[PublicAccess]`. A route without one is refused with 403 and fails
   `tests/phpMyFAQ/Security/RouteAccessDeclarationTest.php`. A `#[PublicAccess]`, `#[Authenticated]`
   or `#[SuperAdmin]` route also has to be added to `public-routes.txt` /
   `authenticated-only-routes.txt` / `super-admin-routes.txt` next to that test. Do not check the route's right with a call
   in the method body; the only access checks that belong there are the object check of step 4
   and `userMay()` for single data elements.
4. If the route acts on an FAQ, a category or an attachment, ask in the method body whether the
   user may do that with exactly this object
   (full description: `docs/development.md`, section 12.6.13 "Object access"):
   - The call is `$this->denyUnlessGranted(FaqAction::Edit, new StoredFaqInLanguage($faqId, $language))`,
     or `$this->isGranted(...)` where a refusal only hides a control or drops a row. Actions and
     subjects live in `phpMyFAQ\Security\ObjectAccess`.
   - A stored object is `new StoredFaq($faqId)` (all translations),
     `new StoredFaqInLanguage($faqId, $language)` (one translation) or
     `new StoredAttachment($attachmentId)`.
   - A category, and the place new content goes to, is a `Placement`:
     `Placement::in($categoryIds, $language)` when both are known,
     `Placement::inAnyLanguage($categoryIds)` when no language is involved,
     `Placement::inLanguage($language)` when no category is known yet. A route that persists the
     whole category tree asks with `new WholeCategoryTree()`.
   - Declare the action with `#[ChecksObject(...)]` when every successful request asks, or
     `#[MayCheckObject(...)]` when only some requests ask (or the route asks once per row).
     `tests/phpMyFAQ/Security/ObjectAccessDeclarationTest.php` fails for a route in an object
     controller, or a non-public route with `{faqId}`, `{categoryId}` or `{attachmentId}` in its
     path, that declares neither and is not listed in `no-object-routes.txt` next to the test.
   - The test cannot see an id taken from the body or the query, so add a new controller that acts
     on a single FAQ, category or attachment to `OBJECT_CONTROLLERS` in that test.
   - Do not read a right's scope in a controller to authorize an action.
5. The Controller should extend `AbstractController` (or `AbstractAdministrationApiController` for admin API)

Example:

```php
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Security\Attribute\IsGranted;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class MyController extends AbstractController
{
    #[Route(path: '/my-page.html', name: 'public.my-page', methods: ['GET'])]
    #[IsGranted(PermissionType::FAQ_EDIT)]
    public function index(Request $request): Response
    {
        return $this->render('template.twig', ['data' => 'value']);
    }
}
```

### Route Naming Conventions

- **Frontend routes**: `public.{resource}.{action}` (e.g., `public.faq.show`, `public.user.register`)
- **Admin routes**: `admin.{resource}.{action}` (e.g., `admin.faq.edit`, `admin.category.add`)
- **API routes**: `api.{resource}.{action}` (e.g., `api.search`, `api.faqs.list`)
- **Admin API routes**: `admin.api.{resource}.{action}` (e.g., `admin.api.faq.create`)

### Route Caching

Compiled routes are cached in `phpmyfaq/cache/routes` when `ROUTING_CACHE_ENABLED=true` (see
`phpmyfaq/.env.example`); debug mode disables the cache. Clear it after adding or modifying routes:

    rm -rf phpmyfaq/cache/routes

## UI guidelines

- Use Bootstrap components and utilities for layout and styling; do not write custom CSS for what
  Bootstrap already covers.
- Pages must be responsive and accessible (labels, ARIA attributes, keyboard operation).

## Translation and Localization

- Translation files are `phpmyfaq/translations/language_<code>.php`, UTF-8 only.
- Add a new string as `$PMF_LANG['yourKey'] = 'Your text';` to `language_en.php` first: English is
  the fallback for every language that lacks the key. Other languages are optional.
- Use placeholders for dynamic content instead of concatenating translated fragments.
