# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

Laravel 13 app (PHP 8.3) with a separate admin panel and a public frontend. SQLite by default, Tailwind v4 + Vite for assets.

**Product spec, status & roadmap:** see [`docs/PRODUCT.md`](docs/PRODUCT.md) — what the product is, what's built vs. TODO, and the staged plan (chat MVP → gamification → monetization).

## Commands

```bash
composer setup          # one-time: install, .env, key:gen, migrate, npm install, build
composer dev            # run everything: php serve + queue:listen + pail (logs) + vite, concurrently
composer test           # clears config, then php artisan test
php artisan test --filter=SomeTest      # single test
vendor/bin/pint         # format / lint (Laravel Pint, run before committing)
php artisan migrate --seed              # DatabaseSeeder (modes; demo accounts in local/testing only)
```

`composer dev` is the normal way to run locally — don't start `artisan serve` alone, the queue and vite are needed too. Tests use an in-memory sqlite (`phpunit.xml`), no setup required.

## Architecture

**Two auth guards, two user tables.** `web` guard → `User` model; `admin` guard → `Admin` model (separate `admins` table). They are independent — admin code always uses `auth('admin')` / `Auth::guard('admin')`, never the default guard. Guards defined in `config/auth.php`.

**Admin routes are bootstrapped separately.** `routes/admin.php` is loaded by the `then:` callback in `bootstrap/app.php` (under the `web` middleware group), not by default route loading. All admin routes are prefixed `admin` / named `admin.*`. Protected routes use the `admin.auth` middleware alias → `AdminAuthMiddleware` (redirects guests to `admin.login`, 401s for ajax/json).

**Admin model** (`app/Models/Admin.php`) has its own constants for `ROLES`, `LOGIN_METHODS`, an `enabled` flag (blocked admins can't log in), and OAuth support — `password` is nullable so Google-only admins exist without a local password. Avatar logic (`profileImageUrl`, `initials`) lives on the model; external (`http`) avatars are passed through, local ones resolve to the public disk.

**Service layer holds business logic, HTTP-free.** Controllers validate input, call a service, map the result to a response. Services live in `app/Services/...` (e.g. `Admin\AuthService`) and return a **`ValidationService`** object rather than throwing — see `app/Services/ValidationService.php`. The pattern:

```php
$result = $this->authService->attemptLogin($email, $password, $remember);
if (!$result->isSuccessfulCheck()) {
    return back()->with('error', $result->getFirstError());
}
```

`ValidationService` carries success state, errors, an HTTP status, and a bag of validated items (`addValidatedItems` / `getValidatedItem`). Use it for any multi-step check whose outcome the controller must branch on. OAuth is handled with Laravel Socialite (`google`/`github`/`facebook`).

**Global helper functions.** `app/Helpers/resources.php` is autoloaded globally (both via `composer.json` `files` and `LoadHelperFilesProvider`). Available everywhere — call directly, no import:
- `loadFiles($path)` / `auto_version()` — cache-busted public asset URL (appends `?v=<mtime>`).
- `saveFileToStorage($file, $dir)` / `deleteFile($name, $dir)` — public-disk file storage; `deleteFile` ignores `http` URLs (external avatars).
- `fullLog($throwableOrString)` — error log with stack trace.
- `resourceRoutesCallback($controller, $param, except: [])` — the admin CRUD route block, as a callback for `Route::group()`. Every admin resource uses it; see `routes/admin.php`.

**The LLM seam.** All model access goes through `App\Contracts\LlmClient` — three verbs, because the descent only ever needs three things: `streamTeachingTurn()` (streamed prose), `gradeCheckpoint()` (a **strict JSON-Schema structured output**, never parsed from prose), and `summarizeContext()`. `CHAT_PROVIDER` binds `GeminiClient` or `AnthropicClient` in `AppServiceProvider`. Schemas live in one place: `App\Services\Llm\GradingSchema`. Tests bind `Tests\Support\FakeLlmClient` — no test touches the network.

**The descent.** `DescentService` owns depth and checkpoint state and knows nothing about HTTP; `ChatStreamingService` owns the SSE wire; `MasteryService` owns the concept map and only ever moves a concept's state on **graded evidence**. A failed grading call must never cost a learner their layer.

**Two ways a layer opens.** `conversations.approach` is `guided` (teach, then ask) or `question` (pose the checkpoint cold; the lesson only if they ask). Which kind of turn is due is **derived from state** in `DescentService::turnPhase()` — a `question` subject whose current layer has no `teach`/`question` message yet — and never passed in by the browser, so "teach me this layer" is the same `subject.stream` call with no argument and nobody can skip the cold question. Being taught costs no depth. `Message::PHASE_QUESTION` is what makes a posed layer distinguishable from a taught one; both end on `**Checkpoint:**`, so `currentCheckpoint()` reads either. `state()['awaits_teaching']` is the single source for whether the lesson is still on offer — the workspace reads it from server state on every turn, never from what was rendered.

**A linked subject is surveyed before it is descended.** `Message::PHASE_SURVEY` is SQ3R's Survey step and runs only when `DescentService::awaitsSurvey()` holds — a subject with a `Source`, at depth 0, with no layer opened and no survey written. It is derived in `turnPhase()` like every other turn kind, so the browser asks for it with the same argument-less `subject.stream` call. It is deliberately **not** in `Message::OPENING_PHASES`: no checkpoint is read from it, the subject stays `exploring`, and it costs no depth — which is also the fail-safe if a model writes a `**Checkpoint:**` line anyway. The four conditions are what keep a source-backed subject that was already under way from being handed a map of ground it has walked.

**Every per-turn directive goes through `DescentPrompt::compose()`** — language, mode, source note and resurfacing note are true of the *descent*, not of one kind of turn. Add a new turn kind by adding a core directive, never by assembling the surrounding notes again.

**Rankings are aggregates of the ledger, never of live state.** `RankingService` runs one query shape over `xp_events` — six boards × three calendar windows differ only by aggregate expression and type filter, because a ledger row is dated and current state is not. `LearningRecordService` reads the same rows, so a profile number and the board it ranks on cannot drift. Standing on a board is opt-in (`users.ranked`) and is the same yes that makes `/learners/{user}` readable. `concepts.mastered_at` is stamped once and never cleared: `state` still regresses so the guide resurfaces what was fumbled, while the record keeps what was earned.

**Reward listeners are deliberately NOT queued.** `xp_events` is the evidence behind XP, the learning record and every ranking; off a queue, a stopped worker is a learner whose proven layers silently stop counting. They fire during grading, which already waits on a model round-trip. `CompactConversationContext` stays queued — it makes its own LLM call.

**The reference desk is two documents in one page.** `/methods/{slug}` explains a learning technique; the prose is written by the guide once per (method, language) and stored in `method_notes`, while the **reading list is hand-written in `config/platform.php` → `methods`** and rendered from there. A model must never be the source of a citation on a page whose claim is *go and check*, so the prompt forbids producing one. `MethodLibrary` adds no fourth verb to `LlmClient` — an entry is prose from a prompt, so it drains `streamTeachingTurn`. Deleting a `method_notes` row is how you regenerate one. A method slug that matches a **learning-mode slug** (`socratic`) is what puts the "What is …?" link on the mode chip; that is the entire mapping.

**Deep-work mode retracts, it never blurs.** `body.is-focus` pulls the subject rail off-screen (`translate`, plus a delayed `visibility: hidden` so it also leaves the tab order) and gives its gutter back to `.dth-shell`; the depth rail on the right only dims, because navigation is periphery and context is not. Escape leaves the mode — a control that hides the way back to itself needs one. Tailwind v4 moves elements with the `translate` property, not `transform`: overriding one with the other silently does nothing.

`DescentService::open()` is the entry point for the composer: a URL in the prompt is fetched by `SourceFetcher` and stored as the subject's `Source`, and `DescentPrompt::sourceNote()` grounds every teaching turn in it. `SourceFetcher` is the app's only fetch of a visitor-supplied URL — **it resolves and range-checks every host, including each redirect hop, before a socket opens.** Never loosen that: the URL comes from a visitor and the fetch runs inside the network.

**SSE events are `stage` / `token` / `done` / `error`.** The `stage` frames are *real* — each is emitted at the moment that work happens and carries the numbers behind it, so the thinking panel is a log, not a spinner. Never emit one on a timer or for work that didn't occur.

**The API is the web's rules on a second transport.** `routes/api.php`, served under `/api/v1` (`apiPrefix` in `bootstrap/app.php`), is for our own apps. `VerifyApiToken` is prepended to the `api` group, so every request must carry the shared `Dth-Token` header (`platform.api.token` ← `API_DTH_TOKEN`) before throttling, binding or authentication run; it compares with `hash_equals` and **fails closed** — 503 while the secret is unset. A learner is a Sanctum bearer token (`auth:sanctum`, the mobile flow: credentials or a Google **ID** token for a token named after `device_name`); `AppServiceProvider` refuses any token whose owner is not an enabled `User`, so blocking a learner signs their apps out on the next request, and `ProfileService::changePassword()` revokes every other token. `App\Http\Controllers\Api` reuses the web's form requests (`App\Http\Requests`, extended in `Requests\Api` only by `device_name`), policies (`ConversationPolicy`, `SubjectFolderPolicy` — the owner, or a 404) and services. `AuthService` decides *who* the learner is and never signs anyone in: the web controller starts a session, the API issues a token. Responses are Eloquent API Resources in `{data}` with real status codes; errors are Laravel's own `{message, errors}`; `ValidationService::orAbort()` turns a failed service check into its status. An error body is the production one in every environment: the `respond()` hook in `bootstrap/app.php` replaces the debug renderer's class, file, line and trace whatever `APP_DEBUG` says, and the failure is still reported to the log. A guest cannot descend over the API — their subjects live in the web session. `GoogleIdTokenVerifier` checks an app's ID token locally against Google's published keys and `services.google.client_id`; never accept a Google *access* token, which does not say which app it was issued to.

**Subject, not hole.** The model stays `Conversation` (that's what it is at the data layer); everything a learner sees says **subject**. Routes are `subjects.*` (the library: `/subjects`, `/subjects/organization`) and `subject.*` (one subject: show / stream / checkpoint / approach / share / file); the boards are `rankings.index` and one learner's public record is `learners.show`. Progression words are fixed: **Layer NN**, *Descend* / *Go deeper*, *Prove it*, "Depth reached: Layer X of Y", "N-day descent", "Your deepest dive". The two ways a layer opens are **Teach me first** and **Question me first** — never "test", never "quiz". A layer count always comes from `Conversation::layersCleared()`, which adds back the layer a completed subject stops counting.

**The app shell.** `<x-frontend.layout shell>` wraps a page in the persistent subject rail (`components/frontend/sidebar`); its data comes from `AppServiceProvider::composeSidebar()`, not from controllers. Which view the rail shows travels in the **unencrypted `dth_subject_view` cookie** (excepted in `bootstrap/app.php`) so the folder tree is only queried when it is on screen. `SubjectLibraryService` cursor-paginates the library; `subjects.index` returns just the rows partial when asked for `fragment=1`, which is how search and infinite scroll reuse one renderer. `SubjectFolderService` guards the two tree invariants: no folder inside its own subtree, and the depth cap from `platform.subjects.max_folder_depth`. Below `lg` the rail is a drawer, and a closed one also gets a delayed `visibility: hidden` (custom.css, "The subject rail") so it leaves the tab order. Below `sm` the top bar has no room for `<x-frontend.lang-switch>`: the rail carries it on app-shell pages and the footer everywhere else — `LocaleTest` pins the rail's.

**Drag-and-drop is an enhancement, never an implementation.** Every mutation on the organiser is a real form post to a real route; `subjects.js` fills in forms the server rendered rather than inventing endpoints, so the whole surface works with JavaScript off.

**User-facing strings are localized.** Controller flash messages and admin UI text come from `lang/en/admin/backend.php` (backend/messages) and `lang/en/admin/frontend.php` (UI labels). Convention: `__('admin/backend.auth.invalid-credentials')`. Add new strings here, don't hardcode.

**Two languages, two layers.** The *interface* language is negotiated per request by `SetLocale` (session → one-year cookie → `Accept-Language`) from the registry in `config/platform.php` → `locales`; `admin*` is excepted and stays English. Adding a language is one registry entry plus a `lang/{code}` directory — `<x-frontend.lang-switch>` and the RO validation `attributes` follow automatically. Admin-managed copy (learning modes) resolves through `LearningMode::label()`: only non-default locales carry `frontend.modes.*` keys, so English keeps following the database.

The *teaching* language is separate and lives on the subject (`conversations.locale`, set from the locale at `open()`). `DescentPrompt::languageNote()` re-sends `[LANGUAGE] …` every turn — in the message list, never the frozen system prompt — because a model drifts back to the language of its instructions after a few layers, and `GradingRequest::$language` carries the same to the verdict. The guide is told to follow the learner over the directive if they write in something else, and that `**Checkpoint:**` never translates: `DescentService::currentCheckpoint()` and `markdown.js` both match that literal string. `tests/Feature/LocaleTest.php` asserts key parity and placeholder parity across locales — a missing key silently renders the English string, so it can't be left to review.

**Flash + tab convention.** Controllers redirect with `->with('success', ...)` / `->with('error', ...)` (rendered by `<x-admin.flash>`). The profile page is tabbed — controllers `session()->flash('active_profile_tab', 'profile'|'password'|'support')` so the right tab reopens after a redirect.

**App-specific config in `config/platform.php`** — support inbox email and the allowed `support_topics` list (validated against in `ProfileController`), plus `locales` (the language registry), `chat`, `mastery`, `subjects` (page sizes, folder depth cap), `sources` (fetch timeout, byte cap, redirect cap, words that reach the prompt), `rewards` (what each ledger entry is worth) and `ranking` (page size, cache TTL). Put app-level settings here, not in framework config files. Every key here is read by something — if a value stops being read, delete it rather than leaving config that documents behaviour the code doesn't have.

**Views** are Blade-component based: `resources/views/components/admin/*` (admin layout/topbar/sidebar/ui) and `components/frontend/*` (frontend layout, sidebar, navbar, footer, depth-rail, subject-link, subject-status, mode-picker, approach-picker, rank-badge, markdown…). Admin and frontend have distinct layouts. Row and tree markup lives in Blade partials (`frontend/subjects/partials/*`, `frontend/rankings/partials/*`) that are reused verbatim by the fragment endpoints — if you find yourself writing markup in JS, the partial is the answer.

**Never mix `@php(...)` and `@php … @endphp` in one Blade file.** Blade extracts raw PHP blocks with a non-greedy `@php(.*?)@endphp`, so an inline `@php(...)` *before* a block form swallows everything between them into one PHP block — every directive and `{{ }}` in between stops compiling, and the file dies with a parse error far from the cause. Pick one form per file.

**Motion tokens, not magic numbers.** `resources/css/app.css` defines `--motion-instant|feedback|state|panel|milestone|ambient` and four easings, named for the job. Use those (`duration-(--motion-state)`) rather than arbitrary ms values. The rule the frontend is built on: *motion must explain state, direction, hierarchy, progress or causality* — if an animation answers none of those, it doesn't ship. The learning session is deliberately quieter than the landing page; ambient movement suspends under `body.is-studying`.

## Conventions

- Controllers are thin: validate → service → response. Push branching logic into a service returning `ValidationService`. Validation rules live in form requests (`App\Http\Requests`), shared by the web and the API — never a rule array in a controller that the other transport would have to copy.
- Reach for the global helpers and the localized `__()` strings before writing new utilities or inline text. `tests/Feature/LangKeyTest.php` fails the build if a raw key reaches a page.
- Never convey state by colour alone — every status token also carries an icon and a label.
- Text inputs are `text-base/5 sm:text-sm`, never a bare `text-sm`: iOS zooms into any field under 16px on focus, and the `/5` keeps the box its desktop height.
- A grid holding no-wrap content (chip strips, `truncate` titles) needs an explicit `grid-cols-1` below its first breakpoint — the implicit `auto` column grows to that content's min-content and the whole page scrolls sideways.
- Material Symbols only obey Tailwind because `public/css/frontend/custom.css` hands `font-size`/`display` back to the cascade layers (`revert-layer`); Google's stylesheet sets both un-layered. The admin has no such rule, so its icons still render at 24px.
- The first real admin comes from `AdminSeeder` (`php artisan db:seed --class=AdminSeeder`), reading `ADMIN_EMAIL` / `ADMIN_PASSWORD` through `platform.admin`; it refuses to run without a password and never touches an existing admin. `DatabaseSeeder`'s demo accounts (`test@example.com`, admin `admin@example.com` / `password`) are created in `local` and `testing` only. `LearningModeSeeder` is idempotent and seeds the six teaching modes.

===

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.4. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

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

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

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

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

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
