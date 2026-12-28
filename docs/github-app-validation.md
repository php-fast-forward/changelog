# Validate pull requests with the Changelog App

The organization owner installs the App once. The operator enables each public
repository separately. Contributors keep writing [fragments](cli-fragments.md)
and see **Changelog App** in the pull request's **Checks** tab. The repository
needs no Changelog workflow, runner, Composer dependency or Cloudflare account.

This integration only validates contributions. Keep existing required checks
and the [release workflow](reusable-lifecycle.md) in place. The App cannot edit
files, approve or merge PRs, create tags or publish releases. For credentials
inside an existing caller, use [automatic CI with a GitHub App](github-app.md).

**Deployment status.** The staging Worker is active. The two private Apps
are limited to the test repository and the central executor, respectively.
[The test PR](https://github.com/php-fast-forward/changelog-app-test/pull/1)
failed for a missing fragment and passed after the contributor added it.
Other cases still need verification. No other repositories have migrated.

## Follow one pull request

Suppose a contributor opens a PR without a fragment.

1. GitHub sends a signed event to `POST /github/webhooks`. The Cloudflare
   Worker verifies the signature and repository selection. It saves the work
   in a SQLite-backed Durable Object for that installation and repository.
   HTTP `202` acknowledges receipt. Validation is still pending.
2. The Worker reads the current PR, records the base and head commits, and
   creates a queued check on the head. It asks GitHub to run the existing
   [central workflow](https://github.com/php-fast-forward/changelog/blob/main/.github/workflows/repository-app-check.yml).
   The [dispatch request](https://docs.github.com/en/rest/actions/workflows#create-a-workflow-dispatch-event)
   selects the central `main` branch and passes a job ID. The YAML stays in
   `php-fast-forward/changelog`.
3. GitHub starts a temporary Ubuntu runner. It proves its identity to the
   Worker with [OpenID Connect](https://docs.github.com/en/actions/reference/security/oidc)
   and claims that job. The Worker checks the workflow revision, actor and run
   before granting temporary read access to the target repository.
4. Git fetches the public PR ref from the base repository without credentials.
   The runner verifies the exact commit and treats it as data. Only the approved
   Changelog PHAR receives the read token. It validates the PR against the
   recorded base without running the contributor's workflow, Composer scripts
   or PHP templates.
5. The runner reports the result to the Worker. The Worker checks that the PR,
   commits and attempt still match and completes the consumer's check. Here the
   check fails. Adding a fragment and pushing a new commit starts another
   check. A late result from the first commit cannot approve the second one.

## Run the check again

Open the PR's **Checks** tab, expand **Fast Forward Changelog**, select
**Changelog App** and click **Re-run all checks**. This sends
`check_suite.rerequested`. The Worker verifies `check_suite.app.id` and
only retries checks it already tracks for the current PR head matching
`check_suite.head_sha`. A request for an individual check still works through
`check_run.rerequested`.

## Configure the service after approval

Start with one public test repository containing synthetic data. Confirm
[Actions usage terms](https://docs.github.com/en/site-policy/github-terms/github-terms-for-additional-products-and-features#actions)
before using hosted runners for other projects. Public runner logs and
artifacts are visible to others. Keep private repositories out of this setup.

| Identity | Installation and permissions |
| --- | --- |
| Changelog App | Selected consumer repositories. Read contents, pull requests, issues and metadata. Write checks. |
| Internal dispatch App | Only `php-fast-forward/changelog`. Write Actions and read metadata. Leave its webhook disabled. |
| Central workflow job | Read central contents and request an OIDC token. The Worker issues separate read access scoped to one target. |

1. Review the central workflow and pinned PHP runtime. GitHub requires the
   [workflow on the default branch](https://docs.github.com/en/actions/reference/workflows-and-actions/events-that-trigger-workflows#workflow_dispatch).
   Record the approved executor SHA and verify the release, commit and PHAR
   digest together. Recheck these pins before changing either version.
2. Register the two Apps with the permissions above. Install the dispatcher
   on the central repository. Keep both private keys and the webhook secret
   in [Worker secrets](https://developers.cloudflare.com/workers/configuration/secrets/).
   Never copy these secrets into consumer repositories or workflow inputs.
3. Follow the [Worker configuration guide](https://github.com/php-fast-forward/changelog/blob/main/worker/README.md)
   for the `staging` bindings, App identities and approved executor. Set the
   central repository variable `CHANGELOG_APP_URL` and Worker `APP_URL` to the
   same HTTPS origin, such as `https://checks.example.org`, without a path or
   trailing slash. Deploy the reviewed revision only after approval. Record
   the deployment ID and verify the endpoint before enabling delivery.
4. Set the Changelog App webhook URL to `https://<worker-host>/github/webhooks`.
   Select JSON and subscribe to pull requests, pushes and check runs. With
   Checks write access, the App automatically receives
   [check suite events](https://docs.github.com/en/webhooks/webhook-events-and-payloads#check_suite).
   Verify the signed ping and installation events. Install the App on the
   chosen repository and confirm the permissions GitHub actually granted.
5. Add the installation and repository IDs to `REPOSITORIES` with the reviewed
   base branch and settings. Match the existing [check inputs](workflow-reference.md),
   including paths, waiver and maintenance labels, managed branch, bot identity
   and generated files. An organization-wide installation still requires a
   separate entry per repository. Resolve unsupported settings before opting in.

## Verify, migrate and recover

Open a PR with a missing fragment, then push a valid one. Compare the results
against the existing workflow with the same settings and commit pair. Record
the two PR checks, their head SHAs, the central runs and the Worker version.
Repeat for a fork, custom paths, waiver grant and removal, maintenance and a
signed version PR. Confirm the App's check appears on the actual PR, especially
for [forks](https://docs.github.com/en/rest/checks/runs#create-a-check-run).

Test duplicate delivery, rerun, cancellation, base changes and revoked access.
Before changing a branch rule, verify both the check name and its source App,
compare costs and failure rates, and rehearse rollback. Keep the old required
checks until a maintainer separately approves migration.

| Symptom | What to check |
| --- | --- |
| No check | Check the installation, repository entry, base branch and webhook delivery. GitHub requires [redelivery of failed events](https://docs.github.com/en/webhooks/using-webhooks/handling-failed-webhook-deliveries) after recovery. |
| Queued or timed out | Match the central run to the job ID. Check the Actions policy, approved SHA, dispatcher identity and Worker URL. Request a rerun from the consumer check after fixing the cause. |
| Unexpected result | Compare the PR's current head, base, labels and settings with the reviewed inputs. A central run alone cannot satisfy a consumer check. |

For key rotation, provision a replacement, update the corresponding Worker
secret, verify a fresh check and revoke the old key. Coordinate webhook secret
changes on both sides and redeliver any missed events.

To roll back, first restore or verify the previous required CI. Stop accepting
new work, let active checks finish or cancel them while access remains, then
remove the repository entry and revoke installation access. Preserve audit
records. Check stored data compatibility before reverting Worker code.

## Why run PHP in Actions?

| Design | Operational tradeoff |
| --- | --- |
| **Worker and central Actions** | Reuses the published PHAR, PHP 8.3, Git and Bash on a temporary machine. Measure runner queue time and billed minutes. |
| Native PHP service | Supports the same runtime but requires operating an HTTPS endpoint and isolating jobs. |
| PHP/WASM in the Worker | Needs proof of PHAR, extension, Git and filesystem support within bundle and CPU limits. [WASI support is partial](https://developers.cloudflare.com/workers/runtime-apis/webassembly/). |
| Worker and isolated PHP service | Keeps webhook processing intact if central Actions cannot serve a project. Compare existing hosting with [Cloudflare Containers](https://developers.cloudflare.com/containers/platform/pricing/), which require Workers Paid. |

For example, 1,000 validations at two billed minutes each consume 2,000
runner minutes. [Standard hosted runners](https://docs.github.com/en/billing/concepts/product-billing/github-actions)
are free for eligible public repositories. A private executor with no remaining
allowance would cost $12 for [two-core Linux x64](https://docs.github.com/en/billing/reference/actions-runner-pricing)
at $0.006 per minute.

[Workers Free](https://developers.cloudflare.com/workers/platform/pricing/) allows
100,000 requests per day and 10 ms of CPU per invocation. Workers Paid starts
at $5 per account per month. Measure authentication CPU, retry volume and
[Durable Object usage](https://developers.cloudflare.com/durable-objects/platform/pricing/)
separately. Report sample size, median and 95th-percentile time to completion,
failures and cost per validation before expanding access.

---

[Documentation index](index.md)
