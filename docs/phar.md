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

Git-free staging keeps the checkout SHA out of Composer's root metadata.
Stable archive timestamps and sorted inputs make builds reproducible. Box
stays outside the consumer and bundled dependency graphs.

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

## Check a local build

Run `composer test:phar` from a development checkout to exercise the tracked
`dist/changelog` in disposable projects. To check a specific build, set
`CHANGELOG_PHAR_CANDIDATE` to the executable's path for that run.

```sh
CHANGELOG_PHAR_CANDIDATE="$RUNTIME/dist/changelog" composer test:phar
```

For an explicit candidate, the `phar` suite also compares the command names
exposed by the executable and the source CLI. CI passes the same build to the
platform and packaging tests. Testing a candidate leaves the tracked file intact.

## Build once on main

Ordinary PRs run the applicable source checks and use the tracked executable
for packaging tests. They never build or update `dist/changelog`.

1. **Plan the release.** A push to `main` or a manual run of
   `repository-changelog.yml` on `main` without Dependabot recovery inputs
   calls `repository-ci.yml` with `prepare-version` enabled. After the source
   checks pass, CI verifies that the commit still heads `main` and previews
   the version with the source CLI. An empty plan needs no build or PR.
2. **Test one artifact.** For a release or history maintenance, Box builds the PHAR
   once from that exact commit. The platform jobs download the same immutable
   artifact by ID. They test PHP 8.3 on Linux x64, Linux ARM and Windows,
   plus PHP 8.4 and 8.5 on Linux x64. The packaging jobs test local and global
   Composer installations with the highest and lowest compatible dependencies.
3. **Write one signed transaction.** After all checks pass, the writer takes
   the shared release lock and checks `main` again. It downloads the qualified
   artifact as data. The downloaded file and the tracked `dist/changelog`
   must be regular files with no symlinks. The tracked file must already
   have Git mode `100755`. For a release, the writer stages only that
   executable. The source CLI creates or updates `changelog/version` with
   the history, consumed fragment deletions and executable in the same signed
   commit. There is no preliminary PR.

For [history-only maintenance](version-pull-request.md), the writer leaves
`dist/changelog` untouched. If it differs from the tested PHAR, the writer
stops. Prepare a release first to bring the executable up to date.

When the preview identifies an existing PR, the writer supplies the expected
PR number and head to the CLI. It verifies signed ownership and rejects a
missing, closed or replaced PR. GitHub can still report a conflict if the PR
closes between the last check and the write. Inspect the live PR before retrying.

## Required check before merge

Every PR into `main` must pass **Compiled CLI Matches Qualified Source**.
For ordinary PRs this check verifies the applicable source and packaging
results. For a managed version PR, wait for the unprefixed check on its
current head and confirm **Require Exact Final Head Parity** passed.

The writer uses the workflow token with job-level `actions: write` to dispatch
`repository-ci.yml` on `changelog/version` even when a Bot write generates
no PR event. It passes `version-pr`, `version-head`,
`version-base` and the original artifact ID in `version-artifact`. A direct
managed PR event instead looks up the artifact from a trusted run for the
same current `main` commit. Neither route recompiles the CLI.

Both routes verify the signed PR's ownership and the artifact's origin.
In the run that built it, **quality / Compiled CLI Matches Qualified Source**
must have passed on that same attempt. This confirms the platform and
packaging results for the candidate. The final run repeats the full source,
platform and packaging checks using that same artifact. It compares the
committed `dist/changelog` byte for byte with the artifact, requires Git mode
`100755` and rechecks the live base and head. A cancelled run, missing result
or unexpected skip blocks approval.
Source-only manual runs report **Manual Source Validation**.

## Recover a failed version check

When another merge advances `main`, the trusted workflow builds and tests one
PHAR for the new commit and updates the same version PR. Do not click
**Update branch** or rerun the old event. A rerun keeps the old commit IDs.

The initial check for a stale base waits up to 20 minutes without writing
anything. It reports **Superseded Version Snapshot** only when the open PR
head and `changelog/version` point to the same replacement commit. That result
retires the old check. The new head still needs **Require Exact Final Head
Parity** to pass.

1. If the wait times out or preparation fails, inspect `repository-changelog.yml`
   on the current `main`. Check the failed job, PR head and any artifact ID.
2. If the producer failed or was cancelled, rerun the **entire**
   `repository-changelog.yml` workflow on the current `main` without
   Dependabot recovery inputs. Rerunning only failed jobs can leave results
   from different attempts. Use the same recovery if the artifact expired,
   its origin cannot be proved or the bytes differ. Correct the cause first.
3. Dispatch final verification only on `changelog/version` with all four
   matching inputs. The writer does this automatically after synchronization.
   Review that head and wait for the required check there. Never
   move a tag or publish a release to recover a failed check.

The PR-only composite Action smoke and native PR feedback remain separate.
The [publication policy](publication.md) still requires an approved merge.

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

The reusables resolve actions using `$/`, so GitHub downloads the trusted action
tree at the running workflow commit instead of checking out `.changelog-runtime`.
The archive includes the authentication and workflow helper actions plus only
their three shared scripts; other development scripts remain excluded. Consumer
data checkouts and PHAR qualification retain their existing contracts. See
[runner requirements](github-actions.md) before adopting this workflow version.
