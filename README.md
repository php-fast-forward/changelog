# Fast Forward Changelog

<p align="center">
  <img src="docs/_static/mascot-banner.png" alt="Dash organizing change fragments into a release history" width="840">
</p>

Describe each change in a small Markdown file called a **fragment**. GitHub
checks the fragments in each pull request (PR). A version PR collects them
into `CHANGELOG.md` for review and removes the files it used.

Public interfaces may change during `0.x` development. Review the release notes
and integration requirements before upgrading.

[![PHP Version](https://img.shields.io/badge/php-%5E8.3-777BB4?logo=php&logoColor=white)](https://www.php.net/releases/)
[![Composer Package](https://img.shields.io/badge/composer-fast--forward%2Fchangelog-F28D1A.svg?logo=composer&logoColor=white)](https://packagist.org/packages/fast-forward/changelog)
[![Tests](https://img.shields.io/github/actions/workflow/status/php-fast-forward/changelog/repository-ci.yml?logo=githubactions&logoColor=white&label=tests&color=22C55E)](https://github.com/php-fast-forward/changelog/actions/workflows/repository-ci.yml)
[![License](https://img.shields.io/github/license/php-fast-forward/changelog?color=64748B)](LICENSE)
[![GitHub Sponsors](https://img.shields.io/github/sponsors/php-fast-forward?logo=githubsponsors&logoColor=white&color=EC4899)](https://github.com/sponsors/php-fast-forward)

## 🛠️ CLI

If your project already includes Changelog, run these commands from the project
root. Replace the example with a description of your change.

```sh
vendor/bin/changelog add \
  "Fixes Markdown parsing." --category=fixed --no-interaction
vendor/bin/changelog check --no-interaction
```

`add` creates one file under `.changelog/`. `check` reports how many pending
fragments it validated. Commit the new file with your change and leave
`CHANGELOG.md` for the version PR. You can then [check your contribution
against the base branch](docs/adoption.md#check-your-contribution).

If your project needs the CLI, use Git, Composer and PHP `^8.3`. Run
`composer require --dev fast-forward/changelog` before the example above.
See [installation options and required PHP extensions](docs/adoption.md#run-the-compiled-cli)
and the [command reference](docs/cli-fragments.md#public-cli).

## 🤖 GitHub Actions

Use [guided setup with the compiled CLI](docs/project-installation.md) to choose the release
branch, publication behavior and optional agent skill, then review the generated
workflow. Existing integrations are preserved. For manual setup, create
`.github/workflows/changelog.yml`:

```yaml
name: Changelog

on:
  pull_request:
    branches: [main]
    types: [opened, synchronize, reopened, ready_for_review, labeled, unlabeled]

  pull_request_target:
    branches: [main]
    types: [opened, synchronize, reopened, ready_for_review, labeled, unlabeled, closed]

  push:
    branches: [main]

  workflow_dispatch:

permissions: {}

jobs:
  changelog:
    permissions:
      contents: write
      pull-requests: write
      issues: read
      statuses: write

    uses: php-fast-forward/changelog/.github/workflows/changelog.yml@v0

    with:
      base-branch: main
      source: tags
      comment-mode: always
      prepare-release: true
      publish: true
```

The `v0` branch follows published `0.x` releases, including potentially breaking
minor updates. Select a full release tag or SHA when you need a fixed revision.
The example states publication intent explicitly so it also works with releases
whose default was disabled. The defaults below describe this source revision;
verify the documentation at your selected ref before adoption.

Each contribution PR adds a fragment. This workflow checks it, updates one PR
comment and creates notes for Dependabot updates. If you use Renovate, check
the [release requirements](docs/github-actions.md#renovate-fragments) first.
After contributions merge, the workflow prepares `changelog/version`. Review
that PR to update the central history and remove the consumed fragments.
The workflow never merges it for you.

### Main settings

All lifecycle inputs are optional. These are the main defaults:

| Input | Default | Purpose |
| --- | --- | --- |
| `base-branch` | Repository default branch | Release line; match the caller's event filters. |
| `fragment-directory` | `.changelog` | Pending Markdown fragments. |
| `changelog-file` | `CHANGELOG.md` | Consolidated version history. |
| `comment-mode` | `always` | Sticky PR feedback: `always`, `on-failure` or `never`. |
| `prepare-release` | `true` | Create or refresh the version PR after base pushes. |
| `publish` | `true` | Publish the approved version PR's tag/release after merge. Set `false` for a pilot. |
| `version-pr-title` | `chore(release): {repository} v{current_version} → v{next_version}` | Supports `{repository}`, `{repository_name}`, `{current_version}` and `{next_version}`. |
| `runs-on` | `'["ubuntu-latest"]'` | Linux runner labels as JSON; Bash and Git are required; Actions provision PHP. |

See the **[complete workflow and Action reference](docs/workflow-reference.md)**
for every input, type, default, secret, output and permission. The
[lifecycle guide](docs/reusable-lifecycle.md) explains event handling and
[individual recipes](docs/github-actions.md) cover custom composition.
For another release branch, adjust both event filters and `base-branch`.
See [setup](resources/workflows/README.md) and [event policies](docs/actions-event-policy.md)
before adoption.

Your project needs no PHP or Composer installation for automation. The default
token needs the repository's Actions PR-creation permission; use an optional
[GitHub App](docs/github-app.md) when generated PRs need automatic downstream CI.
Review the [approved-merge publication contract](docs/publication.md) before
merging the generated version PR.

For a trial, change `publish: true` to `publish: false` in the example above.
Merging the version PR still updates history without creating a tag or GitHub
release. Later version PRs continue from that recorded version. Restore `true`
when you are ready to publish future releases.

## 🧠 Agent skill

Manage project instructions from GitHub with [llm/skills](docs/skills.md):

```sh
composer require --dev llm/skills
composer skills:init
composer skills:add php-fast-forward/changelog
```

Approve only the intended Composer plugin. Version `skills.json` and the intended
manifest/lock changes under the project's policy; ignore the generated `.agents/`
directory and exclude it from archives. With auto-sync enabled,
`composer install` reconstructs the instructions.
The Changelog package is not a project dependency for this route.

The [project installer](docs/project-installation.md) offers the same setup.
The [skill guide](docs/skills.md) explains ownership, updates, NPX as an optional
alternative and legacy native copies. Installing instructions does not activate
an agent session; the [skill](resources/skills/fast-forward-changelog/SKILL.md)
consults the selected runtime's help and documentation.

## 🔌 Further integration

Composer installs a self-contained CLI. To work with the [development-only PHP
services](docs/adoption.md#development-only-php-services), use a source checkout
with development dependencies. See [individual Actions](docs/github-actions.md)
for custom automation and [history and templates](docs/history.md) for localized
headings and trusted PHP templates.

## 🤝 Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) and this repository's [own changelog flow](docs/self-changelog.md).
Add one fragment per observable change and run `composer check` before a PR.

## 🛡 License

MIT © 2026 [Felipe Sayao Lobato Abreu](https://github.com/coisa). See [LICENSE](LICENSE).

## 🔗 Links

[Documentation](docs/index.md) · [Packagist](https://packagist.org/packages/fast-forward/changelog) ·
[Issues](https://github.com/php-fast-forward/changelog/issues) · [Support](SUPPORT.md) ·
[Security](SECURITY.md) · [Code of Conduct](CODE_OF_CONDUCT.md)
