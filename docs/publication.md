# Publication from an approved commit

Use this guide when enabling release publication or diagnosing a refused run.
The GitHub lifecycle defaults to `publish: true`. Merging a reviewed managed
version PR starts verification, creates its exact version tag and publishes a
GitHub Release. The workflow does not merge the PR itself. Set `publish: false`
explicitly for a validation-only integration; that merge creates neither tag nor
Release. Later version PRs still advance from committed history, and enabling
publication does not retroactively publish older consolidated versions.
The [setup guide](reusable-lifecycle.md) owns the caller configuration.

Publication receives the complete approved commit SHA. It never chooses a moving
branch or calculates a second release. `CHANGELOG.md` at that exact commit is
the source of the GitHub Release body. No tracked release-plan file is required.
The caller must already have publication authority for that SHA.

`PublicationServiceInterface::publish(options, approvedSha, dryRun = false)`
returns state, version, tag, SHA, URL and ordered actions. States distinguish
maintenance, dry-run, published and unchanged. Actions are `create_tag` and
`create_release`.

## Reconstruct committed evidence

Before any remote mutation, publication verifies:

- The full target SHA resolves exactly and the central document is a regular
  tracked blob. Symbolic and submodule entries fail.
- The consolidation's scalar Git commit trailers identify the source base,
  output hash and option fingerprint. Merge targets must resolve consistent
  transaction evidence matching their exact central bytes; a squash must retain
  the trailers. Missing, conflicting or ambiguous evidence fails.
- The source base is an ancestor of the approved target. Its complete pending
  Markdown inventory consists of direct canonical regular fragments.
- Every source fragment is parsed from its exact committed blob and is absent
  from the approved target. No pending Markdown remains at that target.
- The greatest stable version from committed source history and stable tags
  ancestral to the source base establishes the current version. The complete
  source fragment set establishes SemVer impact and next version. With tag
  `v1.7.0`, source history through `1.7.1` and a patch fragment, the approved next
  version is `1.7.2`. An untagged source section does not block that progression
  or authorize publication of the older section. With no stable history or tag,
  the initial baseline is `0.0.0`.
- Notes extracted from the approved central section exactly match the complete
  canonical fragment rendering and supported history round trip. Existing
  source-base release bodies and existing reference definitions remain unchanged.
  Missing deterministic release-reference definitions are reconstructed by the
  same [footer completion contract](history.md) used during version planning,
  using stable tags ancestral to the original source base. Exact reconstructions
  of the older completion formats remain valid for already approved commits;
  arbitrary footer changes do not.
  With `resolvePullRequests` enabled, missing fragment PR references are
  recomputed from exact committed bytes, first-parent Git history, the original
  implementation head and complete PR file/commit deltas, and verified
  merged-PR API evidence before comparing the canonical notes.
  Missing reachable tagged sections
  imported during planning are taken from the reviewed approved bytes for
  `auto`/`github`, rather than fetched again during publication; `tags` retains
  its deterministic tag-derived dates and missing-note text. The central output
  hash and option fingerprint match the committed transaction.

Neither copied trailers nor a consistent hash grant publication authority.
The contextual merged-PR publisher verifies repository, branches, Bot identity,
signed original head and approved merge target before invoking its private writer.

PR-origin resolution is part of the approved option fingerprint. The local CLI
defaults that resolution to disabled; pass `--resolve-pull-requests` to match
an enabled plan. The publish Action and reusable workflow default to
`resolve-pull-requests: true`, matching version preparation; check and feedback
carry the same setting for ownership validation without doing origin discovery.
Keep that value consistent when composing operations independently.

No association snapshot, extra commit trailer or tracked plan file is added.
The publisher recomputes the evidence rather than trusting a discovered number
from mutable PR text. A complete lookup without a matching PR preserves a
description-only entry. Missing, incomplete or ambiguous evidence, or a newly
discovered reference that changes the approved notes, blocks publication before
tag/release writes. Regenerate and review a version PR with the intended setting
and current evidence; do not amend approved history to force publication.
Historical `source: tags` does not turn these PR-origin API reads off.
Origin reconstruction uses immutable source-base blobs, independently of later
staged or unstaged work at the same fragment path.

No unstaged central or fragment bytes are used. Built-in presentation can target
an older approved commit. A custom PHP template additionally requires that exact
checked-out HEAD, a canonical regular tracked path and unchanged trusted bytes
before execution. Maintenance creates no tag or release and must match genuine
format/backfill output while retaining every pending fragment unchanged. A new
release section with undeleted consumed fragments is an incomplete consolidation,
not maintenance.

## Managed PRs and squash merges

The reusable publication workflow supplies the merged PR number, its original
approved head `H` and exact merge target `M`. `MergedPublicationServiceInterface`
adds this contextual operation without changing `PublicationServiceInterface`.
The publisher verifies that GitHub links this closed, merged managed PR to both
exact identities, in the configured repository and branches, under the configured
Bot creator. The existing ownership policy verifies the head's Bot signature,
transaction settings and complete central-history-plus-fragment-deletions scope,
plus explicitly configured [generated replacements](version-pull-request.md#generated-release-files).

REST remains pinned to `2026-03-10`, which removes `merge_commit_sha` from PR
responses. A fixed GraphQL query independently binds `mergeCommit.oid` to `M`,
the same repository name and opaque global Node ID, PR number, merged state,
branches and original head. Missing, partial, failed or divergent evidence is rejected. A
legacy REST merge field, when present, must also agree; webhook/event values
alone cannot authorize the merge. See GitHub's
[breaking changes](https://docs.github.com/en/rest/about-the-rest-api/breaking-changes?apiVersion=2026-03-10).
REST base/head repository IDs must remain equal positive integers. Their
`node_id` values must also be equal nonempty strings and match GraphQL's `id`
byte for byte. Node IDs are opaque: they are never decoded, cast or derived from
the numeric ID. This common REST/GraphQL identity avoids 32-bit GraphQL integer
limits without requiring fields absent from supported Enterprise schemas. See
GitHub's [global Node ID guide](https://docs.github.com/en/enterprise-server@3.19/graphql/guides/using-global-node-ids).
For an Enterprise Server API base ending in `/api/v3`, the exact GraphQL POST
uses the same origin's `/api/graphql` endpoint; REST routes remain unchanged.

The contextual validator reads `H` through immutable GitHub object APIs. It does
not check out or fetch head code, and works after automatic branch deletion even
when `H` is absent from the local clone. Both API commit identities must match
their requested SHAs; `H`'s complete tree, the API tree for `M` and the locally
resolved complete tree for `M` must be identical. This includes files outside the
changelog. The generated source base must be an ancestor of both commits; squash
does not require `H` to be an ancestor of `M`.

Only the signed head's complete trailers supply contextual transaction metadata.
Every domain check above is then recomputed against `M`'s committed bytes, including
the whole source fragment inventory, SemVer, previous history, options and notes.
An explicit custom template must be unchanged and checked out at `M` before it
runs. The tag and Release always target `M`. Missing or stale trailers copied by
GitHub into an ordinary squash message therefore do not replace the approved
head's evidence. Mutable branch tips and PR-body metadata are never substitutes.

The generic CLI `publish --target-sha=M` and `validate(options, M)` retain their
strict commit-only contract and require matching trailers at the target or its
supported merge history. They do not infer a PR or silently enter the contextual
path. Existing injected service/validator interfaces remain compatible; adapters
without the additional contextual capability fail closed for that operation.

Contributor tests for these contracts are described in [quality checks](foundation.md).

## Remote reconciliation

The injected GitHub client reads the exact tag and release before mutation.
A conflicting tag is never moved; divergent release notes are never updated.
Annotated tags are peeled through controlled relative endpoints with cycle and
depth limits. Server-supplied object URLs are never followed.

A missing tag targets the approved SHA. A missing release uses that tag, the same
approved SHA and exact central notes, with draft, prerelease and generated-notes
flags disabled. Each creation is attempted once. Even if the response is lost,
the CLI immediately reads the exact tag or release. If the object is missing,
the CLI waits one second before a second read and two more seconds before a
third read if still missing. A conflicting object stops publication immediately.
Read errors follow the existing GitHub client policy. If all three reads miss,
verify remote state before retrying the same approved SHA. A matching tag without
its release is completed on retry. Repeating a complete publication returns unchanged.

Dry-run performs proof and remote reads without mutations. Contextual evidence
uses fixed GraphQL queries sent by POST; no GraphQL mutation, tag or Release
write is permitted during that preview.

See [local recovery](release-receipts.md), [managed PRs](version-pull-request.md)
and [workflow contracts](github-actions.md).

---

[Documentation index](index.md)
