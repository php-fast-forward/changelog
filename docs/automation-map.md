# Automation map

A consumer normally copies one [caller example](https://github.com/php-fast-forward/changelog/blob/main/resources/workflows/changelog.yml)
and references one reusable: `.github/workflows/changelog.yml`. The files in this
repository have three responsibilities: consumer interfaces, this package's own
event workflows, and implementation actions.

## Consumer entrypoint and optional operations

All seven public reusable paths remain stable:

| Reusable workflow | Responsibility |
| --- | --- |
| [`changelog.yml`](https://github.com/php-fast-forward/changelog/blob/main/.github/workflows/changelog.yml) | Recommended entrypoint: routes contribution checks, PR feedback, Dependabot fragments, version preparation and approved-merge publication by default. |
| [`changelog-check.yml`](https://github.com/php-fast-forward/changelog/blob/main/.github/workflows/changelog-check.yml) | Read-only contribution validation at the exact PR head and base. |
| [`changelog-pr-status.yml`](https://github.com/php-fast-forward/changelog/blob/main/.github/workflows/changelog-pr-status.yml) | Trusted exact-head status and one sticky PR comment. |
| [`changelog-dependabot.yml`](https://github.com/php-fast-forward/changelog/blob/main/.github/workflows/changelog-dependabot.yml) | Verified dependency metadata and a deterministic dependency-update fragment. |
| [`changelog-version.yml`](https://github.com/php-fast-forward/changelog/blob/main/.github/workflows/changelog-version.yml) | Create or synchronize the single reviewable version PR. |
| [`changelog-publish.yml`](https://github.com/php-fast-forward/changelog/blob/main/.github/workflows/changelog-publish.yml) | Verify and publish the exact approved consolidation commit. |
| [`changelog-history.yml`](https://github.com/php-fast-forward/changelog/blob/main/.github/workflows/changelog-history.yml) | Preview or apply backfill/format maintenance on the disposable runner; creates no commit, push or PR. |

The six individual operations are available for advanced composition; ordinary
adoption needs only the entrypoint. The lifecycle does not schedule historical
backfill or formatting automatically. See [the lifecycle guide](reusable-lifecycle.md)
and [operation contracts](github-actions.md).

The lifecycle defaults to `publish: true`: a reviewed managed version PR's merge
creates its version tag and GitHub Release after verification. Use explicit
`publish: false` for validation without either write. Later preparations continue
from committed history even when its previous version has no tag; the workflow
does not publish those earlier consolidated versions retroactively.

GitHub requires reusable workflow files directly in `.github/workflows` and
does not support a subdirectory there. Moving their implementation into
`resources` would make the references unusable. See [GitHub's reusable workflow
requirements](https://docs.github.com/en/actions/how-tos/reuse-automations/reuse-workflows#creating-a-reusable-workflow).
The [copyable caller](https://github.com/php-fast-forward/changelog/blob/main/resources/workflows/README.md) belongs in `resources`
because it is an adoption example; GitHub executes it only after a consumer
copies it into its own `.github/workflows` and selects a published version or reviewed full commit.

## This repository's workflows

Internal files use the `repository-` prefix; public reusable paths retain their
`changelog` names. Display names use `Repository: ...` for internal event
workflows, and `Reusable: ...` for public
contracts. These names distinguish ownership without changing consumer paths.

| Repository workflow | Trigger and purpose |
| --- | --- |
| [`repository-app-check.yml`](https://github.com/php-fast-forward/changelog/blob/main/.github/workflows/repository-app-check.yml) | The [Changelog App](github-app-validation.md) dispatches a job ID for a selected public repository. The central runner validates the PR and the App reports the result on the consumer commit. |
| [`repository-ci.yml`](https://github.com/php-fast-forward/changelog/blob/main/.github/workflows/repository-ci.yml) | Runs source checks and consumer tests. During release preparation it builds and qualifies the PHAR on `main`. On the managed PR it verifies the committed executable against that artifact. |
| [`repository-action.yml`](https://github.com/php-fast-forward/changelog/blob/main/.github/workflows/repository-action.yml) | PR-only smoke of the tracked PHAR through the actual composite Action, with read-only permissions and PR cache scope. Managed version approval additionally requires final-head compiled parity. |
| [`repository-documentation.yml`](https://github.com/php-fast-forward/changelog/blob/main/.github/workflows/repository-documentation.yml) | Read-only PR, push and manual builds of Markdown guides and the phpDocumentor API; uploads a site artifact without publishing Pages or Wiki. |
| [`repository-impact.yml`](https://github.com/php-fast-forward/changelog/blob/main/.github/workflows/repository-impact.yml) | Internal read-only helper for tests and documentation: classifies the complete immutable PR diff without hiding required checks. |
| [`repository-changelog.yml`](https://github.com/php-fast-forward/changelog/blob/main/.github/workflows/repository-changelog.yml) | One caller for this package's contribution checks, trusted PR feedback, Dependabot fragments, version preparation and approved-merge publication. |
| [`repository-release-channels.yml`](https://github.com/php-fast-forward/changelog/blob/main/.github/workflows/repository-release-channels.yml) | Select and promote the matching major branch with actions-tagger pinned to the reviewed v2.0.3 commit on published/edited stable releases; latest uses the upstream tag. The repository opt-in gates access to the configured environment. |

For a pending release, `repository-changelog.yml` calls the reusable CI workflow
on the current `main` commit. Only after the platform and consumer tests pass
does the writer include the tested PHAR in the signed version PR. See the
[release process](self-changelog.md) and [PHAR checks](phar.md).

On ordinary PRs with only changelog or editorial changes, required checks explain
why CI skips the package tests. Guide and asset changes build documentation.
Known Linux automation and its dedicated workflow fixtures retain Linux checks
without the unrelated Windows Git/publication suites. Their existing Windows
contexts explain on Ubuntu that no Windows tests ran. Runtime, shipped resources,
dependencies, packaging, shared fixtures, CI/release gates and unclassified paths
run all checks, as do pushes to `main`, manual runs and unavailable comparisons.
A PR from this repository's `changelog/version` branch always runs the full
checks, even when the executable is unchanged.
The independent contribution check still validates the exact version transaction
and consumed fragments. A failed scope job fails the dependent validation contexts.

Common quality gates and 100% source-line coverage run on Ubuntu. Windows and ARM
retain unit and real integration tests without repeating coverage or static tools.
Windows integration uploads JUnit timings for measured performance investigations.
The [scope policy](../.github/scripts/ci-impact.md) documents the narrow allowlist,
conservative fallbacks and rollback. Version qualification always requires full
Windows validation and preserves exact source/artifact parity.

The internal caller separates read-only PR checks from trusted write events.
Its `Check Contribution / Check Changelog` status is a consumer protection
setting; skipped jobs do not remove the caller's permission requirements.
Publishing or editing a stable GitHub Release can trigger channel promotion.
Releases created with `GITHUB_TOKEN` do not start that workflow. See the
[publication credentials guide](github-app.md) for the separate App setup.

Version preparation and publication share a lock for each repository and base
branch. Dependabot and feedback use PR-specific locks. The caller avoids reusing
a nested operation's lock so a job cannot wait for its own workflow.
Only the read-only check retains the caller's cancellation group.
Release channels have a separate repository lock; the Marketplace action uses
force-updated major branches and an optional latest tag without an atomic
old-SHA condition. A short SDK selector skips stale majors and gates latest by
the greatest full stable tag. See [Released major branches and latest](self-changelog.md).

## Parallel maintenance lines

Use separate base and managed branches when maintaining more than one release
line. Each line gets its own version PR and central history:

| Setting | Example 1.x line | Example 2.x line |
| --- | --- | --- |
| Event branch filters and `base-branch` | `1.x` | `2.x` |
| Exclusive `managed-branch` | `changelog/version-1.x` | `changelog/version-2.x` |
| Concrete published baseline | `v1.8.4` | `v2.3.0` |
| Next compatible security patch | `v1.8.5` | `v2.3.1` |

1. Route PR, PR-target and push events to their matching base and managed branch.
   A manual preparation selects that maintenance branch as its workflow ref.
2. Backport the selected fix and a unique validated fragment to each maintained
   line. Keep rendering, history source and PR-reference settings consistent
   between that line's preparation and publication.
3. Review each PR's current/next version, exact history and fragment deletions.
   Publication and review authority remain separate for each line.

A shared managed branch is refused when another base already owns it. Version
and publication serialize per repository/base; distinct locks do not make a
shared managed branch safe. Conflicting ref writes require inspection before retry.

The greatest stable version in the selected base's committed central history or
ancestral stable tags establishes its baseline. Branch names do not enforce a
major range: merging complete 2.x history into 1.x, even with the `ours` strategy,
can make a 2.x tag reachable there. Importing later-major central history can
also advance that baseline. Backport selected commits and verify the planned
major; there is no `expected-major` guard.
Local recovery journals remain scoped to their consumer working tree. Two
lines can share an options fingerprint while their exact base SHA and consumed
hashes still identify different transactions.

Concrete release tags stay immutable. An optional publication channel, if
configured separately, points to an already published commit; it is not a
maintenance branch where fragments accumulate. A channel update must verify
the published commit and progression within that line, not require ancestry
between different major lines or point at an unreviewed maintenance tip.
This guide does not create channels or install a channel workflow in a consumer.

## Lower-level actions

PR feedback returns `valid`, `invalid` or `obsolete`. A verified closed PR
(including a merged version PR), changed head, changed base or changed target
line makes the original snapshot obsolete. The operation exits successfully
without claiming validation success, publishing a final commit status or
updating a comment. If validation already wrote a pending status, that status
is retained. Current invalid contributions still fail; missing or malformed
API evidence, authorization failures and other operational errors still fail.
Freshness is checked before validation and again before its final status write;
a mismatched authorization head also requires a fresh PR read before it can
be classified as obsolete. The API read and status write are separate operations.

[`.github/actions`](https://github.com/php-fast-forward/changelog/tree/main/.github/actions) contains the action interfaces used by
the reusable workflows:

| Action | Responsibility |
| --- | --- |
| [`check`](https://github.com/php-fast-forward/changelog/blob/main/.github/actions/check/action.yml) | Invoke contribution validation. |
| [`pr-status`](https://github.com/php-fast-forward/changelog/blob/main/.github/actions/pr-status/action.yml) | Produce exact-head PR status and feedback data. |
| [`dependabot`](https://github.com/php-fast-forward/changelog/blob/main/.github/actions/dependabot/action.yml) | Author a verified dependency-update fragment. |
| [`version`](https://github.com/php-fast-forward/changelog/blob/main/.github/actions/version/action.yml) | Synchronize the reviewable version PR. |
| [`publish`](https://github.com/php-fast-forward/changelog/blob/main/.github/actions/publish/action.yml) | Publish verified approved consolidation evidence. |
| [`history`](https://github.com/php-fast-forward/changelog/blob/main/.github/actions/history/action.yml) | Prepare reviewed history maintenance. |

These composite Actions provision PHP and execute the same packaged PHAR.
Advanced callers can compose them directly with the required consumer data checkout,
permissions and event evidence. Public action subpaths share the repository's
selected release tag; no separate image publication is needed. Reusables use
`$/` to resolve the actions at their own exact revision, without checking out
the runtime. This requires GitHub.com and runner 2.336.0 or newer.
The lifecycle supplies that orchestration for
ordinary adoption.
[`github-auth`](https://github.com/php-fast-forward/changelog/blob/main/.github/actions/github-auth/action.yml) is the internal
authentication helper used only from the trusted runtime. It selects the
default/custom token or creates a repository-scoped App token inside the job;
it does not expose tokens as workflow outputs or alter PR-head permissions.
The internal `checkout-scope`, `pr-comparison` and `dependabot-dispatch` actions load the existing
trusted scripts through `github.action_path`, independently of the consumer
workspace. Their action metadata, the authentication helper and those three
scripts are included in the shared distribution archive.

Runtime code and action implementations stay in their current paths. Resources
hold consumer examples and the [published skill](https://github.com/php-fast-forward/changelog/blob/main/resources/skills/fast-forward-changelog/SKILL.md),
so packaged instructions remain distinct from GitHub's executable entrypoints.

Public Action paths and the ready PHAR remain in the archive. GitHub Action
downloads and Composer dist use the same compiled payload; see
[archive contents and runtime verification](phar.md) for the inclusion rules.

---

[Documentation index](index.md)
