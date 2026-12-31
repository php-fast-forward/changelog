# Workflow contract fixtures

Run `composer test:workflows` or `vendor/bin/phpunit --testsuite workflow`
from the repository root on Linux or macOS with Bash, Git and Node.js.
PHPUnit discovers the tests under `FastForward\Changelog\Tests\Workflow`.

The suite reads the reusable workflows, checks their nested inputs and
permission grants, and executes their Bash and GitHub Script guards. It
injects a synthetic GitHub API client and output collector into the inline
JavaScript to simulate API failures and stale PR snapshots. No GitHub
request, real credential, consumer installation, tag or release is used.

Cases cover trusted base events, default branch overrides, explicit and resolved
base SHAs, invalid identities/modes, inert shell metacharacters, operational
feedback, failed gates, and comments discarded after a PR moves or closes.
Repository contracts preserve required check names, route PRs through the read-only
module and trusted events through the facade, and verify the PHAR qualification
jobs. Lock checks prevent a caller from holding the same group as its nested
release operation. The public modules own trusted-operation locks.
PHP unit tests separately cover validation, exact committed blobs, status writes,
failure output, policy and bounded Markdown previews.

Repository validation uses the complete immutable PR diff, including deleted paths
and file modes. On ordinary changelog-only PRs, required checks explain why they
skip runtime tests. Known Linux automation and dedicated workflow fixtures retain
Linux checks while their Windows contexts explicitly explain that no Windows tests
ran. Source, shipped resources, dependencies, packaging, shared fixtures, CI/release
gates, unknown paths or an unavailable comparison trigger full Windows validation.
Guide changes build documentation. Source and tool changes build the API as well. Pushes to `main`
and manual runs always validate fully, as do PRs from this repository's
`changelog/version` branch. The contribution workflow still validates
exact consolidation and fragment ownership.

For a [managed version PR](../../docs/phar.md), the fixtures verify that CI
checks the signed head against a PHAR built on the current `main` commit.
`QualifiedPharTest` runs the artifact selector with a simulated GitHub API.
It covers automatic selection on a PR event, the exact artifact ID on explicit
dispatch and rejection of expired artifacts or missing qualification evidence.
`VersionQualificationTest` checks that the committed executable has Git mode
`100755` and matches the qualified bytes without another build.

The Node impact fixture exercises the real classifier and a disposable Git history:
release deletions, guide assets, source mixed with history, renames, symlinks,
executable modes, unknown inputs and incomplete comparisons. Cumulative mixed PRs
cannot hide platform-sensitive changes behind a later Linux-only commit. Legacy
protected classifiers default the new Windows decision to full validation.
`WindowsScopeTest` evaluates the actual runner and expensive-step expressions:
named Windows contexts allocate Ubuntu for an explained no-op, and Windows only
when validation is required. `ValidationScopeTest` rejects missing or malformed
Windows outputs. Matrix contexts fail if their upstream classification failed or
omitted its decision. Trigger-level path
filters never hide a required context. Coverage uploads run only when coverage did.
The full harness also supplies the actual workflow loader to an adversarial fixture:
a forged PR helper never executes, first adoption runs all gates, unsupported
protected modes use full validation, and malformed/missing commit identities fail
without producing outputs. Run the `workflow` suite to include the protected-base
loader scenario. The direct Node command tests classifier behavior alone.

Ubuntu owns the common quality gates and the unchanged 100% source-line coverage
threshold. ARM and Windows retain unit and real integration tests without repeating
coverage, Rector and ECS. Integration uses PHPUnit's live debug output and an
incremental event log. Isolated tests also write their active identity and dataset
directly before fixture effects, since PHPUnit buffers child events until exit.
Windows uploads the event log, identity log and JUnit when its artifact step can
run. Disposable failing-then-interrupted and interrupted-isolated PHPUnit fixtures
verify these diagnostics and nonzero exit status using the workflow's actual flags.

The squash corpus tests every Markdown variant through real release planning and
exact history assertions. Publication transport additionally exercises missing and
stale trailers, a committed custom template, hostile inherited Git configuration,
literal Markdown/references and independent fragment boundaries. This keeps native
Git publication coverage on every platform without cloning and reconstructing an
identical publication transaction for each Markdown variant.

Windows runs ordinary references, stacked references, Git provenance and the
remaining integration tests in four parallel jobs. New ungrouped tests belong to
the remaining-tests partition.
The workflow harness compares real PHPUnit test IDs, including every provider
case, to prove the partitions are disjoint and cover the complete suite. Each
partition retains its own diagnostics. The existing required
`PHP 8.5 (windows-latest)` context waits for the entire platform matrix and rejects
failed, cancelled, skipped or missing results; it cannot pass while a shard runs.
This reduces elapsed time, with additional runner setup and repeated unit-test
cost. Linux and ARM still run the complete integration suite.

The automatic-reference fixture clears inherited Git overrides and synchronizes
its isolated configuration across the process environment and PHP superglobals.
Symfony Process derives child environments from all three sources; `putenv()`
alone did not isolate system Git configuration on Windows. The stacked scenario
injects a hostile line-ending override first and asserts exact worktree bytes
after checkout, preserving the original provenance rejection assertion.

These checks do not execute GitHub's scheduler, Action runner, token-permission
model, sticky comment action or required-status settings in a consumer. A pilot
repository must verify those effective platform behaviors before release.

The lifecycle routing regression executes the actual job conditions for Dependabot
opened/synchronize/reopened events, ordinary and fork contributions, base pushes,
manual preparation/recovery, generated-head validation and approved managed merges.
It rejects accidental suppression of fragment authoring and unintended publication.
These offline checks cannot override or attest GitHub Actions event policies.
A live `pull_request_target` startup failure remains an integration failure even
when every local fixture passes; diagnose it before accepting automatic fragments
or publication as operational in each consumer.

Recovery caller fixtures evaluate the actual numeric `with` expression using both
number and string-valued REST dispatch inputs. They reject forwarding a numeric
string to a reusable number input, which GitHub rejects before scheduling jobs.
