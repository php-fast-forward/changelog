# Changelog App Worker

The Worker receives signed GitHub events and reports checks on the consumer PR.
The [central workflow](../.github/workflows/repository-app-check.yml) runs the
published PHP validator. See the [operator guide](../docs/github-app-validation.md)
for the full sequence, installation permissions and rollback.

## Run locally

Use Node.js 24 and npm in this directory. The lockfile supplies Wrangler and
the Workers Vitest plugin. The PHP package has no Node.js runtime dependency.

```sh
npm ci
npm run types
npm run check
npm run test:unit
npm run test:integration
npx --no-install wrangler deploy --env staging --dry-run
```

`types` regenerates `worker-configuration.d.ts` from `wrangler.jsonc`. Commit
that file with binding changes. The last command checks the bundle locally.
The tests use synthetic data and mock GitHub. They need no accounts, credentials
or remote bindings. Wrangler may warn that deployment secrets are absent.

For a local HTTP check, run `npm run dev` and send a POST with JSON to
`http://localhost:8787/github/webhooks`. An unsigned request must return 401.
To exercise the signed ping locally, set `WEBHOOK_SECRET` to a disposable
value in an ignored `.dev.vars` and `REPOSITORIES` to `[]`. Use the same
value to sign the exact bytes of the JSON body using GitHub's
[webhook format](https://docs.github.com/en/webhooks/using-webhooks/validating-webhook-deliveries).
Send `X-GitHub-Event: ping` and a unique `X-GitHub-Delivery`. Expect 200.
Keep local storage in `.wrangler/`. Stop the server with Ctrl+C.

## Bindings

The local and `staging` environments have separate `REPOSITORY_JOBS` bindings.
Wrangler registers `RepositoryJobs` as a SQLite-backed Durable Object using
[the class export](https://developers.cloudflare.com/durable-objects/reference/durable-objects-migrations/).
Do not mix this with legacy migration tags. Each installation and repository
pair selects its own object. No cross-repository ordering is assumed.

Configure these values privately per environment after separate authorization.
Never commit keys, real installation settings or webhook bodies.

| Name | Value |
| --- | --- |
| `APP_URL` | HTTPS origin of this Worker without a trailing slash. Set the same value as the central repository variable `CHANGELOG_APP_URL`. It is the OIDC audience. |
| `APP_ID`, `APP_PRIVATE_KEY`, `WEBHOOK_SECRET` | Consumer App numeric ID, multiline PKCS#8 PEM private key and webhook signing secret. |
| `DISPATCH_APP_ID`, `DISPATCH_PRIVATE_KEY` | Separate internal App numeric ID and multiline PKCS#8 PEM private key. |
| `DISPATCH_INSTALLATION_ID`, `DISPATCH_ACTOR_ID` | Central installation ID and dispatching bot's numeric GitHub user ID. These differ from the App ID. |
| `EXECUTOR_REPOSITORY_ID`, `EXECUTOR_SHA` | Numeric ID of `php-fast-forward/changelog` and reviewed full commit of its `main` branch. Dispatch stops when that branch advances. Review and update the pin before resuming. |
| `REPOSITORIES` | JSON array of approved public repositories. An empty array opts out all targets. |

Each entry selects one maintained branch. Use the installation and repository
IDs from GitHub. The following example uses synthetic values.

```json
[
  {
    "installation": 123,
    "repositoryId": 456,
    "repository": "example/widgets",
    "branch": "main",
    "settings": {
      "fragment-directory": "package/.changelog",
      "changelog-file": "package/CHANGELOG.md",
      "locale": "en"
    }
  }
]
```

Omit `settings` to use the [check defaults](src/settings.ts). Overrides are
strings. `generated-files` contains a JSON array encoded as a string and
`resolve-pull-requests` accepts `true` or `false` as strings. The Worker rejects
unknown options. Keep paths relative to the repository root and match the
existing managed branch, bot, labels and generated file list. Recheck affected
PRs after changing settings. The PR cannot supply a different template.

## Processing limits and recovery

- Webhook bodies are limited to 1 MiB and executor requests to 4 KiB. The
  Worker acknowledges accepted deliveries after saving and scheduling them.
  Redeliver failed webhooks from GitHub after correcting the cause.
- The alarm processes the earliest due item. A failed operation gets up to
  four retries with backoff. A dispatch whose response was lost is reconciled
  by exact job ID and trusted run metadata. A matching run must prove its
  identity before the Worker grants read access.
- The central job has 15 minutes. The Worker allows 20 minutes including
  queue time. Completed jobs expire after seven days. The latest check ID,
  head SHA, attempt and revision stay with each open PR until it changes or
  closes. Both `check_run.rerequested` and `check_suite.rerequested` can
  [start a new attempt](../docs/github-app-validation.md#run-the-check-again).
  A manual central dispatch cannot claim another job.
- To verify `main` in the public executor repository, the Worker authenticates
  `GET /repos/php-fast-forward/changelog/git/ref/heads/main` with the dispatch
  App's existing installation token. Its Actions write permission stays the
  same. GitHub API rate limits still apply. List operations stop at ten pages
  of 100 records. Investigate a rate limit or incomplete comparison before
  retrying. Never infer success from the last run on a branch.

## Upgrades and rollbacks

The Worker compares `labeled` and `unlabeled` issue event IDs for waiver and
maintenance labels. Adding and removing a label during a check invalidates
that attempt even if the final label list is unchanged.

Changing how a revision is identified can invalidate checks in progress.
Drain pending work before switching versions, including accepted suite reruns
that older Workers cannot process. If interrupted, verify the current PR head
and request a fresh check using a rerun supported by the active version.
The Worker deduplicates redeliveries with the same delivery ID.
