# Repository validation scope

`ci-impact.mjs` is the internal classifier used by `repository-impact.yml` for
the tests and documentation workflows. It requires Node.js and Git on the Linux
runner; it is excluded from the Composer archive and packaged CLI.

The workflow checks out complete history with read-only permissions and no
persisted credentials. It reads the helper's regular blob from the immutable PR
base, never the contributor's merge-ref copy. On a main push or manual run, the
selected event commit is used. The workflow's `FF_CLASSIFIER_SHA` must be a full
commit identity and match the PR base. If the protected revision has no helper
(first adoption), or its mode/type is unsupported, static Bash selects full
validation without executing any helper. Git failures fail the decision job.
The verified blob runs from a temporary `.mjs` file removed on exit; no dependency
from the PR is installed in this job. Changes to the helper itself still select
full validation through the existing protected policy.

The workflow sets `FF_MANAGED` to `true` for PRs from this repository's
`changelog/version` branch. It selects full runtime and documentation checks
including Windows before loading the classifier, even if the executable is
unchanged. Other PRs pass these inputs to the helper.

| Input | Meaning |
| --- | --- |
| `FF_EVENT` | Original event name; only `pull_request` permits selective execution. |
| `FF_BASE_SHA`, `FF_HEAD_SHA` | Complete immutable 40-character Git identities from the PR event. |
| `GITHUB_OUTPUT` | Runner output file receiving Boolean `runtime`, `documentation` and `windows` values. |
| `GITHUB_STEP_SUMMARY` | Runner summary file receiving the static explanation of the selected scope. |

Run `node .github/scripts/ci-impact.mjs` from the checked-out repository only with
those explicit output files. The helper reads the complete merge-base diff with
renames disabled, NUL-delimited paths and file modes. It neither fetches from a
network nor executes changed files. Its only writes append to the two runner files.

Ordinary changelog and editorial files do not require package tests; guides and
their assets require documentation. A fixed allowlist of Linux composite/reusable
orchestration, its local helpers and dedicated workflow fixtures requires Linux
runtime, workflow, coverage, packaging and action checks, without the unrelated
Windows Git/publication suites. Every changed path must qualify; mixed changes
retain the most conservative scope across the complete PR.

Source, shipped resources, dependencies, packaging, shared fixtures, CI selection
and release qualification files, runner configuration and unknown paths require
all three decisions. Archive-only changes remain full Windows validation: the
classifier does not yet prove unchanged runtime inputs for a smaller Windows
installation smoke. Symlinks, executable modes, gitlinks, malformed or empty
comparisons and unsupported path encodings also require full validation. Git
output is bounded to 8 MiB and 30 seconds. Main pushes, manual runs, missing
identities or failed comparisons choose full validation.

Each existing Windows context stays visible. When `windows` is false, its matrix
entry uses Ubuntu only to explain that no Windows tests ran; it does not install
PHP/dependencies or run the Windows suites. The Windows aggregate still requires
the entire matrix to succeed. Linux source quality and 100% source-line coverage
remain unchanged. Full release qualification additionally requires `windows=true`
and exact compiled artifact parity.

Platform tests check out the PR event's exact head or, for other events, the
selected event commit. A managed manual dispatch must separately prove that this
commit equals its approved version head; the input cannot select arbitrary code
for the tests job before that proof completes.

If the helper itself fails or omits an output, dependent jobs fail their first
step. A protected classifier predating the Windows decision receives
`windows=true`; adopting this policy therefore validates Windows fully once
before the new protected base can select it. Outputs are published only after
the protected helper succeeds. Repair the classifier or Git checkout and rerun
the workflow. Never edit the outputs to obtain a passing required check. Contribution and signed version
checks run independently of the classifier.

To roll back selection, make every protected classification return `windows=true`
and keep the existing matrix. Changes to this policy already select full
validation; no settings, required contexts or permissions need to change.

Only [release preparation](../../docs/phar.md) on the current `main` can build
a PHAR after the source checks pass and the preview identifies a release or
history maintenance.
Ordinary PRs use the tracked executable for packaging tests. Managed version
PRs must verify the committed executable against the original qualified artifact
regardless of which paths changed.

Verify locally with `node --test tests/Workflow/ci-impact.test.mjs` and
`composer test:workflows`, then actionlint the three repository workflows.
The fixtures use disposable Git repositories and synthetic identities without
real credentials, consumer installations or publication.
