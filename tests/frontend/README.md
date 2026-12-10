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
failures for every module. `tests/Frontend/FrontendTest.php` exposes one
PHPUnit test per module (`testFrontendModule` with the module name as data set),
so a failure names the module and can be selected:

```bash
vendor/bin/phpunit --filter 'FrontendTest::testFrontendModule.*tagList'
```

That selection still executes the whole browser run. To run only one module in
Chromium, set `FRONTEND_MODULE`:

```bash
FRONTEND_MODULE=tagList vendor/bin/phpunit --filter FrontendTest
```

The runner closes any open modals and clears the fixture, body children and
document attributes between tests, so tests stay order-independent.
