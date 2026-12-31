# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.9.0] - 2026-12-31

### Added

- Adds an optional GitHub App integration that validates pull requests in selected public repositories with a Cloudflare Worker and a central GitHub Actions workflow. Consumers can receive a check on the proposed commit without adding a workflow to each repository. ([#168](https://github.com/php-fast-forward/changelog/pull/168))

### Changed

- Updates the six standalone GitHub workflow examples to use a published PHAR release and explains how to check for Renovate support. ([#154](https://github.com/php-fast-forward/changelog/pull/154), [#147](https://github.com/php-fast-forward/changelog/issues/147))
- Explains how command syntax errors, invalid option values and pending changes affect CLI exit codes. ([#174](https://github.com/php-fast-forward/changelog/pull/174), [#171](https://github.com/php-fast-forward/changelog/issues/171))
- Keeps runtime checkout settings and stale pull request checks consistent across the feedback workflow. ([#173](https://github.com/php-fast-forward/changelog/pull/173), [#169](https://github.com/php-fast-forward/changelog/issues/169))
- Clarifies how to install the CLI, check a first contribution before and after committing it, and try the GitHub workflow with publication disabled. ([#156](https://github.com/php-fast-forward/changelog/pull/156), [#143](https://github.com/php-fast-forward/changelog/issues/143))
- The reusable lifecycle now defines shared automation secrets and PR status permissions in one place, preserving each job's access. ([#152](https://github.com/php-fast-forward/changelog/pull/152), [#140](https://github.com/php-fast-forward/changelog/issues/140))
- Clarifies how Composer and the six public GitHub Actions run the compiled CLI and what the packaging checks verify. ([#155](https://github.com/php-fast-forward/changelog/pull/155), [#145](https://github.com/php-fast-forward/changelog/issues/145))
- Runs workflow, packaging, PHAR and quality checks as dedicated PHPUnit suites. Contributors can run all suites with `vendor/bin/phpunit` or select one through Composer. ([#167](https://github.com/php-fast-forward/changelog/pull/167), [#164](https://github.com/php-fast-forward/changelog/issues/164))
- Reuses the verified release URL when previewing or repeating publication, keeping the same reported actions and tag checks. ([#166](https://github.com/php-fast-forward/changelog/pull/166), [#165](https://github.com/php-fast-forward/changelog/issues/165))
- Clarifies how maintainers and agents verify the final version commit, release channel settings and branch and tag protections. ([#158](https://github.com/php-fast-forward/changelog/pull/158), [#146](https://github.com/php-fast-forward/changelog/issues/146))
- Restores links to CLI setup, release channels, generated release files and the example workflow in the rendered guides. ([#157](https://github.com/php-fast-forward/changelog/pull/157), [#150](https://github.com/php-fast-forward/changelog/issues/150))
- Avoids repeatedly parsing the same Markdown description during fragment validation and release rendering. ([#176](https://github.com/php-fast-forward/changelog/pull/176), [#172](https://github.com/php-fast-forward/changelog/issues/172))
- Loads reusable workflow actions and trusted helpers from the exact running commit through GitHub self-repository references, removing separate runtime checkouts while preserving consumer revisions and operation contracts. Requires GitHub.com and Actions runner 2.336.0 or newer. Comment-only feedback no longer requests repository content access. ([#183](https://github.com/php-fast-forward/changelog/pull/183))
- Uses PHP's native string increment to calculate the next version, preserving support for components larger than the platform integer limit. ([#151](https://github.com/php-fast-forward/changelog/pull/151), [#142](https://github.com/php-fast-forward/changelog/issues/142))
- Keeps the repository's CI jobs in sync by sharing the version inputs, validation steps and checkout settings they have in common. ([#144](https://github.com/php-fast-forward/changelog/pull/144), [#139](https://github.com/php-fast-forward/changelog/issues/139))
- Builds the release CLI once on the current main commit before preparing the signed version pull request. Its final check verifies the same artifact and reports when main has moved. ([#179](https://github.com/php-fast-forward/changelog/pull/179), [#178](https://github.com/php-fast-forward/changelog/issues/178))
- Avoid full Windows Git and publication integration for proven Linux-only automation changes while preserving named checks, complete platform validation for runtime and release changes, and exact compiled artifact qualification. ([#187](https://github.com/php-fast-forward/changelog/pull/187))

### Fixed

- Prevents unrelated comments from stalling a queued Changelog App check on an ordinary pull request. The App still verifies waiver and maintenance approvals. ([#177](https://github.com/php-fast-forward/changelog/pull/177))
- Selecting **Re-run all checks** in GitHub now starts a fresh Fast Forward Changelog check for the same commit, even when the repository has no Changelog workflow. ([#177](https://github.com/php-fast-forward/changelog/pull/177))
- Uses the existing dispatcher App installation to verify the central workflow revision so GitHub’s rate limit for anonymous requests no longer blocks Changelog checks. ([#177](https://github.com/php-fast-forward/changelog/pull/177))
- Rechecks a version PR when GitHub briefly reports the previous commit after a signed update. The bot confirms the new commit without repeating the write. ([#194](https://github.com/php-fast-forward/changelog/pull/194))
- Keeps large pull request checks and feedback from downloading unrelated historical files while preserving rename detection and validation of inherited fragments. ([#182](https://github.com/php-fast-forward/changelog/pull/182), [#180](https://github.com/php-fast-forward/changelog/issues/180))
- Rejects an empty PHAR candidate path during packaging checks so that a missing build cannot silently select the committed executable. ([#175](https://github.com/php-fast-forward/changelog/pull/175), [#170](https://github.com/php-fast-forward/changelog/issues/170))
- PHAR qualification now reports missing or unexpected commands, arguments and options by comparing each build candidate with the source CLI. ([#160](https://github.com/php-fast-forward/changelog/pull/160), [#149](https://github.com/php-fast-forward/changelog/issues/149))
- Prevents the development quality checks from hanging when a PHP subprocess writes large diagnostics to standard error. ([#163](https://github.com/php-fast-forward/changelog/pull/163), [#159](https://github.com/php-fast-forward/changelog/issues/159))
- The required CLI check now rejects cancelled or incomplete qualification and distinguishes manual source checks from final version verification. ([#161](https://github.com/php-fast-forward/changelog/pull/161), [#148](https://github.com/php-fast-forward/changelog/issues/148))
- Lets an older version check wait for the new build on `main` to update the same release PR. The replacement commit must pass its own checks. ([#193](https://github.com/php-fast-forward/changelog/pull/193))
- Allows a qualified version PR to refresh when GitHub still reports an older base commit on the PR and the live branch matches the release plan. ([#185](https://github.com/php-fast-forward/changelog/pull/185))
- Fixes a redirect setting that stopped the Cloudflare Worker before its first GitHub API request and prevented pull request checks from starting. ([#177](https://github.com/php-fast-forward/changelog/pull/177))
- Fixes Composer PSR-4 warnings when loading the workflow test fixtures. ([#153](https://github.com/php-fast-forward/changelog/pull/153), [#141](https://github.com/php-fast-forward/changelog/issues/141))

### Security

- Updates the WebSocket library used by the Worker's local development and test tools to `ws` 8.23.4. ([#190](https://github.com/php-fast-forward/changelog/pull/190))

## [0.8.0] - 2026-12-28

### Added

- Create deterministic changelog fragments for verified official Renovate PRs across all supported ecosystems and update types, preserving the existing Dependabot path, manual fragments and exact-head checks. ([#137](https://github.com/php-fast-forward/changelog/pull/137))

## [0.7.3] - 2026-12-28

### Fixed

- Retries missing tag and release confirmations after creation without repeating the write or accepting conflicting data. ([#132](https://github.com/php-fast-forward/changelog/pull/132), [#130](https://github.com/php-fast-forward/changelog/issues/130))
- Fixes the PHP contribution example so it runs and validates fragments directly from a development checkout. ([#135](https://github.com/php-fast-forward/changelog/pull/135))
- Reduces publication checkout time for tag-based projects with large unrelated files while retaining the history needed to verify the approved release. ([#133](https://github.com/php-fast-forward/changelog/pull/133))

## [0.7.2] - 2026-12-27

### Changed

- build(deps-dev): bump the composer-development group with 3 updates

  Update dependencies: `llm/skills`, `rector/rector`, `symplify/easy-coding-standard`.

  ([#102](https://github.com/php-fast-forward/changelog/pull/102), @dependabot[bot])

- build(deps): bump actions/create-github-app-token from 3.3.0 to 3.4.0 in the github-actions group

  Update dependencies: `actions/create-github-app-token`.

  ([#103](https://github.com/php-fast-forward/changelog/pull/103), @dependabot[bot])

- Update dependencies: `league/commonmark`, `rector/rector`, and `symplify/easy-coding-standard`. ([#111](https://github.com/php-fast-forward/changelog/pull/111), @dependabot[bot])
- Update CI dependencies: `marocchino/sticky-pull-request-comment` to 4.0.2 and `stefanzweifel/git-auto-commit-action` to 7.3.1. ([#112](https://github.com/php-fast-forward/changelog/pull/112), @dependabot[bot])
- build(deps): bump the github-actions group with 2 updates

  Update dependencies: `actions/create-github-app-token`, `shivammathur/setup-php`.

  ([#121](https://github.com/php-fast-forward/changelog/pull/121), @dependabot[bot])

- build(deps-dev): bump the composer-development group across 1 directory with 3 updates

  Update dependencies: `league/commonmark`, `rector/rector`, `symplify/easy-coding-standard`.

  ([#124](https://github.com/php-fast-forward/changelog/pull/124), @dependabot[bot])

- Builds and refreshes this repository’s compiled CLI only for a verified managed version PR, preserving full source checks for ordinary contributions and explicitly qualifying the final signed release head before approval. ([#123](https://github.com/php-fast-forward/changelog/pull/123))

### Fixed

- Exercise the actual automatic lifecycle job conditions in regression fixtures, including Dependabot fragment creation, read-only contribution checks, generated-head validation and approved publication routing. Distinguish local routing evidence from consumer Actions event-policy authorization. ([#105](https://github.com/php-fast-forward/changelog/pull/105))
- Confirm a managed branch update after one stale read of its previous tip and report the expected and observed head when confirmation fails. ([#116](https://github.com/php-fast-forward/changelog/pull/116), [#113](https://github.com/php-fast-forward/changelog/issues/113))
- Confirm version PR updates after one read of their previous fields and report sanitized field names without repeating a write or replacing competing edits. ([#115](https://github.com/php-fast-forward/changelog/pull/115), [#114](https://github.com/php-fast-forward/changelog/issues/114))
- Provide a default-branch dispatch to recover a missing Dependabot fragment when the privileged PR event cannot start. Recovery verifies the exact PR head and signed bot metadata and leaves the contribution check required. ([#118](https://github.com/php-fast-forward/changelog/pull/118))
- Generate Dependabot fragments when npm metadata reports the ecosystem as `npm_and_yarn`. ([#108](https://github.com/php-fast-forward/changelog/pull/108))
- Reduce checkout transfers for tag-based version PRs and their generated feedback while preserving fragment history checks. ([#127](https://github.com/php-fast-forward/changelog/pull/127))
- Convert Dependabot recovery PR numbers from REST dispatch strings into numeric reusable workflow inputs in the repository caller and distributed consumer example, so recovery reaches the verified fragment generator instead of failing before jobs start. ([#122](https://github.com/php-fast-forward/changelog/pull/122), [#117](https://github.com/php-fast-forward/changelog/issues/117))
- Retry automatic pull request reference discovery once with a smaller Git blob filter when the filtered response for the original head exceeds 64 MiB. ([#129](https://github.com/php-fast-forward/changelog/pull/129), [#128](https://github.com/php-fast-forward/changelog/issues/128))
- Retry transient GitHub REST and explicit GraphQL reads with bounded attempts and server delays. ([#105](https://github.com/php-fast-forward/changelog/pull/105))
- Reduce checkout time for ordinary pull request checks, feedback and Dependabot fragment creation in repositories with large unrelated files. ([#126](https://github.com/php-fast-forward/changelog/pull/126))

## [0.7.1] - 2026-11-16

### Fixed

- Keep PR status head input metadata valid so exact-head feedback can load the composite action. ([#99](https://github.com/php-fast-forward/changelog/pull/99))
- Preserve the existing managed version branch when adopting qualified generated release outputs. Preparation can migrate an otherwise identical, independently verified history-only Bot transaction without replacing its PR or rewriting history; publication still requires the current policy. ([#98](https://github.com/php-fast-forward/changelog/pull/98))
- Allow preparation to replace an independently verified, signed history-only Bot transaction from auto history when migrating to tags with generated release outputs. Preserve all ownership, scope and replacement checks; publication still requires the current policy. ([#100](https://github.com/php-fast-forward/changelog/pull/100))

## [0.7.0] - 2026-11-15

### Added

- Distributes the ready-built Changelog PHAR through local and global Composer installations, embedding all execution libraries and complete resources. Consumers require PHP 8.3 and the declared extensions, without resolving library dependencies or compiling the CLI.

  Replaces the Composer PHP-library contract with a compiled CLI: runtime libraries move to development dependencies and service namespaces are no longer autoloaded for consumers. Source development remains available through autoload-dev; resources and skills remain exported for orchestration.

  Updates runtime and contributor dependencies to current stable PHP 8.3-compatible releases, including patched Symfony 7.4 and official PHP 8.4/8.5 polyfills. Consolidates the superseded standalone dependency-update fragment into this delivery.

  Replaces Docker-backed Actions with PHP-provisioned composite Actions preserving inputs, outputs, quoted arguments and trusted runtime revisions. Retires image builds and publication without changing existing remote images or credentials. CI builds and qualifies one executable before its guarded refresh or native version transaction; the minimal extraction stub lives beside build preparation.

  ([#91](https://github.com/php-fast-forward/changelog/pull/91))

### Changed

- build(deps-dev): bump symfony/polyfill-php85 from 1.43.0 to 1.44.0 in the composer-development group across 1 directory

  Update dependencies: `symfony/polyfill-php85`.

  ([#96](https://github.com/php-fast-forward/changelog/pull/96), @dependabot[bot])

### Fixed

- Keep documentation workflow verification compatible with stable full-version
  updates of the artifact uploader, while preserving required rendered HTML and
  fail-on-empty artifact checks.

  ([#92](https://github.com/php-fast-forward/changelog/pull/92))

## [0.6.0] - 2026-11-12

### Added

- Support explicitly allowed generated release files in the same signed Bot commit
  and version PR as the changelog consolidation. Bind their hashes to the native
  release plan and publication evidence while preserving the existing file modes
  and the strict default scope. Stream binary GitHub blob transport within the
  existing limits so ready executables do not need a separate artifact PR.

  Custom PHP implementations of the Git metadata and release plan factory
  interfaces must accept their new optional generated-output parameters.

  ([#84](https://github.com/php-fast-forward/changelog/pull/84))

### Changed

- build(deps): bump the github-actions group with 7 updates

  Update dependencies: `actions/checkout`, `actions/download-artifact`, `actions/upload-artifact`, `dependabot/fetch-metadata`, `docker/login-action`, `marocchino/sticky-pull-request-comment`, `shivammathur/setup-php`.

  ([#88](https://github.com/php-fast-forward/changelog/pull/88), @dependabot[bot])

- build(deps-dev): bump the composer-development group with 7 updates

  Update dependencies: `fast-forward/phpdoc-bootstrap-template`, `llm/skills`, `phpstan/phpdoc-parser`, `phpunit/php-code-coverage`, `phpunit/phpunit`, `rector/rector`, `symplify/easy-coding-standard`.

  ([#89](https://github.com/php-fast-forward/changelog/pull/89), @dependabot[bot])

- Group Dependabot dependency updates by ecosystem and dependency type.

  Raise the minimum requirement of directly updated Composer dependencies in Dependabot version updates.

  ([#83](https://github.com/php-fast-forward/changelog/pull/83))

### Fixed

- Preserve automatic fragment pull-request references when original PR history
  contains large artifacts. Recover the complete commit and tree graph through
  bounded native Git filtering and verify it in a temporary object scope, retaining
  the existing fragment hashes, direct-origin checks and repository evidence.
  Keep the consumer's Git objects, refs and configuration unchanged and preserve
  the complete-pack APIs for existing integrations.

  ([#84](https://github.com/php-fast-forward/changelog/pull/84))

## [0.5.0] - 2026-10-30

### Changed

- Replaces the repository-only PHP channel updater and its manual SHA dispatch with
  actions-tagger pinned to the reviewed v2.0.3 commit for published/edited stable releases. A short inline selector
  prevents stale releases from regressing major branches and gates the latest tag
  across majors. Concrete version tags remain separate and immutable; App,
  environment and ruleset activation still require separate approval.

### Fixed

- Recovers missing original pull-request heads after squash merges by fetching only API-verified exact commits from the matching GitHub repository through authenticated HTTP, keeping credentials out of Git processes and persisted configuration, before rechecking implementation provenance. Failed acquisition or mismatched evidence still refuses version preparation without writing managed files.
- Preserves explicit publication App keys so incomplete credentials fail closed
  before token fallback. Checks the paginated tag endpoint in channel fixtures and
  clarifies the provisioned publication environment state.

  ([#78](https://github.com/php-fast-forward/changelog/pull/78))

- Allows version preparation after a verified integration PR imports a fragment
  from another branch. The integrator receives no inferred implementation link;
  missing, contradictory or ambiguous provenance still refuses preparation.

  ([#79](https://github.com/php-fast-forward/changelog/pull/79))

- Require automatic fragment PR references to prove the implementation's exact changed bytes at its original head. Refuse umbrella stack attribution and incomplete file evidence with an explicit metadata/maintenance diagnostic, preserving explicit references and independent publication recomputation. Custom Git adapters enabling automatic PR resolution must also provide the new optional fragment-provenance capability. ([#73](https://github.com/php-fast-forward/changelog/pull/73))
- Reduce redundant disposable Git publication transactions and run Windows integration partitions in parallel while preserving every Markdown planning regression and native publication scenario. Isolate the stacked-PR fixture from host Git line-ending settings, and preserve the required aggregate check, live failure details and incremental per-test diagnostics for interrupted Windows runs. ([#75](https://github.com/php-fast-forward/changelog/pull/75))

## [0.4.1] - 2026-10-25

### Changed

- Synchronize the bundled local skill automatically and trust Fast Forward Composer
  skill donors through `fast-forward/*`.

  ([#69](https://github.com/php-fast-forward/changelog/pull/69))

### Fixed

- Discard obsolete PR feedback validations when the PR closes or its head, base or release line changes, including version PRs merged during validation. Preserve failures for invalid current contributions and unavailable evidence without publishing stale final statuses or comments. ([#70](https://github.com/php-fast-forward/changelog/pull/70))

## [0.4.0] - 2026-10-24

### Added

- Restores the Container consumer skill through a narrowly configured development-only Composer skill manager, with explicit guidance to check its supported API version before using it against the unchanged runtime. ([#67](https://github.com/php-fast-forward/changelog/pull/67))

### Changed

- Require fast-forward/clock ^1.1 and synchronize its bundled consumer skill from the installed Composer package alongside the trusted Config and Container skills. ([#68](https://github.com/php-fast-forward/changelog/pull/68))
- Project `install` now offers the `llm/skills` Composer manager with the Changelog GitHub source, so projects can restore the agent instructions through an explicitly approved Composer plugin without requiring the Changelog runtime. Setup previews the changes, preserves manager configuration and foreign skill ownership, and uses a verified standalone manager without activating consumer plugins or autoloaders. The legacy native `skill:install` command remains available. ([#65](https://github.com/php-fast-forward/changelog/pull/65))
- Synchronize the Config and Container consumer skills from the installed Composer dependencies through an explicit trusted-package list, preserving other configured skill sources. ([#66](https://github.com/php-fast-forward/changelog/pull/66))
- Require fast-forward/container ^1.10 so installed Composer dependencies supply the supported Container consumer skill alongside the runtime library. ([#66](https://github.com/php-fast-forward/changelog/pull/66))
- Include the GitHub repository and current-to-next version transition in generated version-PR titles by default, with repository placeholders and preserved custom titles. ([#60](https://github.com/php-fast-forward/changelog/pull/60))

### Fixed

- Restore changelog feedback for fork pull requests with Checkout v7 by explicitly allowing the exact head to be read as validation data, while keeping execution confined to the pinned trusted runtime and disabling persistent credentials, submodules and LFS. ([#61](https://github.com/php-fast-forward/changelog/pull/61))
- Render fragment descriptions that already contain a Markdown list without adding a second outer bullet. Use CommonMark source classification to preserve list numbering, nesting, active link definitions after root paragraphs, inline-owned comment text, raw HTML, literal code whitespace and historical release boundaries; keep delivery references within their owning items and outside literal blocks, and reject HTML tails that would hide subsequent headings or references. ([#64](https://github.com/php-fast-forward/changelog/pull/64))
- Preserve an explicitly selected minor or major impact in a canonical Dependabot fragment without rewriting it or refusing the rerun. Document the patch maintenance default and classify dependency updates by their effect on the consumer package's public contract. ([#62](https://github.com/php-fast-forward/changelog/pull/62))

## [0.3.0] - 2026-10-20

### Added

- Configure GitHub automation through a guided install command with a reviewed workflow preview and optional project skill, preserving existing integrations and installer ownership while showing installed and bundled skill versions separately. ([#58](https://github.com/php-fast-forward/changelog/pull/58))

### Changed

- Calculate the next version from the greatest stable committed changelog or ancestral tag, allowing later version PRs after an unpublished consolidation while preserving prior history and independent publication proofs. Generate new comparison links from reachable stable tags instead of untagged historical versions, preserving existing footer links. ([#54](https://github.com/php-fast-forward/changelog/pull/54))
- Enable publication after an approved version-PR merge by default, with explicit validation-only overrides, visible lifecycle summaries and a complete workflow and Action parameter reference. ([#54](https://github.com/php-fast-forward/changelog/pull/54))
- Runs package and documentation validation only when their inputs change, preserves required check contexts for release PRs, and records Windows integration timings. ([#57](https://github.com/php-fast-forward/changelog/pull/57))

### Fixed

- Confirm the requested version PR body before reporting a successful update after an uncertain API response, preventing an unchanged or missing body from being accepted as updated. ([#54](https://github.com/php-fast-forward/changelog/pull/54))
- Explains GitHub's public-repository event restriction and how administrators can review a narrowly scoped policy for changelog feedback and publication, distinguishing evaluated restrictions from failed jobs. ([#56](https://github.com/php-fast-forward/changelog/pull/56))

## [0.2.1] - 2026-10-18

### Fixed

- Explain which consolidated version still awaits its published tag when preparing another version PR, while keeping unrelated transport and collaborator errors redacted. ([#52](https://github.com/php-fast-forward/changelog/pull/52))

## [0.2.0] - 2026-10-18

### Added

- Adds explicit installation, integrity checks and guarded updates for the bundled Fast Forward Changelog skill through the CLI, including CPX usage. Local terminal warnings identify proven outdated native copies without network requests or automatic updates. The skill discovers the selected release's documentation and help so its core contribution instructions remain useful across releases. ([#50](https://github.com/php-fast-forward/changelog/pull/50))
- Maintains GitHub workflow channels as `v<major>` branches pointing to verified published stable releases. Channel updates preserve complete release tags, reject regressions and conflicting references, and support manual recovery with an exact release tag and commit SHA without adding apparent stable versions to Composer. ([#48](https://github.com/php-fast-forward/changelog/pull/48))

### Changed

- Makes GitHub adoption and local CPX execution easier to follow, separates skill installation from runtime and PHP integration, and organizes the guides by task while retaining detailed release, recovery and policy contracts. ([#47](https://github.com/php-fast-forward/changelog/pull/47))
- Includes the changelog package name and current-to-next version transition in this repository's automated release PR titles. ([#44](https://github.com/php-fast-forward/changelog/pull/44))

### Fixed

- Reports recognized GitHub error categories when a release-channel update is refused, while keeping server messages and authentication context out of logs. ([#49](https://github.com/php-fast-forward/changelog/pull/49))
- Uses the configured changelog token for released major branches during publication and manual recovery, allowing appropriately scoped credentials for historical commits with workflow changes. ([#51](https://github.com/php-fast-forward/changelog/pull/51))
- Keeps release image publication independent of GitHub Actions cache writes and supports explicit recovery from an existing published tag and its approved commit. ([#45](https://github.com/php-fast-forward/changelog/pull/45))

## [0.1.0] - 2026-10-17

### Added

- Reusable GitHub lifecycle for contribution checks, sticky PR feedback, verified Dependabot notes, optional GitHub App authentication and configurable Linux runners. ([#42](https://github.com/php-fast-forward/changelog/pull/42))
- Independent Markdown fragments with validated metadata and semantic release impact, plus local and global CLI commands for authoring, checking, previewing and maintaining a project's changelog. Maintainers can curate pending notes through verified editorial PRs. ([#42](https://github.com/php-fast-forward/changelog/pull/42))
- Self-contained Docker CLI and Docker Actions, with build and publication support for multi-platform GHCR release images. ([#42](https://github.com/php-fast-forward/changelog/pull/42))
- History adoption and maintenance that preserve existing Markdown and references, recognize Changesets headings, promote legacy Unreleased notes and support English, Brazilian Portuguese and trusted custom templates. ([#42](https://github.com/php-fast-forward/changelog/pull/42))
- Injectable PHP service contracts, a PSR-11 service provider with optional Fast Forward Config integration and deterministic PSR-20 time for application integration. ([#42](https://github.com/php-fast-forward/changelog/pull/42))
- Opt-in publication from the approved merged version PR, validating immutable commit, repository, transaction and release content before creating its tag and GitHub release. ([#42](https://github.com/php-fast-forward/changelog/pull/42))
- SemVer release references ordered with their sections, retained custom destinations, and automatic verified PR links in generated notes; explicit fragment metadata remains authoritative and no author or commit attribution is inferred. ([#43](https://github.com/php-fast-forward/changelog/pull/43))
- Portable fast-forward-changelog agent skill, consumer examples, focused guides and browsable phpDocumentor API documentation. ([#42](https://github.com/php-fast-forward/changelog/pull/42))
- One managed version PR with configurable titles, deterministic consolidation and recoverable transactions, updating readable history and removing consumed fragments without adding tracked plan files. ([#42](https://github.com/php-fast-forward/changelog/pull/42))

[0.9.0]: https://github.com/php-fast-forward/changelog/compare/v0.8.0...v0.9.0
[0.8.0]: https://github.com/php-fast-forward/changelog/compare/v0.7.3...v0.8.0
[0.7.3]: https://github.com/php-fast-forward/changelog/compare/v0.7.2...v0.7.3
[0.7.2]: https://github.com/php-fast-forward/changelog/compare/v0.7.1...v0.7.2
[0.7.1]: https://github.com/php-fast-forward/changelog/compare/v0.7.0...v0.7.1
[0.7.0]: https://github.com/php-fast-forward/changelog/compare/v0.6.0...v0.7.0
[0.6.0]: https://github.com/php-fast-forward/changelog/compare/v0.5.0...v0.6.0
[0.5.0]: https://github.com/php-fast-forward/changelog/compare/v0.4.1...v0.5.0
[0.4.1]: https://github.com/php-fast-forward/changelog/compare/v0.4.0...v0.4.1
[0.4.0]: https://github.com/php-fast-forward/changelog/compare/v0.3.0...v0.4.0
[0.3.0]: https://github.com/php-fast-forward/changelog/compare/v0.2.1...v0.3.0
[0.2.1]: https://github.com/php-fast-forward/changelog/compare/v0.2.0...v0.2.1
[0.2.0]: https://github.com/php-fast-forward/changelog/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/php-fast-forward/changelog/releases/tag/v0.1.0
