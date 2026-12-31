# AGENTS - Fast Forward Changelog

This repository contains the standalone changelog domain, CLI and automation
used across Fast Forward PHP packages.

## Start with the change

1. Check the branch, base commit and local diff. Identify the command or job
   affected, its callers and the behavior that must stay the same.
2. Reuse the existing PHP services and test namespaces. Keep shell and Node.js
   checks focused on the workflow behavior they exercise.
3. Run the focused checks below. Report the exact revision, results and any
   checks you could not run. Keep repository changes and release approval separate.

## Repository Surfaces

- CLI entrypoint: [`bin/changelog`](bin/changelog)
- Console wiring and invokable commands: [`src/Console/`](src/Console/)
- Explicit project setup, verified published workflows and Composer-managed skills: [`src/Installation/`](src/Installation/)
- Legacy native skill payload installation and integrity: [`src/Skill/`](src/Skill/)
- Independent fragments and effective impact: [`src/Changeset/`](src/Changeset/), [`src/Fragment/`](src/Fragment/), [`src/Version/`](src/Version/)
- Contribution validation: [`src/Validation/`](src/Validation/)
- Historical Markdown and presentation: [`src/History/`](src/History/), [`src/Template/`](src/Template/)
- Exact release transactions: [`src/Release/`](src/Release/)
- Approved-commit publication: [`src/Publication/`](src/Publication/)
- Filesystem, Git and GitHub boundaries: [`src/Filesystem/`](src/Filesystem/), [`src/Git/`](src/Git/), [`src/GitHub/`](src/GitHub/)
- Process construction boundary: [`src/Process/`](src/Process/); HTTP client and secure entropy construction belong to the service provider.
- Trusted automation and composite Actions: [`src/Automation/`](src/Automation/), [`.github/actions/`](.github/actions/)
- GitHub orchestration: [`.github/workflows/`](.github/workflows/); `changelog*` are public reusables and `repository-*` belong to this package.
- Compiled CLI distribution: [`dist/changelog`](dist/changelog), [runtime guide](docs/phar.md)
- Tests: [`tests/`](tests/)
- Docs: [`docs/`](docs/)
- Published history: [`CHANGELOG.md`](CHANGELOG.md)

## Setup And Local Workflow

- Install dependencies with `composer install` when authorized for this checkout.
- Run `composer test` for unit tests or `vendor/bin/phpunit --testsuite NAME` for
  one of the [six suites](docs/foundation.md). With their prerequisites installed,
  `vendor/bin/phpunit` runs all six. Validate metadata with `composer validate --strict`.
- PHP `^8.3` is the minimum supported runtime; code updates MUST NOT require PHP 8.4 or newer.
- Run `composer check` for independent quality gates. Rector/ECS check and fix
  scripts are separate; revalidate after applying fixes.
- For workflow changes, run `composer test:workflows` and actionlint. Verify the
  effective consumer jobs separately. The Bash and JavaScript fixtures need
  Node.js only for development.
- Keep `composer.lock` for reproducible contributor, CI and compiled CLI builds.
  Consumers receive the compiled CLI and PHP/extension requirements only. Runtime
  library roots live in `require-dev` and `extra.phar.runtime-packages`; source
  services use `autoload-dev`. Build staging restores the private runtime loader.
- Keep unit tests under the namespace hierarchy of the source they exercise.
  Unit tests MUST replace filesystem, Git, processes, network, clock and host
  state with injected doubles. Keep functional tests in the `integration`,
  `workflow`, `packaging`, `phar` and `quality` suites, outside unit coverage.
  They MUST use disposable directories and synthetic credentials for real I/O.
- Require 100% executable source-line coverage without excluding production
  adapters or factories. Coverage is executed-path evidence, not correctness.
- Public and private methods MUST explain contracts in PHPDoc, including
  relevant invariants, observable effects and failure conditions.
- Preserve unrelated work and stage only reviewed task files. External Actions
  use verified full version tags, as requested by the maintainer; the repository
  channel workflow instead pins `Actions-R-Us/actions-tagger` to reviewed commit
  `330ddfac760021349fef7ff62b372f2f691c20fb` (`v2.0.3`) under the
  maintainer's explicit exception. Consumers select
  a published full version, reviewed immutable commit or verified release channel;
  repository-local reusable calls test the caller's exact revision. Merging requires review and
  passing checks for the current head. Installing elsewhere or publishing real
  tags/releases requires separate user authorization; retain authority already
  explicitly given for the current task.
- Edit `resources/skills/fast-forward-changelog` as the sole published skill
  source. Reserve `.agents/skills` for ignored dependency skills restored through
  the reviewed `skills.json` and development-only `llm/skills` plugin. Do not
  generate host aliases or edit generated skill copies there. The local directory
  source restores this package's canonical skill into that ignored workspace;
  keep `resources/skills` as its sole authored source. Validate resource and archive changes
  with `composer test:packaging`. Consumer installation and native host activation
  remain explicit operations, separate from package distribution. Keep the skill
  focused on the durable lifecycle: preserve an existing reviewed integration;
  discover and verify the selected published release for adoption or requested
  updates, then inspect its documentation and actual CLI help. Do not freeze the
  procedure to one release line or silently upgrade an ordinary contribution.
  This source reference needs no installed copy or host alias.

## This Repository's Changelog

- The first public release, `0.1.0`, is published. During initial `0.x` development,
  use `patch` for compatible fixes and explicit `minor` for new or breaking
  development changes, describing any affected contract. Reserve an explicit
  `major` note for the maintainer's deliberate `1.0.0` stability milestone.
  The CLI's generic impact calculation remains unchanged.
- Read [the canonical skill](resources/skills/fast-forward-changelog/SKILL.md)
  before recording notes, validating contributions or maintaining releases here.
  It is also the internal procedure; no copy or host-discovery adapter is needed.
- In this source checkout use `php bin/changelog` instead of the consumer's
  compiled binary. Inspect `php bin/changelog list --raw` and command help
  before choosing flags. Validate pending notes with `php bin/changelog check`
  and compare a contribution with `php bin/changelog check --since=origin/main`.
- Add one unique `.changelog/*.md` fragment per coherent observable change.
  Preserve inherited pending notes and the central history in ordinary PRs.
  Leave optional `author` absent unless an actual contributor identity is known;
  do not infer a personal credit from the repository's organization.
- `CHANGELOG.md` is consolidated version history. Initial development notes,
  including the former central `Unreleased` content, were curated into independent
  first-delivery fragments before publication. Never add new pending notes to the
  central file or recreate an `Unreleased` heading alongside fragments.
- Explicit editorial maintenance may replace inherited pending notes only under
  the verified human maintenance policy, with new validated committed summaries
  and exact Git blob/mode evidence. Preserve the original notes in Git and map
  them to the summaries for review. This does not authorize publication or edits
  to already published releases; ordinary contribution rules remain in force.
- Let the workflow prepare one managed version PR per configured release line;
  this repository currently uses `main` and `changelog/version`. A prepared version
  and green checks are not publication authority: review its exact head, history
  and fragment deletions before any separately authorized merge/release.
- Consumers maintaining parallel `1.x`/`2.x` lines MUST select the matching
  `base-branch` and a different `managed-branch` for each line. Backport selected
  fixes rather than merging a later major's complete history into an older line.
  Confirm the planned current and next major during review: branch names do not
  impose a SemVer range. The greatest stable version in committed source history
  or stable tags ancestral to the selected base establishes its baseline. History
  records consolidated version state; tags establish publication. Missing publication
  never blocks a later version PR or authorizes retroactive publication. See
  [parallel maintenance](docs/automation-map.md#parallel-maintenance-lines).
- Keep concrete release tags immutable. Optional `v1`/`v2` channel refs identify
  already published commits; they are not maintenance branches and cannot replace
  concrete tags as version evidence. Configuring or moving channels is a separate
  operation with its own reviewed workflow and publication authority.
- Before a version merge, verify that **Compiled CLI Matches Qualified Source**
  and its **Require Exact Final Head Parity** step passed on the current PR head.
  The signed commit must record `dist/changelog` with Git mode `100755` and the
  exact bytes [qualified on the current main commit](docs/phar.md). If the base
  changes or the build evidence is missing, restart preparation on `main`.
- `repository-release-channels.yml` handles eligible published or edited stable
  releases when enabled. Changes to credentials, environments and rulesets
  require separate approval. Never simulate a live event or move a ref to test
  it. See the [channel guide](docs/self-changelog.md#released-major-branches-and-latest)
  for opt-in, selection, concurrency and recovery.
- A channel update does not authorize another release. `@v0` can cross breaking
  development minors; keep the skill/Composer constraint aligned with its declared
  product contract rather than assuming it has the same range.

## Design Notes

- Keep runtime dependencies independent of `fast-forward/dev-tools`.
- Keep invokable commands thin; focused services own changelog behavior.
- Construct collaborators through factories/composition and inject every side-effect boundary.
- Use interface-to-class aliases and autowiring for ordinary service construction.
  Keep factories only for domain validation/transformation or replaceable operations
  with runtime inputs. Create pure values and standard exceptions directly; do not
  introduce wrapper factories merely to mock construction in tests.
- Preserve deterministic rendering and exact historical Markdown.
- Project setup is an explicit `install` operation. Preserve existing callers,
  their pins/settings and foreign installer ownership. Derive new defaults from
  the selected published workflow, bind application to the reviewed preview and
  create only absent files. Dry runs and JSON previews never install a skill or
  create directories. Native skill receipts retain their own version/integrity
  contract; do not manufacture NPX ownership or claim host activation.
- Project setup delegates its default skill route to `llm/skills` with the
  `php-fast-forward/changelog` GitHub source. Add only the manager as a development
  dependency; do not require the Changelog runtime just to install instructions.
  Keep source selection in consumer `skills.json`, version manifest/lock changes
  under the project's policy, and ignore/export-ignore generated `.agents/`
  content. Preserve existing sources, plugin approvals and installer ownership.
  Composer/plugin execution is an explicit setup effect, not an incidental
  effect of ordinary changelog commands.
- The legacy native skill installer manages only this runtime's canonical payload through
  explicit install/check/update operations. Preserve local edits, foreign installer
  ownership and recovery evidence. Its receipt records local provenance, not trust
  or native host activation. Automatic warnings are local, read-only and limited to
  proven outdated copies on human terminal paths; never query a registry, update
  files or change machine/CI output as an incidental command effect.
- Ordinary contributions add unique fragments. Approved consolidation consumes
  only its validated set and updates the single central history through services.
- Release PRs update the central history and delete consumed fragments. Explicit
  `generated-files` opt-in may also replace existing regular source-base files in
  that same signed Bot commit, with exact hashes and preserved modes verified by
  ownership and publication. The default scope remains history and deletions.
  Release PRs MUST NOT introduce technical plan files or generated metadata comments.
- Recovery journals stay outside the versioned tree and are removed on success.
  Privileged automation verifies its trusted context and committed Git evidence.

One root contract owns source, tests, docs and development. Ordinary directories
do not need duplicate `AGENTS.md` files. Host entrypoints are adapters; skill
procedures stay in their package entrypoint. The instruction map is recorded in
[`docs/instruction-map.md`](docs/instruction-map.md).

## Child DOX Index

- [Source namespaces](docs/source-layout.md): domain and transport ownership, canonical PHP imports and the major namespace/factory migration; ordinary folders share the root contract.
- [Integration dependencies](docs/integration-dependencies.md): records verified Git/GitHub candidate versions and adoption criteria without claiming SDK installation or behavioral equivalence.
- The [development scripts guide](scripts/README.md) lists the PHP checks and PHAR staging helper. Consumers run the compiled CLI independently.
- [Repository CI scope](.github/scripts/ci-impact.md): classifies complete immutable PR changes for internal tests and docs; preserves required contexts and falls back to full validation without changing contribution or publication policy.
- [Published changelog skill](resources/skills/fast-forward-changelog/SKILL.md): uniquely named portable consumer procedure; outputs validated fragments and approved lifecycle operations without granting publication authority.
- [Adoption guide](docs/adoption.md): introduces runtime and workflow adoption with explicit install and release boundaries.
- [Guided project installation](docs/project-installation.md): owns `install` questions, published workflow defaults, optional llm/skills setup, confirmation and separate component results; preserves existing automation and installer ownership.
- [Skill distribution guide](docs/skills.md): owns the default llm/skills GitHub route, generated-copy rules and legacy/NPX ownership; distinguishes synchronization from host activation.
- [Composer skill lifecycle](docs/composer-skills.md): documents source selection, plugin execution, automatic reconstruction and update/removal limits; consumer activation remains explicit.
- [Docker migration](docs/docker.md): explains the replacement of image builds with direct PHAR execution.
- [Automation map](docs/automation-map.md): maps public/internal automation, parallel maintenance selectors and publication-channel boundaries; defines consumption paths and shared-archive boundaries.
- [Release channels](docs/self-changelog.md#released-major-branches-and-latest) covers promotion, effective rules and recovery limits. It grants no authority to change configuration or refs.
- [Workflow reference](docs/workflow-reference.md): lists public inputs, defaults, secrets, outputs and permissions; publication defaults to enabled after an approved version-PR merge, while `publish: false` is an explicit validation choice.
- [Consumer workflow example](resources/workflows/README.md): explains the single caller, reviewed product pin and optional lifecycle settings; copying a workflow does not grant merge or publication authority.
- The [PHAR suite](tests/Phar/) checks the compiled CLI in disposable projects. See [distribution](docs/phar.md) for candidate selection and runtime guarantees.
