# AGENTS.md - aMount

Context file for AI coding agents. Package `elcreator/amount`, namespace `Elcreator\aMount\` -> `src/`, PHP 8.3+,
an **Evolution CMS 3.5+** plugin (`evolutioncms-plugin`). `docs/DESIGN.md` is the authoritative contract (hard security
rules, service APIs); `README.md` is the user-facing view. Read both before changing behaviour. `docs/DESIGN.md` and
`docs/ROADMAP.md` are the maintainer's working notes, kept outside git (`.gitignore` tracks only the user docs in
`docs/`); when they are absent, the code, its docblocks and this
file are what you have.

## What it is

A manager mounts remote storage (any Flysystem adapter), picks site folders ("rules") and files are uploaded in the
background, optionally deleted locally (`mode=move`), fetched back later, and kept reachable at their old URL when public.
Everything is bounded by what the manager may see in the file manager.

## Layout

```
config/aMount.php            merged under cms.settings.aMount
database/migrations/         tables amount_mounts|mount_groups|rules|files|runs|state; permissions amount, amount_manage
lang/en/global.php           the only locale edited by hand; other locales are produced by a translator afterwards
views/                       page.blade.php + partials (UI), denied.blade.php
src/aMountServiceProvider    register(): config + task type. boot(): migrations/lang/views, commands, scheduler, events, MCP, module
src/Http/routes.php          the route contract (relative to the module group; `mgr` middleware already applied)
src/Http/Controllers/        thin: request -> one service call -> JSON. Base Controller: respond()/fail()/ok()/presentRun()
src/Services/                Actor, Mounts, Rules, Files, Runs, Syncer, Transfer, Delivery, Serve, ServerConfig, AmountException
src/Queue/                   Dispatcher, SystemQueue (CMS task queue), STaskQueue (sTask)
src/Console/                 SyncHandler, DriverInstallHandler (task handlers), TickCommand, ServerCommand, DriversCommand, DemoCommand
src/Workers/SyncWorker       sTask worker (file guarded: only loads when sTask exists)
src/Listeners/               NotFound (OnPageNotFound), Cleanup (OnManagerDeleteUser)
src/Drivers/                 one class per Flysystem adapter; Drivers::all()
src/Cloud/                   Apps, OAuth, Grants: connecting Google Drive, OneDrive and Dropbox without keys
src/Support/                 Config, Paths, Principal, Scope, Crypt, Lang, ProgressStream
src/Mcp/                     optional eMCP tools (soft dependency)
tests/                       Pest, in-memory SQLite built by the package's real migrations
ci/ .github/                 builds a full CMS with the plugin inside (Docker), smoke tests, zip
```

## Facts and traps

- **Permission boundary = `Support\Scope`**, built from `Support\Principal::forUser($id)` which reads the DB, never
  `$_SESSION` (the worker has none). The UI folder picker, `/local/check`, rule validation and the per-file check in the
  worker all use it. Never add a second implementation of "may this user see this path".
- **What PHP itself may do on disk is `Support\Disk`** (`readable()`/`writable()`), apart from what the manager may
  (`Scope`). Transfers ask it up front (`Transfer::destination()`, `Delivery::deliver()`) and per file in the worker,
  always after the `Scope` check. Tests run as root, where every chmod passes: fake it with `Disk::$probe`.
  Folders are made only by `Disk::makeFolder()` (mode from the CMS settings, the umask undone, the parent's group bits
  kept), in the site through `Services\SiteFolder`.
- **Listing a remote folder = `Services\RemoteTree`**, never `listContents()` with path arithmetic: stores return the
  folder itself, neighbours of a bare prefix, markers as files and paths with the server's prefix. Where an adapter
  hides a refusal or an empty folder, a subclass in `src/Drivers/Adapters/` corrects it: a listing must throw rather than
  look empty, or a fetch reports success with files missing. `Driver::listsWholeTree()/isFolderMarker()/exports()` carry
  the differences. `AdapterListingTest` skips the stores whose package is absent, so in CI only SFTP runs; install the
  others in the test core when changing them.
- **Failures go to the CMS event log through `Support\EventLog`**: once per run, when the final state is written
  (`Runs::advance()` returned true). The text is HTML there and quotes remote names, so it is escaped. Reasons pass
  `Support\Reason::of()` (no stack traces, no server paths) and `Mounts::redact()`. `SyncHandler` throws for a failed
  run, after which the CMS task is `failed` too. A download where everything was already here is `done`.
- **`/local/check` must not reveal existence outside the manager's root**: it runs `denyFile()` (no filesystem probing)
  first, and only then asks whether the path exists.
- **A stranger's personal mount is "not found", never "forbidden"** (and not even an administrator opens it);
  `Mounts::find()` enforces it, controllers must always go through it.
- **Storage drivers are optional packages**: `require` holds only `league/flysystem` and
  `league/flysystem-local`; every other driver's package is in `suggest`, with its minimum version
  in `conflict` (SFTP `<3.36` would break host-key pinning). Builds (tests, demo, zip, images)
  add `PLUGIN_EXTRAS` from `ci/plugin.env`, so tests may use the S3/SFTP/WebDAV classes; code may
  not assume them outside their driver (`Driver::available()`). `PackagesTest` keeps this in sync.
- **Installing a driver** (DESIGN rule 11): `amount:drivers --install=<ids>` from a shell; from the page, only an
  administrator, through the CMS task queue (`DriverInstaller` queues `amount.driver_install` via the core's
  `createTaskFromStoreRequest()`, `DriverInstallHandler` delegates to `ConsoleInstallFlowService`). Never run Composer
  in a request, and never take a package name from a request: packages come from `Driver::packages()`.
- **Where a mount connects** (DESIGN rule 10): `Driver::filesystem()` is fail-closed - without
  `_trusted` (set by `Mount::filesystem()` from `Mount::trusted()`) local/zip refuse and every
  `destinations()` entry must resolve public. A driver gaining a host/URL field must list it in
  `destinations()`. Tests: `amountMount()` records an administrator as `configured_by`, and
  `Destination::$resolver` is faked (`amountFakeResolver()`), so no test does DNS.
- **Secrets**: `Mounts::present()` masks them; `update()` keeps the stored value for a blank field. Controllers whitelist
  input keys and reject non-scalar values where scalars belong (`Controller::text()/flag()/listOf()/ids()`).
- **Task type is registered in `register()`**, not `boot()`: the consumer (`system:task-worker`) is a CLI process with
  no routes or manager. `mode = concurrent` on purpose (never block site updates). Guarded against double registration
  and a core without `SystemTaskRegistry`.
- **Scheduler**: `amount:tick` is added in `afterResolving(Schedule::class)` like the core's own tasks; the callback
  runs on every resolution, hence the "already scheduled" guard. `STaskQueue::ensureRegistered()` and
  `syncConfigMounts()` touch the DB, so they run only in console/manager requests, never on the front end.
- **`registerRoutingModule` refuses outside the backend**, so the routes exist only in the manager. The prefix is a hash
  of the module name: the page receives `baseUrl` and builds every URL from it; nothing may hardcode a module path.
- **CSRF**: every state change is a POST (also "delete"). The page gets `csrf_token` from `/bootstrap` and sends it as
  `X-CSRF-TOKEN`. `Controller::csrfToken()` returns '' when there is no session instead of throwing.
- **Never call `response()` in a controller**: the CMS defines its own helper that needs a booted container (null in
  tests). Use `new JsonResponse(...)`.
- **Translations outside a request**: use `Support\Lang::get($key, $replace)` (`AmountException::text()` wraps it). It
  falls back to the English file when the translator is missing or only echoes the key. Plain `__()` in a worker, a
  console command or a unit test breaks on an unbooted container. A test failure that once looked like
  "403 expected, 422 got" in `DeliveryTest` came from this class of problem.
- **Dynamic lang keys**: driver fields use `aMount::global.f_<field>` and `h_*`, drivers `driver_<id>_desc`; the
  translation test checks them against the drivers themselves. Add a key whenever a driver gains a field.
- **Backslashes**: never write a class name containing `\a` through a double-quoted shell/Python string (it becomes a
  BEL character). Use the editor tools. `composer.json` once shipped with invalid JSON for this reason.
- **No queued DB restore**: the CMS forbids it. A downloaded backup is restored by the CMS Backup manager.
- **Web-server rules** are generated by `Services\ServerConfig` (nginx include, Apache `# BEGIN aMount` block in
  `.htaccess`, nothing for FrankenPHP). `refresh()` only maintains what an administrator already applied.

- **My computer (`src/Computer/`, driver `ai-computer`)**: the other half of LendSpare's
  shared folders (lendspare.com, `Gateway::DEFAULT_URL`; they moved there from ai.artur.work, whose
  `docs/features/29-computer-files.md` describes the protocol). The driver id stays `ai-computer`:
  saved mounts name it. `Seal` must stay byte-identical to the
  daemon's `files_crypto.go`: `tests/fixtures/files-vector.json` is a copy of the daemon's
  `testdata/files-vector.json` - when one changes, copy it. The gateway keeps only a session's
  **latest** answer: never depend on an interim one ("asking", "ready"). Writes are atomic on
  the computer, so `Driver::writesAtomically()` stops the syncer from deleting after a refused
  write (that would delete the person's newer file). Conflict policy: `on_conflict` on rules and
  on download runs (`Transfer::STRATEGIES`: also `overwrite` and `rename`; `null` refuses up front with `NamesTaken`),
  decided per file in `Transfer::destination()`, with `TransferConflict` for the deliberate
  "not written" (kept, name not allowed, case twin, quota) - always in the per-file result.
  `Operations::conflictPolicy()` (deliver) and `siteConflictPolicy()` (fetch, recall) tie MCP calls to eMCP's `CallPermissions::destructiveAllowed()`.
  `LocalMailbox` is the only public endpoint aMount answers besides served files: tokens are
  random, live only while this site's own transfer holds them, and anything else is 404.
  The other public stop is `ConnectReturn` (`/amount/lendspare-return`): the way back from
  LendSpare's "Connect a site" page (`Computer\Connect`, PKCE), registered even with serving
  off. It only forwards `code/state/error` to the manager callback path (never a URL from the
  query); the callback proves the state and trades the code. The key is per manager
  (`ConnectedKey`, encrypted in `amount_state`) and sits between a mount's own key and the
  configured one in `KeySource`; `Mount::filesystem()` passes the owner, else `configuredBy()`.
- **Going on with an interrupted transfer** (`Services\ComputerTransfer`, `Services\Patience`, `Computer\Part`,
  `Computer\SourceRev`): only for the computer driver, whose filesystem is a `ComputerFilesystem`. Chunk numbers of a session
  start at 0 while the seal uses the block's number in the file; `offset` is whole blocks and never past the last block's start.
  Everything new is optional in the sealed JSON: no `offset` in an answer = an older program, no going on. A part holds only
  blocks that `fsync` confirmed, with their checksum, and is kept only after a broken connection (`Patience::transient()`):
  every other failure drops it. `Run::WAITING` is an active status without a worker: `reapStale()` leaves it alone,
  `wakeWaiting()` queues it, `retryNow()` when a person asks, `computerAnswered()` when a test, a count or another run of the mount succeeded. Progress is the growth of the confirmed offset of one version, never bytes moved.
  ProgressStream cannot be used there: a filtered stream does not seek reliably.

- **Cloud drives without keys (`src/Cloud/`)**: `Apps` holds what an administrator sets up once (OAuth
  clients, Google service accounts with `access` admins|user|all; configuration wins over the page), `OAuth` is the
  code flow with PKCE, `Grants` keeps what a manager allowed until the mount is saved. The way back is
  `/amount/connect-return` (`ConnectReturn`): fixed and without a query, because providers match it exactly; the
  callback path travels in `state`. A driver with "Connect" uses the trait `ConnectsWithApp`. `hidden` fields
  (`robot`, `granted_for`, `granted_access`, `folder_id`) are filled by `Driver::prepare()` and ignored in requests.
  `default` of a field is what an *old* mount without it means (whole drive, own token) - never change it;
  `fresh` is what a new form starts with. `robotKey()` is asked on every connection, with the owner's id.
- **Refresh tokens rotate (Microsoft)**: `OAuthToken` keeps the newest in `amount_state` (`Support\Vault`) under a hash of the
  one the mount was saved with, so it works for config mounts and drafts too. Nothing writes to the mount.

## HTTP contract (JSON)

`{ok:true, ...}` or `{ok:false, error, message[, errors, candidates]}` with the refusal's HTTP status
(403 forbidden, 404 not found, 409 ambiguous/refused, 422 invalid with `errors` field => message, 502 store failure).
`GET /bootstrap` returns `drivers, driver_installs (unfinished installs by driver id, administrators only), mounts, foreign_mounts, rules, presets, runs, queue, server (administrators only, else
null), cloud{connect,robot,robot_shared,granted}, flags{may_manage,is_admin,may_install_drivers,use_udperms,serve_enabled}, user_id, groups (administrators only), limits, csrf_token`.
Runs are presented by `Controller::presentRun()`.

## Tests

The suite borrows an Evolution core's autoloader (no vendor dir here):

```
EVO_CORE_PATH_TEST=<core with dev deps> php $EVO_CORE_PATH_TEST/vendor/pestphp/pest/bin/pest --no-coverage
```

Never run composer in the CMS checkout. Helpers (`amountUser`, `amountMount`, `amountRule`, `amountSync`...) are in
`tests/helpers.php`; `tests/bootstrap.php` stubs `evo()` (`AmountTestCore::$loginUserId` is the manager session for
controller tests). Use the `local` driver for anything that moves bytes. `ControllerImportsTest` reads controller source
for un-imported classes; `TranslationsTest` checks every `aMount::global.*` key used under `src/` and `views/`.

## Conventions

English everywhere in code; docblocks say *why*; no commented-out code; `evo()` not `$modx`; user-visible strings go
through `aMount::global.*` and only `lang/en/global.php` is edited during implementation.
