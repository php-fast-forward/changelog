# Fast Forward Changelog

Automate changelog checks, version PRs and approved publication on GitHub.
Contributors write independent `.changelog/*.md` fragments; the version
workflow consolidates them into `CHANGELOG.md`.

## Start here

| Task | Guide |
| --- | --- |
| Set up GitHub automation | [Guided project setup](project-installation.md) → [Reusable lifecycle](reusable-lifecycle.md) |
| Contribute to an existing project | [Add and check a fragment](cli-fragments.md) |
| Install the CLI | [Local and global installation](adoption.md) |
| Manage project instructions from GitHub | [Skill installation](skills.md) → [Composer lifecycle](composer-skills.md) |
| Develop PHP services in a source checkout | [Source services](adoption.md) → [Dependencies](dependencies.md) |

## Automation and releases

- [Reusable lifecycle](reusable-lifecycle.md), the complete
  [workflow and Action parameter reference](workflow-reference.md),
  [individual recipes](github-actions.md) and [workflow map](automation-map.md)
- [Validate public PRs with the Changelog App](github-app-validation.md) without a caller workflow
- [GitHub App credentials for existing workflows](github-app.md) and [validation policies](policies.md)
- [GitHub Actions event policy setup and blocked runs](actions-event-policy.md)
- [Version PRs and title customization](version-pull-request.md),
  [approved publication](publication.md) and [local transaction recovery](release-receipts.md)
- [History, formatting and templates](history.md), [Compiled distribution](phar.md)
  and [fragment/versioning specifications](specification/index.md)

## Advanced integration and contribution

- [Source namespaces and API migrations](source-layout.md),
  [dependency contracts](dependencies.md) and [Git/GitHub adapter choices](integration-dependencies.md)
- [Composer skill updates, trust and removal](composer-skills.md)
- [Contributor quality gates](foundation.md), [this repository's changelog flow](self-changelog.md)
  and [instruction map](instruction-map.md)
- [Documentation build and source map](documentation.md)

The generated site's namespace sidebar contains the PHP API reference from
`src/` PHPDoc. Use it for signatures alongside the task guides above.
