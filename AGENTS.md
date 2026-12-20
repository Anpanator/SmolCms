# SmolCms Agent Guide

## Working Rules

- Keep responses brief. PHP requires `>=8.6`; every PHP file uses `declare(strict_types=1);`. Extensions: `pdo`, `mbstring`, `pdo_sqlite`, `gd`, `ctype`.
- Never write to `/tmp`; use `~/tmp` for scratch files instead.
- Express nested or chained data transformations as PHP 8.6 `|>` pipelines using first-class callables or partial application (`?`/`...`) instead of wrapper arrow functions; do not force pipes for single calls, object construction, or side effects.
- Never use `@` to suppress warnings/notices or rely on deprecated functionality.
- All database access goes through an `EntityService` subclass. Add or extend `QueryCriteria` methods instead of raw SQL/PDO in controllers, services, or CLI code; only the `EntityService` base and CLI DDL executors (`--init-db`, migrations) are exceptions.
- Tests must have no failures, errors, warnings, notices, risky tests, or skips. Prefer `#[Mock(...)]`/`#[Stub(...)]` over hand-built doubles.
- Frontend stays plain ES-module JavaScript/CSS under `public/`: no framework, Node.js, or build step.
- Every change needs backend tests under `tests/` and, for frontend modules, a matching `tests/frontend/*.test.js`. Run tests after every code change.
- Document significant behaviour in `README.adoc` and `docs/`; keep it brief and conceptual, not a code mirror.

## Work Tracking

- Work lives only on the SmolCms board (project ID `8`, prefix `SMC`) via the `smolcms` task tools. Never recreate task lists in `.md`/`.adoc` files.
- No work without a task: use its description, custom fields, and dependencies as the specification. States: `Refinement` (not ready), `TODO` (ready), `WIP`, `QA`, `Done`, `Rejected`.
- A task is `Done` only after its changes are committed and pushed. Commit subjects start with the task ID, e.g. `SMC-42 Rework the task panel field layout`.
- Priorities are `1` (highest) to `10` (lowest). Dependencies must be `Done` before a task enters `WIP`.
- Structured metadata belongs in the board fields `Type`, `Area`, and `Reference`; put everything else in the description. When research is split across subagents, each creates its own board task and reports the `SMC-<n>` ID.
- SmolCms task comments can be decision comments; see the smolcms comment tools for details.

## Work Mode

- Main agent: orchestrator only; move tasks to `TODO` and delegate to subagents, nothing else.
- Implementation subagent: move the task from `TODO` to `WIP`, implement, commit, and move it to `QA`; push changes once done.
- Independent review subagent: review the changes. When issues are found, post them as a task comment and move the task back to `TODO`; when the review passes with no issues, move the task to `Done`. `QA` is a handoff to review, not a resting state after a passing review. Its STOP message states only whether further work is needed, without duplicating the comment.
- Main agent resumes the implementation subagent when needed; the implementation subagent reads the review comment itself and acts on it.
- Main agent: do not send updates or resumes to subagents when there is no real update. Wait for the subagent to message the orchestrator or its STOP message; resume only with a real update, decision, or review finding.
- Limit review/implementation loops to 5; after that, post an owner decision comment and stop work.

## Commands

- `composer install` installs the dependencies pinned by the tracked `composer.lock`; `vendor/` is ignored.
- `vendor/bin/phpunit` runs the PHP suite and the headless-Chromium frontend suite. Chromium must be installed or `CHROMIUM_BINARY` set. Focus with `--filter TestName`, a test path, or `FRONTEND_MODULE=<module>`.
- `php src/app.php --help` lists CLI commands. Important ones: `--generate-migration "<description>"`, `--migrations [--noconfirm]`, `--init-db [--reset] [--noconfirm]`, `--backup [<file>]`, `--restore <file>`, `--process-images [<batch-size>]`, `--worker [<batch-size>]`.
- `--init-db` only initializes an empty database (or rebuilds with `--reset`, which is destructive); migrations upgrade existing databases in filename order and are recorded in the `migration` ledger.
- After changing request validation attributes run `php src/app.php --generate-validation-contract` (test-enforced). After changing project routes/requests or the HTML shell scripts run `--generate-openapi` / `--generate-js-integrity`; the Docker build regenerates both.
- No build/lint/typecheck pipeline exists; `phpunit.xml` is the verification config. `./deploy.sh` builds the `dev` image with rootless Docker and replaces `smolcms-dev`; logs land in `~/SmolCms/logs/`. Build without deploying with `DOCKER_CONTEXT=rootless docker build --file docker/Dockerfile --target dev --tag smolcms:dev .`.
- Deployment-specific values (keys, origins, ports, whitelists, limits, `APP_TIMEZONE`) belong in git-ignored `config.local.php`; do not edit tracked config for one deployment.
- Re-deploy and smoke test the running app whenever container behaviour changes. `README.adoc` has examples, but trust `composer.json`, `phpunit.xml`, and executable code when docs disagree.

## Architecture

- `src/app.php` loads constants/config/autoloading, builds `ServiceBuilder` from `CoreServiceConfiguration`/`ServiceRegistry`, calls `ApplicationCore::init()`, then handles CLI or CGI. There is no framework; class-typed constructor dependencies autowire. Builtin, untyped, multiple-instance, or variadic dependencies need positional `Service` entries in `CoreServiceConfiguration`.
- The backend is a JSON API plus one HTML shell. SPA page routes serve the shell; successful JSON responses use `JsonResponse` (`null` data → empty body), and framework error responses have empty bodies with status-code-based client messages.
- Pre-controller order is same-origin, authorization, request mapping, validation. `AuthorizationPreControllerAction` resolves cookie or (opt-in via `#[Authenticated(..., apiEnabled: true)]`) Bearer identity into `RequestIdentityService`. API-key-only requests never write session data or emit a session cookie. Controllers read the actor from `RequestIdentityService`; `SessionService` owns login/logout/session-page state.
- Session-authenticated unsafe requests need `Sec-Fetch-Site: same-origin` or the fallback `X-CSRF-Token` from `GET /api/session`; API-key requests are exempt.
- Audit entries are written by the domain service inside the row-change transaction with an explicit actor id. `AuditLogService` is write-only; `AuditLogQueryService` serves reads. Controllers must not write audit entries.
- Session resume validates and reads through one cached lookup; unchanged sessions skip writes; activity timestamps refresh at most every five minutes and GC tolerates that lag. Preserve role-change refresh, session-ID rotation, and CSRF behaviour.
- Route application file access through `FileSystemAccessService` (`FS_APP_LEVEL_WHITELIST` for web, named `cli` instance with `FS_CLI_LEVEL_WHITELIST` for backup/restore/locks). Paths are realpath-checked and reject trailing separators/symlink escapes. Do not add raw filesystem calls; known exceptions are bootstrap config, `php://input`, SAPI upload checks, and containment checks. Image files are content-addressed; filesystem effects are not transactional, so image mutation paths serialize under the SQLite write lock, encode outside it, and recheck references before unlinking.
- Runtime PDO is SQLite at `private/db/smolcms.sq3`. `private/init/init_sqlite.sql` is the authoritative consolidated schema and seed data and the only source of `user`/`session`/`migration`; `private/init/init.sql` is a MySQL 8/InnoDB reference init script for the same schema and seed data (not a runtime driver; `--init-db` stays SQLite-only). Historical migrations were consolidated into the init scripts and deleted from `private/sql` (keep `.gitkeep`); `--init-db` records any migration files present (normally none, leaving an empty ledger), and `--migrations` applies pending forward upgrades in filename order with checksum protection. Do not edit applied checksum-protected files.
- `EntityAttributeProcessor` is the single entity metadata cache. `QueryCriteria` uses named `connector`/`type` entries (the old `KEY_AND`/`KEY_OR` constants are intentionally gone), validates parameter replacement, and pagination emits `LIMIT <limit> OFFSET <offset>` (offset-only uses `LIMIT -1`). SQLite reports every constraint as SQLSTATE 23000/driver 19, so unique detection additionally requires the stable `UNIQUE constraint failed`/`PRIMARY KEY constraint failed` message; pre-check FK parents inside write transactions.
- Server routes live in `RoutingConfiguration`/`RouteEnum`; handler placeholders must match argument names and every handler takes a `Request`/`ValidatedRequest` named `$request`. Keep `public/js/main.js` page routes, `public/js/routes.js` constants, module API URLs, and `public/js/nav.js` aligned when adding pages.
- Request classes are pure data; validation rules are attributes. Attributes receive a `ValidationContext` plus `ServiceResolver`, so they may compare siblings or resolve services. Never catch a service `InvalidArgumentException` in a controller to make a 400; add a validation attribute instead.
- The SPA is vanilla ES modules: `main.js`, `api.js` (`ApiError` carries status), `router.js`, `session.js`, `nav.js`, `quickTags.js`, and `views/`. `public/js/validationContract.js` is generated and must match backend limits.

## Tests

- Test classes extend `SimpleTestCase` or `FunctionalTestCase`, not PHPUnit `TestCase`. Always call `parent::setUp()`; `#[Mock]`/`#[Stub]` properties are typed `Type|MockObject`.
- `FunctionalTestCase` uses `sqlite::memory:`, reloads the schema for every test method, replaces `ContextService`, allows `#[Autowire]`, and exposes `simulateRequest()`. Call `parent::setUpBeforeClass()` before `registerTestServices(...)`.
- Build fixtures through entity services and shared helpers: `UserFixtureTrait`, `ProjectTaskFixtureTrait`, `ImageTestUtils`, `FileSystemTestUtils`, and `IdTestUtils::requireId()`. Raw SQL is only for schema/DDL, CLI migration/backup tests, SQLite trigger fault injection, and concurrency tests that intentionally bypass services.
- `RequestFactory` exposes `setBodyReader()`/`setHeaderReader()` seams; never define process-wide namespaced function shims such as `getallheaders()`.
- Keep test files under `private/init`, `private/sql`, or `private/upload`. Upload functional tests must stub `ImageUploadValidator` because `is_uploaded_file()` fails outside real uploads.
- `FunctionalTestCase::loginUser($loginName, $displayName)` creates a `NOVICE` user (password `secure-password-123`) and logs in via `POST /login`; call it per test.
- `TestLogFiles` owns the run-scoped scratch logs under `private/init/test-logs/`; log assertions must read those paths, and tests must never append to `private/logs/`. Extra service graphs in a test must override `LoggingService` with the same paths.
- The frontend suite is dependency-free JS run by `tests/frontend/runner.html` in headless Chromium; `tests/Frontend/FrontendTest.php` exposes one filterable PHPUnit test per module. Register every module in `runner.html` with its import and `data-test-module` block; `FrontendModuleRegistrationTest` enforces parity. Skips are forbidden.
- `phpunit.xml` enables `failOnAllIssues`, strict output/coverage checks, and `executionOrder="defects"`; tests must not depend on order or use `@depends`. Stray output and deprecations fail the suite.
- Besides automated tests, deploy with `./deploy.sh` and smoke test the deployed app before calling work done.
