# Frontend test runner

`runner.html` loads one `*.test.js` module per script block and executes every
exported function whose name starts with `test` in headless Chromium. Importing
a test module has no side effects; the runner itself owns the fixture.

Each test module is declared twice in `runner.html`: an import and a
`data-test-module` registration block. `FrontendModuleRegistrationTest` fails
when a `tests/frontend/*.test.js` file is missing from either place, when the
runner imports a file that does not exist, or when the import and registration
names disagree. Add both lines in filename order when adding a module.

The runner writes structured results into `#test-results`, including totals and
failures for every module. Uncaught errors, unhandled rejections, navigation
leaks, and `console.error`/`console.assert` failures are recorded in the same
results format. `tests/Browser/FrontendTest.php` runs the page through
`FrontendRunner`, which keeps the fast `--dump-dom` path but captures Chromium
stderr, exit status, timeout, and runtime diagnostics; it filters noisy
Chromium/dbus warnings. `tests/Browser/FrontendTest.php` exposes one PHPUnit
test per module (`testFrontendModule` with the module name as data set), so a
failure names the module and can be selected:

```bash
vendor/bin/phpunit --filter 'FrontendTest::testFrontendModule.*tagList'
```

That selection still executes the whole default browser run. The default
`FrontendTest` run splits modules into four parallel Chromium shards by test file
size and merges their totals, failures, and diagnostics; results remain
order-independent because each module owns its fixture teardown. To run only one
module in Chromium, set `FRONTEND_MODULE`:

```bash
FRONTEND_MODULE=tagList vendor/bin/phpunit --filter FrontendTest
```

`FRONTEND_MODULE` uses one browser process for the selected module.

The runner closes any open modals and clears the fixture, body children and
document attributes between tests, so tests stay order-independent.

## CDP coverage and Chromium quirks

The fast `runner.html` path covers synthetic events only. For trusted input,
evaluation, console/runtime events, or browser automation from PHPUnit, use the
test-only `ChromiumBrowser` helper in `tests/TestUtils/Chromium/` (see
`docs/testing.adoc` for usage and cleanup); do not add another browser
automation framework. The `frontend` PHPUnit test suite (`tests/Browser`) shares
one `SharedChromiumBrowser` opened by `FrontendBrowserExtension` at the start of
the group and closed after it; fixture test classes use
`SharedChromiumBrowserTrait` and close created pages after each test with
`closePages()`. `SharedChromiumBrowser::cleanupPages()` also resets clipboard
permissions and buffered CDP events between tests. Standalone helpers close
their own browser in `finally`. Targeted suites load dedicated fixture pages
from `fixtures/`; for example `fixtures/trustedInput.html` backs
`tests/Browser/TrustedInputTest.php` (trusted WYSIWYG typing, selection and
clipboard; hotkeys and modals; board drag/drop; file selection; and
mouse/wheel/touch/focus interactions) without joining the `runner.html` module
list.

The helper uses `--remote-debugging-pipe`. When working with raw CDP directly
or extending the helper, keep these verified headless Chromium behaviours in
mind:

- **WebSocket/HTTP transport:** a raw WebSocket handshake must omit `Origin`
  (Chromium rejects it with HTTP 403 unless `--remote-allow-origins` allows the
  origin). Avoid `/json/list` through PHP's default HTTP stream timeout: it can
  block until `default_socket_timeout` (60 s) despite `Content-Length`. Use
  pipe/browser-level `Target.getTargets`/`Target.createTarget` discovery or an
  explicit short timeout.
- **Command params:** `params` must be a JSON object when present. An empty PHP
  array encodes as `[]` and is rejected; omit empty params or encode `{}`. The
  helper does this for you.
- **Clipboard:** `file://` is a secure context, but `navigator.clipboard`
  requires document focus. Focus alone is not enough: `writeText` and `readText`
  still reject with permission errors. Grant `clipboardReadWrite` and
  `clipboardSanitizedWrite` via `Browser.grantPermissions` for origin `file://`
  (applies to later `file://` targets) to allow both directions; a real click or
  `Runtime.evaluate` with `userGesture: true` supplies transient activation for
  writes only.
- **Drag and drop:** `DragData.dragOperationsMask` must match the page's
  `effectAllowed`/`dropEffect` (`Copy=1`, `Move=16`); a mismatch ends with
  `dragleave`/`dragend` and no `drop`. Use `Input.setInterceptDrags(true)` to
  capture a real drag as `Input.dragIntercepted`, then replay it with
  `Input.dispatchDragEvent`.
- **File chooser/upload:** `Page.setInterceptFileChooserDialog({enabled: true})`
  suppresses the native dialog and emits `Page.fileChooserOpened` on a real
  click; pass its `backendNodeId` to `DOM.setFileInputFiles`, then disable
  interception. `DOM.setFileInputFiles` also works with a node ID from
  `DOM.getDocument`/`DOM.querySelector`; either path fires trusted
  `input`/`change` events.
- **Virtual time:** `Emulation.setVirtualTimePolicy` advances timers under a
  budget and fires `virtualTimeBudgetExpired` when it expires; the runner's
  `--virtual-time-budget` flag fast-forwards page timers in the same way. Wait
  for that event or the resulting DOM state rather than assuming time passed.
- **Device metrics:** `Emulation.clearDeviceMetricsOverride` restores the base
  viewport after a frame or short delay; an immediate read can still show the
  override dimensions. Wait/poll for the expected viewport before asserting
  viewport or layout metrics.
