# What CI and local checks run for a change

CI and the local commands run what a change can break, not the whole suite every time. This page gathers the rules, where they live and how to change them. The workflows themselves are described in the [deployment guide](./deployment-guide.md#1-ci-ciyml) (core) and in [Module CI/CD](./module-ci-cd.md#pull-request-checks) (modules).

## The rule underneath

No pull request is merged without running everything that could break a production configuration. Work is only skipped where it is provably unaffected; when in doubt, everything runs. Running too much is the only acceptable mistake: the core deploys from `main`, so whatever reaches `main` reaches production.

Which way a dependency points decides:

- A change to the **base** (dates, authentication, service providers, middleware, the container, dependencies, build or test configuration) can break anything: it runs everything.
- A change to a **leaf** (a page, a panel resource, one feature of a module) can only break itself and what depends on it.

In PHP a dependency travels through the container, the `web` middleware group and events, so CI never picks PHP tests from a PHP change: it sorts paths into a closed list of blocks, and anything outside them runs everything. Locally, where CI still stands behind, the selection can be approximate (see [Locally](#locally)).

## The core's pull requests

`ci.yml` runs on every push and pull request to `main`, weekly (Mondays at 05:00 UTC) and by hand (`workflow_dispatch`). Its `gate` job decides three things, each written to the run summary:

1. **Whether to run at all**: a push to `main` whose tree its pull request's CI already tested, and a release pull request that only changes `src/VERSION` on top of a `main` whose CI passed, reuse that result.
2. **The blocks** (step «Decide the blocks», `.github/scripts/ci-blocks.sh`): which jobs the diff needs.
3. **The storage zones** (step «Decide the storage zones»): which zones the suite stores instants in.

### Blocks

| Block | Paths | Runs |
|---|---|---|
| Documentation | `docs/**`, the root `README.md` | nothing |
| Front end | `src/resources/js/**`, `src/resources/css/**` | `lint`, and in one part the PHP tests that read the front end |
| PHP | `src/app/**`, `src/bootstrap/**`, `src/config/**`, `src/database/**`, `src/lang/**`, `src/routes/**`, `src/stubs/**`, `src/tests/**`, `src/resources/views/**`, `src/resources/knowledge/**` | `quality` and the suite; `lint` too for `src/app/Filament/**` and `src/resources/views/**`, which the panel theme scans for classes |
| Anything else | dependencies (`composer.*`, `package*.json`), build and tool configuration, `src/scripts/**`, `.github/**`, `docker/**`, `Makefile`, any path without a rule | everything |

A diff with paths of several blocks runs what each of them needs. Help guides (`src/resources/knowledge/**`) are product content with their own tests, never documentation. A diff that touches `.github/` runs everything before the script is even asked, so a change to the rules never decides what tests it.

Jobs skip only on the gate's literal `false` (or `none` for the suite). The required check `test` passes only when `quality` and every part of the suite passed, or were skipped because the gate said so; `lint` is a required check of its own. Any failure of the gate, or an answer that is not exactly what the script prints, runs every job.

### The PHP tests that read the front end

A change to the front end alone can still break PHP tests: some read `.vue` or `.ts` files (icons, the import map, registries), and every test that checks an Inertia page fails when the page's `.vue` file is missing (`ensure_pages_exist`). For such a diff the suite runs, in one part and in UTC, only the test files whose code matches `src/scripts/front-end-test-pattern.php`: they name `resources/js`, `resources/css`, `resource_path('js…')`, `.vue` or `.ts` files, `locales/` or `public-api`, or call `assertInertia` or `->component(`.

`.github/scripts/phpunit-part.php --select=front` applies it on every run to the tests as they are, so a new test of that kind is picked up without touching anything. An empty selection fails in the core: the pattern would have stopped matching. Local runs use the same pattern file.

### Storage zones

Production stores instants in UTC, so pull requests and pushes run the suite with UTC storage alone. The suite also runs with instants stored in `Europe/Madrid` (sites not converted yet, and `timezone:convert-storage --reverse`):

- on the weekly run and on manual runs;
- on a pull request whose diff touches the date base: `src/app/Infrastructure/Time/`, the `StoresInstantsInStorageTimezone` trait, `TimezoneService` and its interface, `StorageTimezoneConverterInterface`, `ConvertStorageTimezoneCommand`, `src/config/app.php`, `src/bootstrap/app.php`, the migrations that record the storage zone, `src/tests/Support/Time/` and `ci.yml` itself;
- whenever the gate cannot decide.

A failure that only shows with Madrid storage reaches whoever last edited the schedule through GitHub's notification of a failed scheduled run. Scheduled and manual runs never deploy: `deploy.yml` only follows the CI of a push.

## Modules' pull requests

Every module calls `reusable-module-tests.yml@main`, so these rules reach every module when the core's `main` changes. On a pull request the `Host` job sorts the module's diff with the rules of `host_ref` (`ci-blocks.sh --layout=module`), never the module's own, so a pull request cannot change what it is held to:

| Block | Paths | Runs |
|---|---|---|
| Documentation | `README.md`, `docs/**` | nothing |
| Front end | `resources/js/**`, `resources/css/**` | the JS part of `Quality`, and in one job (`Tests (reading the front end)`) the PHP tests that read the front end; a module with none runs no test |
| PHP | `src/**`, `config/**`, `database/**`, `routes/**`, `lang/**`, `tests/**`, `resources/views/**`, `resources/knowledge/**`, `phpunit.xml` | the PHP part of `Quality` and the whole suite |
| Anything else | `module.json` (beyond the version-only release case), npm packages, build and tool configuration, `.github/**` | everything |

A module has no panel rule: the panel theme does not scan modules, and the JS part of `Quality` reads no PHP. Only pull requests are sorted: the weekly run and the release tag run everything, and so does a `host_ref` without these rules or without the front-end selection. The required checks keep their names: `test / Test module` accepts skipped parts only when `Host` said no test is needed, and `test / Quality` is skipped only when neither part is needed.

## Changing a rule

The blocks live in `.github/scripts/ci-blocks.sh`: `core_block_of()` for the core, `module_block_of()` for modules. The storage zones' date base is the `date_base` list in the gate's step of `ci.yml`.

1. Put the path in the narrowest block it provably belongs to. If you are not sure what it can break, leave it out: it then runs everything.
2. Add a case to `.github/scripts/ci-blocks-test.sh` with the path and what it must run. The `quality` job runs the cases; locally, `bash .github/scripts/ci-blocks-test.sh`.
3. The pull request changes `.github/`, so its own CI runs everything; the new rule applies from the next pull request.
4. A change to `reusable-module-tests.yml` reaches every module at once. Try it first from a module pull request whose `tests.yml` points `uses:` and `host_ref` at the branch, and close it without merging.

If a failure ever reaches `main` because a rule skipped what it should not have, move that path out of its block (into «anything else») before anything else.

## Locally

Before pushing, run what the change is likely to break, not the whole suite. CI still runs everything the change can break before it is merged, so the local selection may be approximate.

| Command | Runs |
|---|---|
| `make test-changed` | The PHPUnit tests related to the change against `origin/main` (committed or not, new files included), and `vitest related` on the changed front-end files |
| `make test-changed MODULE=<name>` | The same inside `src/modules/<name>` (PHP tests only) |
| `make check-changed` | Rector and Pint on the changed PHP files, PHPStan when PHP changed, ESLint and Prettier on the changed front-end files and vue-tsc when they changed |
| `make test` / `make test MODULE=<name>` | The whole suite of the core or of a module |

`src/scripts/test-changed.php` picks the tests: the changed test files; for a PHP class (deleted ones too), its `<Class>Test.php`, the tests that name its fully qualified name and those that name the `…Interface` interfaces it implements, since many tests ask the container for the interface; for the front end, the tests matching the front-end pattern; for help guides and `stubs/`, their tests; documentation selects nothing. A change to the base still runs the related tests and ends with a warning to run `make test` as well. Its cases are in `src/tests/Unit/Scripts/TestChangedSelectionTest.php`.

The commands run in the usual containers, which see the main checkout's `src/`. From another checkout, pipe the paths to the script inside a container that mounts it: `printf '%s\n' <paths> | php scripts/test-changed.php [--module=<name>] [--root=<src directory>] [--dry-run]` (`--dry-run` lists the selection without running it).

## Reading a run

- The gate's summary says whether the suite was reused, which storage zones run and which blocks the diff needs, with the paths that decided it («Blocks: quality false, suite front, lint true (…)»).
- A matrix job that was skipped shows its name unevaluated in GitHub (`suite (${{ matrix.storage }} …)`, or the whole name expression in a module). That is GitHub's way of naming skipped matrix jobs; it means nothing went wrong.
- To run everything on the core's `main` without waiting for Monday, start `CI` by hand from the Actions tab.
