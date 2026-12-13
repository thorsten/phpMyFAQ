# Project Overview

This project is a web application that allows users to manage FAQs. 
It is built using HTML5, CSS, TypeScript, and PHP and supports various databases for data storage.

## Folder Structure

- `/docs`: Contains documentation for the project, including API specifications and user guides.
- `/phpmyfaq/`: Contains the source code for the frontend.
- `/phpmyfaq/admin`: Contains the source code for the admin.
- `/phpmyfaq/admin/assets`: Contains the TypeScript and SCSS source files for the admin frontend. The tests are located in the same directory as the source files to ensure they are always updated together.
- `/phpmyfaq/assets`: Contains the TypeScript and SCSS source files for the frontend. The tests are located in the same directory as the source files to ensure they are always updated together.
- `/phpmyfaq/src/phpMyFAQ`: Contains the source code for the PHP backend.
- `/tests`: Contains PHPUnit v13 based unit and integration tests.
- `/tests/e2e`: Contains the Playwright based end-to-end tests.

## Development Setup

### Download Composer and install PHP dependencies

    curl -s https://getcomposer.org/installer | php
    php composer.phar install

### Install PNPM and install TypeScript dependencies

    curl -fsSL https://get.pnpm.io/install.sh | sh -
    pnpm install
    pnpm build

### Tool locations

Composer installs dependencies to `phpmyfaq/src/libs` (not `vendor/`).
CLI tools therefore live in `phpmyfaq/src/libs/bin/` (`phpunit`, `mago`, `rector`, etc.).

## Tech stack, libraries, and frameworks

- HTML 5, SCSS, TypeScript, Bootstrap, and Bootstrap Icons for the frontend. TypeScript in strict mode.
- PHP 8.5 and later with Symfony components for the backend.
- MySQL, MariaDB, PostgreSQL, SQLite3, and MS SQL for data storage. This option is configurable.
- Elasticsearch and OpenSearch for search functionality. This option is configurable.
- Apache, Nginx, IIS, and FrankenPHP as supported web servers. This option is configurable.
- It uses PNPM as the package manager for JavaScript/TypeScript dependencies.
- It uses Composer as the package manager for PHP dependencies.
- Twig as the templating engine.
- PHPUnit v13 for PHP-based unit testing, vitest for TypeScript-based unit testing.
- Docker for containerization.
- GitHub Actions for CI/CD.
- Mago for code quality and static analysis.

## Testing

- Always write tests for new features and bug fixes.
- Always run tests before committing code. All tests must pass. CI must stay green: do not introduce new warnings or errors.
- Linting and code formatting issues must be fixed before committing code.
- PHP code: composer test (ParaTest, one worker per CPU core)
- PHP code sequentially in one process (to tell a parallel-only failure from a real one): composer test:sequential
- PHP single test file (much faster than the full suite): composer test -- tests/phpMyFAQ/Path/SomeTest.php
- Tests run in parallel, so a test must never write to the shared `tests/test.db` or rely on the
  Configuration singleton an earlier test left behind: use `TestDatabaseTrait` (`connectToTestDatabaseCopy()`,
  `createTestConfiguration()`) for a private database copy. `tests/bootstrap.php` gives each ParaTest
  worker (identified by `TEST_TOKEN`) its own copy of `tests/content`, so config-file tests stay isolated.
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
- TypeScript errors have to be fixed before committing code.
- PHP code exactly as CI runs it, with coverage: composer test:ci (wraps `bin/phpunit-ci`)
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
- Use TypeScript coding standards for TypeScript code in strict mode.
- Use HTML5 and CSS3 standards for frontend code.
- Use semicolons at the end of each statement.
- Use single quotes for strings.
- Use arrow functions for callbacks.
- Always add the copyright header to new files, but not to test files.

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
- Any change to the database schema must ship with a corresponding upgrade step in `phpMyFAQ\Setup\Update`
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

## Agent Workflow

When implementing changes:

1. Read existing code before modifying it.
2. Run `composer check` / `pnpm oxlint` after PHP/TypeScript changes — `composer lint` alone does not run the static analysis that CI enforces.
3. Run `composer test` / `pnpm test` — all tests must pass before finishing.
4. Never commit with `--no-verify`.
5. Clear route cache (`rm -rf phpmyfaq/cache/routes`) after adding or modifying routes.
6. After editing anything under `.github/workflows/`, run `actionlint` (CI runs it too) — a broken
   workflow file otherwise only fails once it runs.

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

## Dependency Injection

Services are registered in `phpmyfaq/src/services.php`.
Add new services there when creating classes that need constructor injection.

## Templates

- Frontend templates: `phpmyfaq/assets/templates/default/`
- Admin templates: `phpmyfaq/assets/templates/admin/`
- Setup / Update templates: `phpmyfaq/assets/templates/setup/`
- Fatal error templates: `phpmyfaq/assets/templates/error/`
- All templates use Twig syntax. Never use raw PHP for HTML output.

## Do Not

- Do not add inline SQL — use the existing DB abstraction layer.
- Do not hard-code strings — use the translation system.
- Do not bypass CSRF protection on form handlers.
- Do not add new npm/composer dependencies without checking for existing alternatives.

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
2. Add the #[Route] attribute to your controller method
3. Declare who may call it with exactly one attribute from `phpMyFAQ\Security\Attribute`:
   `#[IsGranted(PermissionType::X)]`, `#[IsGrantedAny(...)]`, `#[Authenticated]` or
   `#[PublicAccess]`. A route without one is refused with 403 and fails
   `tests/phpMyFAQ/Security/RouteAccessDeclarationTest.php`. A `#[PublicAccess]` or
   `#[Authenticated]` route also has to be added to `public-routes.txt` /
   `authenticated-only-routes.txt` next to that test. Do not check the route's right with a call
   in the method body; the only access checks that belong there are the object check of step 4
   and `userMay()` for single data elements.
4. If the route acts on an FAQ, a category or an attachment, ask in the method body whether the
   user may do that with exactly this object:
   `$this->denyUnlessGranted(FaqAction::Edit, new StoredFaqInLanguage($faqId, $language))`,
   or `$this->isGranted(...)` where a refusal only hides a control or drops a row. Actions and
   subjects live in `phpMyFAQ\Security\ObjectAccess`. A stored object is `new StoredFaq($faqId)`
   (all translations), `new StoredFaqInLanguage($faqId, $language)` (one translation, as on the
   edit page and the translate route) or `new StoredAttachment($attachmentId)`. A category, and
   the place new content goes to, is a `Placement`: `Placement::in($categoryIds, $language)` when both are
   known, `Placement::inAnyLanguage($categoryIds)` when no language is involved,
   `Placement::inLanguage($language)` when no category is known yet. Both calls check the
   action's right first and then its category and language scope. Declare the action with
   `#[ChecksObject(...)]` when every successful request asks, or `#[MayCheckObject(...)]` when only
   some requests ask (or the route asks once per row). A route in an object controller, or a
   non-public route with `{faqId}`, `{categoryId}` or `{attachmentId}` in its path, that declares
   neither and is not listed in `tests/phpMyFAQ/Security/no-object-routes.txt` fails
   `tests/phpMyFAQ/Security/ObjectAccessDeclarationTest.php`. Outside the object controllers the
   test recognises an object route only by those path parameters and cannot see an id taken from
   the body or the query, so add a new controller that acts on a single FAQ, category or
   attachment to `OBJECT_CONTROLLERS` in that test. `no-object-routes.txt` holds the routes of
   the object controllers that name no single object and public read routes that follow the
   visibility rules of the model. A route that persists the whole category tree asks with
   `new WholeCategoryTree()`, which only a right without any category or language restriction
   covers. Do not read a right's scope in a controller to authorize an action.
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

### Route Parameters

Use curly braces `{param}` for route parameters:

```php
#[Route(path: '/faq/{categoryId}/{faqId}', name: 'public.faq.show', methods: ['GET'])]
#[PublicAccess]
public function show(Request $request, int $categoryId, int $faqId): Response
{
    // {categoryId} and {faqId} are injected as typed method arguments
    // ...
}
```

### Route Caching

Route caching improves performance by caching the compiled route collection, eliminating the need to scan controllers and use reflection on every request.

**Configuration via Environment Variables:**

Create a `.env` file in `phpmyfaq/` directory (copy from `.env.example`):

```env
# Enable route caching in production for ~98% performance improvement
ROUTING_CACHE_ENABLED=true

# Cache directory is automatically set to {PMF_ROOT_DIR}/cache/routes
# Only override if you need a custom location (must be an absolute path)
# ROUTING_CACHE_DIR=/custom/path/to/cache
```

**Behavior:**
- **Production**: Routes are cached to PHP files, loaded instantly on subsequent requests
- **Development/Debug Mode**: Cache is automatically disabled (DEBUG=true) for immediate route changes
- **Performance**: ~98% faster route loading (21ms → 0.45ms for 39 routes)

**Cache Management:**

The cache is automatically cleared when:
- Debug mode is enabled
- The environment variable `ROUTING_CACHE_ENABLED` is set to `false`

To manually clear the route cache, delete the cache directory:
```bash
rm -rf phpmyfaq/cache/routes
```

## UI guidelines

- Application should have a modern and clean design.
- Use Bootstrap components and utilities for layout and styling.
- Ensure the application is responsive and works well on different screen sizes.
- Follow accessibility best practices to ensure the application is usable by all users.
- Use consistent colors, fonts, and spacing throughout the application.
- Use meaningful icons and images to enhance the user experience.
- Provide clear and concise error messages and feedback to users.

## Translation and Localization

- Use the built-in translation features to support multiple languages.
- Store translation files in ./phpmyfaq/translations/ directory.
- Use UTF-8 encoding for all translation files to support special characters.
- English is the default language.
- Follow best practices for localization, such as using placeholders for dynamic content and avoiding hard-coded strings.
- Test the application in different languages to ensure proper rendering and functionality.
- Encourage community contributions for translations.
