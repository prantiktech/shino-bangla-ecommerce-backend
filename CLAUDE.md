<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

The Laravel Boost guidelines are specifically curated by Laravel maintainers for this application. These guidelines should be followed closely to ensure the best experience when building Laravel applications.

## Foundational Context

This application is a Laravel application running on PHP 8.4. You are an expert with the Laravel ecosystem. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain—don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If the user doesn't see a frontend change reflected in the UI, it could mean they need to run `npm run build`, `npm run dev`, or `composer run dev`. Ask them.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

## Replies

- Be concise in your explanations - focus on what's important rather than explaining obvious details.

=== boost rules ===

# Laravel Boost

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists (settled decisions, non-obvious traps, standing constraints). Framework and package guidelines that only apply to specific paths (testing, frontend, components) also live there, under `.ai/rules/boost` — this is not just recorded decisions, it is load-bearing guidance you have not seen inline. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

## Vite Error

- If you receive an "Illuminate\Foundation\ViteException: Unable to locate file in Vite manifest" error, you can run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== phpunit/core rules ===

# PHPUnit

- This project uses PHPUnit. Create tests with `php artisan make:test --phpunit {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/phpunit` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

</laravel-boost-guidelines>

# ecommerce-api

JSON API backend for a single online store. The frontend is a separate
TypeScript application built by another developer; nothing here renders HTML.

Read `README.md` before starting — it is current and covers setup, the endpoint
list, the authorization model, the security posture and the deployment
checklist. What follows is only what a reader of the code could get wrong.

## Settled decisions — do not re-litigate

- Sanctum **bearer tokens** now, moving to **SPA cookie sessions** once the
  frontend and API share a top-level domain. The stateful middleware is already
  wired and inert; that switch is a `.env` change, not a code change.
- **MySQL 8**. Native `php artisan serve` for development, with every setting
  environment-driven so Docker or Sail can be dropped in later. Do not propose
  containerising it.
- **Single store**, granular staff permissions via spatie/laravel-permission.

## Conventions

- **Authorize on permissions, never roles.** `permission:orders.refund`, not
  `role:admin`. Add a capability to `app/Enums/PermissionName.php` (its `page()`
  puts it on a back office screen), then re-run
  `php artisan db:seed --class=RolePermissionSeeder` — idempotent, add-only.
- **Permissions are code; roles are data.** The super admin creates roles at
  runtime through `/api/v1/roles` and assigns them to staff. `RoleName.php` holds
  only the two reserved roles (`super-admin`, `customer`) and the seeder must
  never sync any other — a deploy that re-cut a role would silently undo the
  owner's configuration. Staff hold exactly one role.
- Authenticated routes carry `['auth:sanctum', 'active']` together, always.
- Endpoints live in `routes/api/v1.php`. `routes/api.php` registers versions
  only; a breaking change means adding `v2.php`, never editing v1.
- One FormRequest and one API Resource per endpoint, under
  `app/Http/{Requests,Resources}/Api/V1/`. Resources use `whenLoaded()`.
- Errors are rendered centrally as `{message, code, request_id, errors?}`. New
  failure modes get a new case in `app/Enums/ErrorCode.php`. Existing `code`
  values are a public API the frontend branches on — add, never rename.
- **Deletes are soft** (owner's decision, 2026-09-20). Every delete endpoint sets
  `deleted_at` (`SoftDeletes`) and the record then disappears from every API
  response. Unique values must stay reusable after a delete: put the unique
  index on a `live_<column>` generated column (`case when deleted_at is null
  then <column> end`), never on the column itself, and add `->withoutTrashed()`
  / `->whereNull('deleted_at')` to `Rule::unique` / `Rule::exists`. Import
  `App\Models\Role`, never Spatie's `Role` - a query on Spatie's class returns
  deleted roles. Two exceptions erase for real: access tokens (logout, revoke
  device), and cleanup of things that were never real data (abandoned
  unverified sign-ups, unclaimed uploads, expired codes).
- **Never call `env()` outside `config/`.** Production runs `config:cache`,
  which stops `.env` from being read at all.

## Things that look redundant and are not

Every one is covered by a test, and every one was a deliberate fix. Do not
remove or simplify them without raising it first.

- `ThrottleGuestRequests` is **not** a duplicate of `throttle:api`. Laravel's
  default middleware priority runs `auth` before `throttle`, so a failed
  authentication short-circuits with a 401 and never reaches the API limiter —
  leaving protected endpoints open to unbounded token probing. The subclass
  exists solely to hold a priority slot ahead of authentication.
- Login hashes a dummy value for unknown addresses and returns an identical
  message either way: the message defeats enumeration, the wasted hash defeats
  timing. Password reset answers identically for the same reason.
- API responses default to `Cache-Control: no-store, private`; caching is opt-in.
  Symfony sets a default `Cache-Control` on everything, so testing whether the
  header merely exists would never overwrite anything.
- `X-Powered-By` is removed twice — PHP emits it at the SAPI level, so only the
  `header_remove()` call affects a real server. Invisible in tests.
- `is_active` is re-checked on every request, not only at sign-in.
- Tokens store an explicit `expires_at` so the client knows when to re-authenticate.
- **`User::permissionGuard()` instead of `config('auth.defaults.guard')`.**
  `auth:sanctum` calls `Auth::shouldUse('sanctum')`, which rewrites that config
  value for the rest of the request — so the same expression yields `web` in a
  console command and `sanctum` inside a request. Rows written during a request
  would then be invisible to every check made outside one, and the sanctum guard
  has no user provider, so Spatie's `Role::users()` resolves to `null` and any
  query built on it dies. That is also why role holders are counted straight off
  the `model_has_roles` pivot rather than through `withCount('users')`.

## Tooling

`composer lint` · `composer analyse` · `composer test` · `composer ci`.

- **Run static analysis via `composer analyse`, never `vendor/bin/phpstan` bare.**
  It passes an `--autoload-file` that Larastan needs whenever the result cache is
  warm; `phpstan/bootstrap.php` explains why. The symptom otherwise is
  `Undefined constant "Larastan\Larastan\LARAVEL_VERSION"` on every run after the
  first. PHPStan is at level 8; level 9 was tried and abandoned (~100 errors,
  almost all `config()` returning `mixed`).
- This machine's Composer appends forwarded arguments to the **first** command in
  a script and does not understand `@no_additional_args`. Hence `test` is a
  single command, so `composer test -- --filter=X` works.
- HTTP tests extend `Tests\ApiTestCase`, which seeds roles and issues real bearer
  tokens. **Call `asFreshRequest()` between requests whenever a test changes who
  the caller is or what they may do** — the test container memoizes the resolved
  user, so without it a revoked token keeps working and the test passes for the
  wrong reason.
