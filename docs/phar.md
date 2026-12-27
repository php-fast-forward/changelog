# Compiled CLI distribution

Composer's `bin` points to the ready-built `dist/changelog` PHAR. Local installs
use `vendor/bin/changelog`; global installs use Composer's global binary path.
Consumers do not compile the CLI or install its runtime libraries. Only PHP and
the declared extensions enter the consumer dependency graph.

This replaces the former PHP library contract: service classes are no longer
registered in the consumer autoloader. The source entrypoint `php bin/changelog`
and service examples require a source checkout with development dependencies
installed, through `autoload-dev`. Applications use the CLI process. Source is maintained once, while the generated artifact
also contains copies of runtime libraries and resources.

## Official Box build

CI provisions `composer:v2, box:4.7.1` through `shivammathur/setup-php`, matching
Code Standards. No project dependency, custom compiler or installer is added.
`box.json` selects `bin`, `src`, complete `resources`, production `vendor`,
Composer manifests and license; GZ compression measured about 3 MB versus
12.7 MB uncompressed in the initial local comparison.

`extra.phar.runtime-packages` selects runtime roots from the reviewed development
lock. `php scripts/phar/prepare.php NEW_DIRECTORY` creates a Git-free staging
manifest with its own runtime autoloader and security conflicts. Composer resolves
only exact locked package records, with Packagist disabled, without plugins or
scripts. PHPUnit, Rector, ECS and Box are not runtime roots. CI then runs:

```sh
box validate --ignore-recommendations-and-warnings "$RUNTIME/box.json"
box compile --no-parallel --sort-compiled-files --config="$RUNTIME/box.json"
box verify "$RUNTIME/dist/changelog"
```

This removes a real refresh cycle: Composer otherwise embeds the checkout SHA
in its root metadata, so committing a compiled artifact changes the next build
again. Stable staging, archive timestamps and sorted inputs let the refreshed
commit converge. Box never enters the consumer or bundled dependency graph.

The generated Box stub was tested first: discovery worked, but native
`skill:install` rejected its `phar://` donor because the guarded inventory needs
a physical tree. The small `scripts/phar/stub.php` extracts a private mode-0700 runtime,
chooses its bundled autoloader, invokes the existing entrypoint and removes that
runtime at shutdown. CWD and arguments are preserved. There is no shared cache.
Forced termination can leave that invocation's directory behind.

Explicit project PHP templates execute in the bundled CLI environment. Register
any project-specific autoload callback in that selected template. Applications
must not implicitly mix the host's Composer loader into the compiled process.
PHP service examples require this repository's development installation.

## Version metadata and platform requirements

A Composer proxy identifies its own autoloader path. The stub reads only the
adjacent `composer/installed.json` data and selects this package's version and
reference for the existing CLI configuration. It never includes the consumer's
`installed.php` or autoloader. This preserves `--version` and skill receipt
identity while executing bundled dependencies. Direct standalone invocation has
the truthful embedded development build identity; it does not invent a release
version from an ambient Git repository.

The compressed executable targets PHP `^8.3`, Phar and zlib. The bundled graph
also requires JSON, tokenizer and mbstring or its iconv-backed polyfill. Git
operations need Git. Generated-file HTTP uploads require the supported cURL
backend. The PHAR supplies neither an interpreter, extensions nor Git.

## Qualification and guarded refresh

`repository-ci.yml` compiles only for an open, native-verified managed version
PR in this repository. Ordinary source PRs, main pushes and manual runs without
that PR retain source quality, integration/component and fresh Composer packaging
gates, using the tracked executable as the consumer fixture. They neither compile
nor refresh it. Source service tests still use the complete development graph.

After main's source gates pass, the lifecycle uses its trusted source CLI to
prepare the signed `changelog/version` transaction with the existing executable.
This bootstrap permits qualification without requiring an up-to-date PHAR to
execute the new source workflow. A retry on the same source base first verifies
the existing managed head through native signed ownership/status proof and reuses
its exact PR/head outputs without running the writer. This preserves an executable
already refreshed in that PR instead of replacing it with main's earlier bytes.
A genuinely newer source base still requires normal planning and qualification.
Before compilation, the qualification verifies
current main, the open PR's repository/branch/base/head and native signed Bot
ownership, plan hashes, modes and permitted scope. It executes this verification
from the immutable main source checkout, with the PR checkout used as data.

The producer builds once per qualification. Its exact artifact ID is downloaded
for PHP 8.3 on Linux, ARM and Windows, plus PHP 8.4/8.5 on Linux, and fresh
local/global Composer consumer installations. Only successful source, runtime
and packaging gates expose that artifact to the writer. The writer checks out
the same immutable main base, stages only the executable and invokes the native
source CLI again. It verifies the existing signed transaction before creating a
signed descendant with history, fragment deletions and executable hashes in the
same plan, preserving the PR identity. Superseded bases and unowned heads fail
without overwriting them. Refresh passes the expected PR number and head into
the native writer, which refuses a missing, closed or replaced PR before planning
or mutation and rechecks that identity before writes. A bound refresh never creates
a replacement PR. GitHub does not provide an atomic PR-state/ref transaction; a
closure after the last check can still produce a reported conflict without granting
creation authority. Publication keeps the same generated-file policy.

The final managed head receives an explicit `workflow_dispatch` of repository
Tests on `changelog/version`, binding its PR number, base and head. This produces
real checks on that ref even when the writer uses `GITHUB_TOKEN`, whose writes
need not trigger pull-request events. The native guard runs again, then a fresh
build and platform/packaging/source gates verify the final head; compiled parity
must match its tracked bytes before approval. A direct pull-request event for the managed branch must pass the same native
proof, build qualification and parity; ordinary PR events never compile. Main's bootstrap and
candidate workflow checks do not stand in for that final-head CI run. Dispatching
the managed branch with default or incomplete qualification inputs fails the
compiled gate rather than reporting source-only validation as release qualification.
Qualifier concurrency groups include their parent run identity and remain separate
from source validation, so a subsequent main push cannot cancel them or be cancelled
by them. Freshness checks still reject qualification superseded by a new main.

The former App/autocommit source-PR refresh workflow is removed. There is no
unsigned executable commit, new credential or environment requirement. Dispatch
uses the existing workflow token with job-local `actions: write`. The PR-only
composite Action smoke continues exercising the tracked executable; managed
release approval additionally requires the final compiled parity check. PR-only Action/contribution workflows are not implicitly retriggered by these
Bot writes; final runtime/packaging/source checks come from the explicit Tests
run, and the native feedback publishes its own exact-head status. Public
consumer Actions and reusable workflows retain their existing contracts.

## Distribution and GitHub Actions

The tested executable is tracked in the tree that will eventually be tagged, so
default Packagist/Composer dist contains it. A release asset alone would not enter
that ZIP. Git `--prefer-source` also receives the artifact and complete source;
default dist omits source-only files. Resources and canonical skills remain
outside and within the executable. Dependency licenses are inside the PHAR; the
package license is also exported outside it.

All six public Actions are composite steps with unchanged inputs and outputs.
They provision PHP 8.3 and extensions through the pinned setup-php Action, then
execute their own trusted `dist/changelog`. Input values travel through quoted
environment variables. Existing reusables preserve the called workflow's exact
runtime SHA, consumer checkout separation, token permissions and native outputs.
They do not install consumer dependencies. Git and Bash must be available on the
runner. No Dockerfile, image builder or image publication remains in this project.
