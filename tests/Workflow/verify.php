<?php

declare(strict_types=1);

use FastForward\Changelog\Tests\Workflow\IntegrationDiagnosticsFixture;
use FastForward\Changelog\Tests\Workflow\WindowsPartitionFixture;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

/** Fails a fixture assertion without allowing an external operation to recover it. */
function verifyWorkflow(bool $valid, string $message): void
{
    if (! $valid) {
        throw new RuntimeException($message);
    }
}

/** Selects a named step so adding authentication cannot silently redirect a fixture to another operation. */
function workflowStep(array $job, string $name): array
{
    foreach ($job['steps'] as $step) {
        if (($step['name'] ?? null) === $name) {
            return $step;
        }
    }

    throw new RuntimeException('Missing workflow step: ' . $name);
}

/** Executes actual workflow Bash guards with disposable outputs and forbidden daemon operations. */
function workflowGuard(string $source, string $directory, array $environment, int $expected): string
{
    $output = $directory . '/output-' . bin2hex(random_bytes(6));
    $process = new Process(['bash', '-c', $source], $directory, [
        'GH_TOKEN' => 'synthetic-fixture-token', 'GITHUB_TOKEN' => false,
        'GH_HOST' => false,
        'BASH_ENV' => $directory . '/daemon-mock', 'GITHUB_OUTPUT' => $output,
        ...$environment,
    ]);
    $process->setTimeout(10);
    $status = $process->run();
    verifyWorkflow($expected === $status, 'Workflow guard returned unexpected status: ' . $process->getErrorOutput());
    foreach (['FF_AUTH_PRIVATE_KEY', 'FF_AUTH_TOKEN'] as $secret) {
        verifyWorkflow(
            '' === ($environment[$secret] ?? '') || ! str_contains(
                $process->getOutput() . $process->getErrorOutput(),
                $environment[$secret],
            ),
            'Authentication diagnostics must not reveal a credential.',
        );
    }

    return is_file($output) ? file_get_contents($output) : '';
}

/** Executes the actual inline JavaScript with an isolated SDK double; errors must produce no outputs. */
function workflowScriptGuard(
    string $source,
    string $directory,
    array $environment,
    array $snapshot,
    int $expected,
): array {
    $harness = <<<'JS_WRAP'
    const outputs = {};
    const requests = [];
    const context = { repo: { owner: 'fixture', repo: 'consumer' } };
    const core = { setOutput: (name, value) => { outputs[name] = value; } };
    const github = { rest: { pulls: { get: async (request) => {
      requests.push(request);
      if (process.env.FF_FIXTURE_API_FAILURE === '1') throw new Error('Synthetic API failure');

      return { data: JSON.parse(process.argv[2]) };
    } }, repos: {
      listTags: () => {}
    } }, paginate: async (method, request) => {
      if (method !== github.rest.repos.listTags) throw new Error('Unexpected paginated endpoint');
      requests.push(request);
      if (process.env.FF_FIXTURE_API_FAILURE === '1') throw new Error('Synthetic API failure');
      return JSON.parse(process.argv[2]).tags;
    } };
    const AsyncFunction = Object.getPrototypeOf(async function () {}).constructor;
    new AsyncFunction('github', 'context', 'core', process.argv[1])(github, context, core)
      .catch(() => { process.exitCode = 1; })
      .finally(() => process.stdout.write(JSON.stringify({ outputs, requests })));
    JS_WRAP;
    $process = new Process(['node', '-e', $harness, $source, json_encode($snapshot, JSON_THROW_ON_ERROR)], $directory, [
        'GH_TOKEN' => false, 'GITHUB_TOKEN' => false, 'GH_HOST' => false,
        ...$environment,
    ]);
    $process->setTimeout(10);
    $status = $process->run();
    verifyWorkflow($expected === $status, 'Workflow script returned unexpected status: ' . $process->getErrorOutput());
    $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    verifyWorkflow(0 === $expected || [] === $result['outputs'], 'Failed guards must never authorize an output.');
    foreach ($result['requests'] as $request) {
        verifyWorkflow(
            ['owner' => 'fixture', 'repo' => 'consumer', ...match (true) {
                isset($request['per_page']) => ['per_page' => 100],
                default => ['pull_number' => 7],
            }] === $request,
            'SDK requests must target the exact consumer PR.',
        );
    }

    return $result;
}

$root = dirname(__DIR__, 2);
$feedback = Yaml::parseFile($root . '/.github/workflows/changelog-pr-status.yml');
$lifecycle = Yaml::parseFile($root . '/.github/workflows/changelog.yml');
$repository = Yaml::parseFile($root . '/.github/workflows/repository-changelog.yml');
$repositoryCi = Yaml::parseFile($root . '/.github/workflows/repository-ci.yml');
$repositoryDocumentation = Yaml::parseFile($root . '/.github/workflows/repository-documentation.yml');
$assertions = 0;

$assertions += IntegrationDiagnosticsFixture::verify($root, $repositoryCi['jobs']['tests']);
$assertions += WindowsPartitionFixture::verify($root, $repositoryCi['jobs']);

$consumerData = workflowStep($feedback['jobs']['status'], 'Check Out Consumer Data Without Executing It');
verifyWorkflow(
    'actions/checkout@v7.0.1' === $consumerData['uses']
        && true === ($consumerData['with']['allow-unsafe-pr-checkout'] ?? false)
        && '${{ github.repository }}' === $consumerData['with']['repository']
        && '${{ inputs.head-sha }}' === $consumerData['with']['ref']
        && 'project' === $consumerData['with']['path']
        && false === $consumerData['with']['persist-credentials']
        && false === ($consumerData['with']['submodules'] ?? null)
        && false === ($consumerData['with']['lfs'] ?? null),
    'Checkout v7 must permit immutable fork data without enabling credentials, submodules or LFS.',
);
++$assertions;
foreach ($feedback['jobs']['status']['steps'] as $step) {
    if (isset($step['uses'])) {
        verifyWorkflow(
            in_array($step['uses'], [
                'actions/github-script@v9.0.0', 'actions/checkout@v7.0.1',
                './.changelog-runtime/.github/actions/github-auth',
                './.changelog-runtime/.github/actions/pr-status',
            ], true),
            'Fork data must never introduce a consumer action or an unreviewed executable dependency.',
        );
        ++$assertions;
    }
    if (isset($step['run']) || isset($step['with']['script'])) {
        verifyWorkflow(
            in_array($step['name'], [
                'Resolve Trusted Context And Immutable Comparison', 'Select Consumer Checkout',
                'Preserve The Contribution Gate Failure',
            ], true),
            'Only the snapshot guard, trusted path selector and gate-result step may execute inline code in the fork-data job.',
        );
        ++$assertions;
    }
}
foreach (glob($root . '/.github/workflows/*.yml') as $path) {
    foreach (Yaml::parseFile($path)['jobs'] as $jobName => $job) {
        foreach ($job['steps'] ?? [] as $step) {
            if ($step['with']['allow-unsafe-pr-checkout'] ?? false) {
                verifyWorkflow(
                    'changelog-pr-status.yml' === basename($path)
                        && 'status' === $jobName && $consumerData === $step,
                    'The fork-checkout opt-in must never spread beyond the trusted data-validation step.',
                );
                ++$assertions;
            }
        }
    }
}

foreach ([
    'changelog',
    'changelog-check',
    'changelog-pr-status',
    'changelog-version',
    'changelog-publish',
] as $workflowName) {
    $workflow = Yaml::parseFile($root . '/.github/workflows/' . $workflowName . '.yml');
    $referenceInput = $workflow['on']['workflow_call']['inputs']['resolve-pull-requests'];
    verifyWorkflow(
        'boolean' === $referenceInput['type'] && true === $referenceInput['default'],
        $workflowName . ' must expose the enabled reference policy as a boolean.',
    );
    ++$assertions;
}

foreach (['check', 'feedback', 'version', 'validate-version', 'publish'] as $jobName) {
    verifyWorkflow(
        '${{ inputs.resolve-pull-requests }}' === $lifecycle['jobs'][$jobName]['with']['resolve-pull-requests'],
        $jobName . ' must receive the same release-evidence reference policy.',
    );
    ++$assertions;
}

$statusAction = Yaml::parseFile($root . '/.github/actions/pr-status/action.yml');
verifyWorkflow(
    true === $statusAction['inputs']['head-sha']['required']
        && ! array_key_exists('value', $statusAction['inputs']['head-sha'])
        && '${{ inputs.head-sha }}' === $statusAction['runs']['steps'][1]['env']['FF_INPUT_HEAD_SHA']
        && '${{ steps.run.outputs.head-sha }}' === $statusAction['outputs']['head-sha']['value'],
    'PR status must accept the exact head as an input and expose step expressions only as outputs.',
);
++$assertions;

foreach (['check', 'pr-status', 'version', 'publish'] as $actionName) {
    $action = Yaml::parseFile($root . '/.github/actions/' . $actionName . '/action.yml');
    verifyWorkflow(
        'true' === $action['inputs']['resolve-pull-requests']['default']
            && '${{ inputs.resolve-pull-requests }}' === $action['runs']['steps'][1]['env']['FF_INPUT_RESOLVE_PULL_REQUESTS']
            && str_contains(
                $action['runs']['steps'][1]['run'],
                '"--resolve-pull-requests=$FF_INPUT_RESOLVE_PULL_REQUESTS"',
            ),
        $actionName . ' must pass its reference policy directly to the CLI.',
    );
    ++$assertions;
}

verifyWorkflow(
    'Repository: Tests' === $repositoryCi['name']
        && $repositoryCi['name'] === workflowStep(
            $repositoryCi['jobs']['coverage-report'],
            'Compare And Summarize Line Coverage',
        )['with']['artifact_download_workflow_names'],
    'Coverage must resolve artifacts from the renamed repository CI workflow.',
);
verifyWorkflow(
    'Fresh Composer Installations (${{ matrix.dependencies }})' === $repositoryCi['jobs']['packaging']['name']
        && ['highest', 'lowest'] === $repositoryCi['jobs']['packaging']['strategy']['matrix']['dependencies']
        && '${{ matrix.check }}' === $repositoryCi['jobs']['tests']['name']
        && [
            'PHP 8.3 (ubuntu-latest)',
            'PHP 8.4 (ubuntu-latest)',
            'PHP 8.5 (ubuntu-latest)',
            'PHP 8.5 (ubuntu-24.04-arm)',
        ] === array_column(
            array_filter($repositoryCi['jobs']['tests']['strategy']['matrix']['include'],
                static fn(array $row): bool => 'windows-latest' !== $row['os']),
            'check',
        )
        && 'PHP 8.5 (windows-latest)' === $repositoryCi['jobs']['windows']['name'],
    'Repository CI must preserve existing check names and add the supported PHP versions.',
);
$assertions += 2;

verifyWorkflow(
    [
        'pull_request' => [
            'branches' => ['main'],
            'types' => ['opened', 'synchronize', 'reopened', 'ready_for_review', 'labeled', 'unlabeled'],
        ],
        'pull_request_target' => ['branches' => ['main'], 'types' => ['opened', 'synchronize', 'reopened', 'closed']],
        'push' => ['branches' => ['main']],
    ] === array_diff_key($repository['on'], ['workflow_dispatch' => true])
        && ['dependabot-pull-request', 'dependabot-head-sha']
            === array_keys($repository['on']['workflow_dispatch']['inputs'] ?? []),
    'The internal caller preserves contribution/publication events and limits manual recovery inputs.',
);
$repositoryCheck = $repository['jobs']['check'];
$repositoryLifecycle = $repository['jobs']['changelog'];
$nativeVersion = workflowStep($repository['jobs']['version'], 'Prepare the signed version PR without compiling');
verifyWorkflow(
    '${{ jobs.compiled.outputs.artifact }}' === $repositoryCi['on']['workflow_call']['outputs']['artifact']['value']
        && '${{ needs.candidate.outputs.artifact }}' === $repositoryCi['jobs']['compiled']['outputs']['artifact']
        && str_contains($nativeVersion['run'], 'php bin/changelog github version')
        && str_contains($nativeVersion['run'], '--generated-files=')
        && str_contains($nativeVersion['if'], "steps.existing.outputs.reused != 'true'")
        && str_contains($repository['jobs']['version']['outputs']['head-sha'], 'steps.existing.outputs.head-sha')
        && str_contains(
            workflowStep($repository['jobs']['refresh-version'], 'Refresh the same signed version transaction')['run'],
            '--pull-request="$FF_PR" --expected-head-sha="$FF_HEAD"',
        )
        && 'version' === $repository['jobs']['qualify-version']['needs']
        && ['version', 'qualify-version'] === $repository['jobs']['refresh-version']['needs']
        && '${{ needs.refresh-version.outputs.head-sha }}' === $repository['jobs']['feedback']['with']['head-sha']
        && '${{ github.sha }}' === $repository['jobs']['feedback']['with']['base-sha'],
    'Only a signed managed PR may enter qualification; the native writer retains generated-file ownership and final-head feedback.',
);
++$assertions;
verifyWorkflow(
    'Repository: Changelog' === $repository['name']
        && 'Check Contribution' === $repositoryCheck['name']
        && 'Check Changelog' === Yaml::parseFile(
            $root . '/.github/workflows/changelog-check.yml',
        )['jobs']['changelog']['name']
        && './.github/workflows/changelog-check.yml' === $repositoryCheck['uses']
        && "github.event_name == 'pull_request'" === $repositoryCheck['if']
        && ['contents' => 'read', 'pull-requests' => 'read', 'issues' => 'read'] === $repositoryCheck['permissions']
        && ! isset($repositoryCheck['secrets']),
    'The PR route must preserve its exact required context, read-only token and direct modular call without secrets.',
);
verifyWorkflow(
    './.github/workflows/changelog.yml' === $repositoryLifecycle['uses']
        && str_contains($repositoryLifecycle['if'], "github.event_name == 'pull_request_target'")
        && str_contains($repositoryLifecycle['if'], 'inputs.dependabot-pull-request || inputs.dependabot-head-sha')
        && '${{ fromJSON(format(\'{0}\', inputs.dependabot-pull-request || 0)) }}' === $repositoryLifecycle['with']['dependabot-pull-request']
        && false === $repositoryLifecycle['with']['prepare-release']
        && true === $repositoryLifecycle['with']['publish']
        && 'main' === $repositoryLifecycle['with']['base-branch']
        && '${{ vars.CHANGELOG_AUTOMATION_ACTOR || \'github-actions[bot]\' }}'
            === $repositoryLifecycle['with']['automation-actor'],
    'Trusted PR events use the local facade; qualified main uses the existing immutable-base native preparation action.',
);
verifyWorkflow(
    ! isset($repository['concurrency']) && ! isset($repositoryLifecycle['concurrency'])
        && ! isset($lifecycle['concurrency'])
        && 'check-changelog-${{ github.repository }}-${{ github.event.pull_request.number }}'
            === $repositoryCheck['concurrency']['group']
        && true === $repositoryCheck['concurrency']['cancel-in-progress'],
    'Only the read-only check caller may hold a cancellation lock; trusted facade calls must delegate their locks.',
);
$versionLock = Yaml::parseFile($root . '/.github/workflows/changelog-version.yml')['jobs']['changelog']['concurrency'];
$publicationLock = Yaml::parseFile(
    $root . '/.github/workflows/changelog-publish.yml',
)['jobs']['changelog']['concurrency'];
verifyWorkflow(
    $versionLock === $publicationLock
        && 'changelog-${{ inputs.repository || github.repository }}-${{ inputs.base-branch }}' === $versionLock['group']
        && false === $versionLock['cancel-in-progress'],
    'Preparation and publication must serialize only at the shared module lock without cancelling each other.',
);
verifyWorkflow(
    'changelog-dependabot-${{ inputs.repository || github.repository }}-${{ inputs.pull-request }}'
        === Yaml::parseFile(
            $root . '/.github/workflows/changelog-dependabot.yml',
        )['jobs']['changelog']['concurrency']['group']
        && 'changelog-feedback-${{ github.repository }}-${{ inputs.pull-request }}' === $feedback['concurrency']['group'],
    'Fragment and feedback operations must keep separate lock namespaces from the approved release transaction.',
);
$assertions += 2;
foreach (['version', 'tag', 'sha'] as $output) {
    verifyWorkflow(
        '${{ jobs.publish.outputs.' . $output . ' }}' === $lifecycle['on']['workflow_call']['outputs']['published-' . $output]['value'],
        'Published identity must originate in publication rather than version preparation.',
    );
    ++$assertions;
}
foreach ([
    'check-changelog',
    'dependabot-changelog',
    'release-changelog',
    'publish-changelog',
    'tests',
    'docker-cli',
] as $retired) {
    verifyWorkflow(
        ! is_file($root . '/.github/workflows/' . $retired . '.yml'),
        'Previous internal workflows must not compete with the single repository caller: ' . $retired,
    );
    ++$assertions;
}
verifyWorkflow(
    13 === count(glob($root . '/.github/workflows/*.yml')),
    'The seven public contracts and six repository workflows must remain distinct.',
);
$assertions += 6;

verifyWorkflow(
    'Repository: Documentation' === $repositoryDocumentation['name']
        && ['contents' => 'read'] === $repositoryDocumentation['permissions']
        && ['pull_request', 'push', 'workflow_dispatch'] === array_keys($repositoryDocumentation['on'])
        && ['main'] === $repositoryDocumentation['on']['push']['branches']
        && ['impact', 'documentation'] === array_keys($repositoryDocumentation['jobs']),
    'Documentation must build repository sources with read-only permissions and no publication job.',
);
$documentation = $repositoryDocumentation['jobs']['documentation'];
verifyWorkflow(
    'ubuntu-latest' === $documentation['runs-on']
        && ! isset($documentation['permissions'])
        && ! isset($documentation['secrets'])
        && false === workflowStep($documentation, 'Check Out Repository')['with']['persist-credentials']
        && 'composer --no-plugins docs:build' === workflowStep(
            $documentation,
            'Build Guides And PHP API Reference',
        )['run'],
    'The documentation runner must build the checked-out revision without persisted repository credentials.',
);
$documentationArtifact = workflowStep($documentation, 'Upload Documentation Preview');
verifyWorkflow(
    1 === preg_match(
        '~\Aactions/upload-artifact@v(?:0|[1-9][0-9]*)(?:\.(?:0|[1-9][0-9]*)){2}\z~',
        $documentationArtifact['uses'],
    )
        && '.build/docs' === $documentationArtifact['with']['path']
        && 'error' === $documentationArtifact['with']['if-no-files-found']
        && 14 === $documentationArtifact['with']['retention-days']
        && str_contains(
            workflowStep($documentation, 'Require Rendered Guides And API')['run'],
            'test -s .build/docs/namespaces/fastforward-changelog.html',
        ),
    'Documentation must require actual rendered output and upload that site as an artifact.',
);
$assertions += 3;

// Public entrypoints preserve caller runner selection except hosted manual fragment recovery.
foreach (['changelog', 'changelog-check', 'changelog-dependabot', 'changelog-history',
    'changelog-pr-status', 'changelog-publish', 'changelog-version'] as $entrypoint) {
    $workflow = Yaml::parseFile($root . '/.github/workflows/' . $entrypoint . '.yml');
    $runner = $workflow['on']['workflow_call']['inputs']['runs-on'] ?? [];
    verifyWorkflow(
        'string' === ($runner['type'] ?? null) && '["ubuntu-latest"]' === ($runner['default'] ?? null),
        $entrypoint . ': caller-selectable runner with hosted default is required.',
    );
    ++$assertions;
    foreach ($workflow['jobs'] as $job) {
        $jobRunner = 'changelog-dependabot' === $entrypoint
            ? '${{ fromJSON(github.event_name == \'workflow_dispatch\' && \'["ubuntu-latest"]\' || inputs.runs-on) }}'
            : '${{ fromJSON(inputs.runs-on) }}';
        verifyWorkflow(
            isset($job['uses'])
                ? '${{ inputs.runs-on }}' === ($job['with']['runs-on'] ?? null)
                : $jobRunner === ($job['runs-on'] ?? null),
            $entrypoint . ': runner routing must match the public contract.',
        );
        ++$assertions;
    }
}

// Resolve actual nested workflow contracts and verify that the caller never withholds a required permission.
foreach ([$feedback, $lifecycle, $repository] as $workflow) {
    foreach ($workflow['jobs'] as $name => $job) {
        if (! isset($job['uses'])) {
            continue;
        }
        verifyWorkflow(
            str_starts_with($job['uses'], './.github/workflows/'),
            'Nested runtime must resolve at the called revision.',
        );
        $called = Yaml::parseFile($root . '/' . substr($job['uses'], 2));
        $contract = $called['on']['workflow_call'];
        $provided = $job['with'] ?? [];
        $unknown = array_diff(array_keys($provided), array_keys($contract['inputs'] ?? []));
        verifyWorkflow([] === $unknown, $name . ': unknown inputs.');
        foreach ($contract['inputs'] ?? [] as $key => $input) {
            verifyWorkflow(
                ! ($input['required'] ?? false) || array_key_exists((string) $key, $provided),
                $name . ': missing ' . $key,
            );
        }
        foreach ($called['jobs'] as $child) {
            foreach ($child['permissions'] ?? [] as $permission => $level) {
                $ranks = ['none' => 0, 'read' => 1, 'write' => 2];
                verifyWorkflow(
                    $ranks[$job['permissions'][$permission] ?? 'none'] >= $ranks[$level],
                    $name . ': withheld permission ' . $permission,
                );
            }
        }
        ++$assertions;
    }
}

$dependabot = Yaml::parseFile($root . '/.github/workflows/changelog-dependabot.yml');
$fragment = $dependabot['jobs']['changelog'];
$runtime = workflowStep($fragment, 'Check Out The Called Workflow Runtime');
$operation = workflowStep($fragment, 'Run The Shared Dependency Action');
$lifecycleFeedback = $lifecycle['jobs']['feedback'];
verifyWorkflow(
    '${{ fromJSON(toJSON(job)).workflow_sha }}' === $runtime['with']['ref']
        && '${{ fromJSON(toJSON(job)).workflow_repository }}' === $runtime['with']['repository']
        && false === $runtime['with']['persist-credentials'],
    'Privileged Dependabot runtime must use the trusted workflow commit, never a stale PR base snapshot.',
);
verifyWorkflow(
    '${{ steps.operation.outputs.head-sha }}' === $fragment['outputs']['head-sha']
        && 'operation' === $operation['id']
        && './.changelog-runtime/.github/actions/dependabot' === $operation['uses'],
    'Dependabot must forward the fragment action head for same-run feedback.',
);
verifyWorkflow(
    'dependabot' === $lifecycleFeedback['needs'] && str_contains($lifecycleFeedback['if'], '!cancelled()'),
    'Feedback must follow fragment creation and preserve failures instead of suppressing diagnostics.',
);
verifyWorkflow(
    '${{ needs.dependabot.outputs.head-sha || github.event.pull_request.head.sha }}'
        === $lifecycleFeedback['with']['head-sha']
        && '${{ github.event.pull_request.number }}' === $lifecycleFeedback['with']['pull-request'],
    'Feedback must validate the new fragment head or the unchanged immutable event head.',
);
verifyWorkflow(
    '${{ needs.dependabot.result != \'success\' && github.event.pull_request.base.sha || \'\' }}'
        === $lifecycleFeedback['with']['base-sha'],
    'Successful Dependabot authoring must resolve the live API base; other feedback retains the event base.',
);
verifyWorkflow(
    'always' === $repositoryLifecycle['with']['comment-mode']
        && '${{ secrets.CHANGELOG_TOKEN || github.token }}' === $repositoryLifecycle['secrets']['token'],
    'Repository feedback must update its sticky comment using the existing trusted token contract.',
);
$assertions += 6;

$dispatchMetadata = workflowStep($fragment, 'Collect Verified Dispatch Metadata');
$dispatchCheckout = workflowStep($fragment, 'Check Out The Verified Metadata Action');
verifyWorkflow(
    "github.event_name == 'workflow_dispatch'" === $dispatchMetadata['if']
        && "github.event_name == 'workflow_dispatch'" === $dispatchCheckout['if']
        && 'dependabot/fetch-metadata' === $dispatchCheckout['with']['repository']
        && '25dd0e34f4fe68f24cc83900b1fe3fe149efef98' === $dispatchCheckout['with']['ref']
        && false === $dispatchCheckout['with']['persist-credentials']
        && str_contains($fragment['runs-on'], 'ubuntu-latest')
        && '${{ steps.dispatch-metadata.outputs.base-sha || github.event.pull_request.base.sha }}'
            === workflowStep($fragment, 'Check Out Consumer Data')['with']['ref'],
    'Manual recovery must use trusted code, a hosted runner and the immutable API base.',
);
verifyWorkflow(
    str_contains(
        $lifecycle['jobs']['version']['if'],
        "inputs.dependabot-pull-request == 0 && inputs.dependabot-head-sha == ''",
    )
        && str_contains($lifecycle['jobs']['publish']['if'], "github.event_name == 'pull_request_target'")
        && str_contains($lifecycle['jobs']['check']['if'], "github.event_name == 'pull_request'"),
    'Recovery must preserve the ordinary check and must not route to versioning or publication.',
);
$assertions += 2;

// This pinned action reads optional lookup flags as strings: even the literal "false" enables a lookup.
foreach ([$dependabot] as $workflow) {
    foreach ($workflow['jobs'] as $job) {
        foreach ($job['steps'] ?? [] as $step) {
            if (($step['uses'] ?? null) !== 'dependabot/fetch-metadata@v3.1.0') {
                continue;
            }
            verifyWorkflow(
                '' === ($step['with']['alert-lookup'] ?? '') && '' === ($step['with']['compat-lookup'] ?? '')
                    && 'false' === $step['with']['skip-verification']
                    && 'false' === $step['with']['skip-commit-verification'],
                'Dependabot metadata must omit truthy lookup flags while retaining origin and commit verification.',
            );
            ++$assertions;
        }
    }
}

foreach ($feedback['jobs']['status']['steps'] as $step) {
    if (! str_starts_with($step['uses'] ?? '', './.changelog-runtime/.github/actions/')) {
        continue;
    }
    $action = Yaml::parseFile($root . str_replace('./.changelog-runtime', '', $step['uses']) . '/action.yml');
    $provided = $step['with'] ?? [];
    $unknown = array_diff(array_keys($provided), array_keys($action['inputs']));
    verifyWorkflow([] === $unknown, 'Feedback uses an unknown action input.');
    foreach ($action['inputs'] as $key => $input) {
        verifyWorkflow(
            ! ($input['required'] ?? false) || array_key_exists((string) $key, $provided),
            'Feedback omits a required action input.',
        );
    }
    ++$assertions;
}

verifyWorkflow(
    true === $lifecycle['on']['workflow_call']['inputs']['publish']['default'],
    'The normal lifecycle must publish approved merges unless the consumer explicitly disables publication.',
);
verifyWorkflow(
    'always' === $lifecycle['on']['workflow_call']['inputs']['comment-mode']['default'],
    'Feedback must default to one updated comment.',
);
$versionWorkflow = Yaml::parseFile($root . '/.github/workflows/changelog-version.yml');
$versionAction = Yaml::parseFile($root . '/.github/actions/version/action.yml');
verifyWorkflow(
    'chore(release): {repository} v{current_version} → v{next_version}' === $lifecycle['on']['workflow_call']['inputs']['version-pr-title']['default']
        && '${{ inputs.version-pr-title }}' === $lifecycle['jobs']['version']['with']['title']
        && 'chore(release): {repository} v{current_version} → v{next_version}' === $versionWorkflow['on']['workflow_call']['inputs']['title']['default']
        && '${{ inputs.title }}' === workflowStep(
            $versionWorkflow['jobs']['changelog'],
            'Run The Shared Version Action',
        )['with']['title']
        && '${{ inputs.title }}' === $versionAction['runs']['steps'][1]['env']['FF_INPUT_TITLE']
        && str_contains($versionAction['runs']['steps'][1]['run'], '"--title=$FF_INPUT_TITLE"'),
    'The facade must forward the optional title through the existing workflow, action and CLI without changing defaults.',
);
++$assertions;
$comment = $feedback['jobs']['comment'];
$sticky = workflowStep($comment, 'Create Or Update One Changelog Comment');
$preserveFailure = workflowStep($feedback['jobs']['status'], 'Preserve The Contribution Gate Failure');
verifyWorkflow(str_contains($comment['if'], '!cancelled()'), 'Failed validation must not suppress the feedback job.');
verifyWorkflow(
    isset($sticky['with']['only_update']),
    'Recovery in on-failure mode must update an existing failed comment.',
);
verifyWorkflow(
    str_contains($sticky['with']['message'], 'Validation could not complete'),
    'Operational failures need controlled fallback feedback.',
);
verifyWorkflow(
    'exit 1' === $preserveFailure['run'],
    'Feedback rendering must retain the failing contribution gate.',
);
$assertions += 6;

$auth = Yaml::parseFile($root . '/.github/actions/github-auth/action.yml');
$mint = $auth['runs']['steps'][1];
verifyWorkflow(
    'actions/create-github-app-token@v3.3.0' === $mint['uses']
        && "steps.scope.outputs.app == 'true'" === $mint['if']
        && 'false' === $mint['with']['skip-token-revoke']
        && '${{ steps.scope.outputs.owner }}' === $mint['with']['owner']
        && '${{ steps.scope.outputs.repository }}' === $mint['with']['repositories'],
    'App tokens must use the verified release, one explicit repository and automatic revocation.',
);
verifyWorkflow(
    ['token'] === array_keys($auth['outputs'])
        && '${{ steps.app.outputs.token || inputs.token || inputs.fallback-token }}' === $auth['outputs']['token']['value'],
    'Authentication must preserve raw-token and built-in fallback without persisting credentials.',
);
$check = Yaml::parseFile($root . '/.github/workflows/changelog-check.yml');
$versionJob = $versionWorkflow['jobs']['changelog'];
$publicationWorkflow = Yaml::parseFile($root . '/.github/workflows/changelog-publish.yml');
$publicationJob = $publicationWorkflow['jobs']['changelog'];
foreach ([$check['jobs']['changelog'], $feedback['jobs']['status'], $fragment, $versionJob] as $job) {
    $selector = workflowStep($job, 'Select Consumer Checkout');
    $checkout = workflowStep(
        $job,
        match ($selector['env']['FF_OPERATION']) {
            'pr-status' => 'Check Out Consumer Data Without Executing It',
            'version' => 'Check Out Version Inputs',
            default => 'Check Out Consumer Data',
        },
    );
    $order = array_flip(array_column($job['steps'], 'name'));
    $runtimeStep = workflowStep($job, 'Check Out The Called Workflow Runtime');
    verifyWorkflow(
        'actions/github-script@v9.0.0' === $selector['uses']
            && 'string' === $selector['with']['result-encoding']
            && str_contains($selector['with']['script'], './.changelog-runtime/.github/scripts/pr-checkout.cjs')
            && '${{ fromJSON(toJSON(job)).workflow_sha }}' === $runtimeStep['with']['ref']
            && $order[$runtimeStep['name']] < $order[$selector['name']]
            && $order[$selector['name']] < $order[$checkout['name']]
            && 0 === $checkout['with']['fetch-depth']
            && false === $checkout['with']['persist-credentials']
            && false === $checkout['with']['sparse-checkout-cone-mode']
            && '${{ steps.scope.outputs.result }}' === $checkout['with']['sparse-checkout'],
        'The trusted selector must run before the consumer checkout and preserve full history without credentials.',
    );
    ++$assertions;
}
$publicationScope = workflowStep($publicationJob, 'Validate The Trusted Workflow And Consumer Path');
$publicationInputs = workflowStep($publicationJob, 'Check Out Publication Inputs');
$filteredTarget = workflowStep($publicationJob, 'Verify Filtered Publication Target');
$publicationHistory = workflowStep($publicationJob, 'Verify Local Publication History');
$publicationFull = workflowStep($publicationJob, 'Check Out Complete Consumer Data');
$verifiedCheckout = workflowStep($publicationJob, 'Verify Publication Checkout');
$publish = workflowStep($publicationJob, 'Run The Shared Publish Action');
verifyWorkflow(
    14 === $publicationInputs['timeout-minutes'] && 1 === $publicationHistory['timeout-minutes']
        && 15 === $publicationFull['timeout-minutes']
        && [$publicationInputs, $publicationHistory] === array_values(array_filter(
            $publicationJob['steps'],
            static fn(array $step): bool => $step['continue-on-error'] ?? false,
        ))
        && $publicationJob['timeout-minutes'] === (
            "\${{ inputs.source == 'tags' && inputs.base-ref == 'HEAD'"
            . " && inputs.template == 'keep-a-changelog' && inputs.generated-files == '[]'"
            . " && inputs.working-directory == '.' && inputs.fragment-directory == '.changelog'"
            . " && inputs.changelog-file == 'CHANGELOG.md'"
            . ' && (inputs.repository || github.repository) == github.repository && 30 || 15 }}'
        ),
    'Only candidates for two checkouts can reserve another 15 minutes. Only the optimizations may recover.',
);
++$assertions;
verifyWorkflow(
    [$publicationInputs, $filteredTarget, $publicationHistory, $publicationFull, $verifiedCheckout, $publish]
        === array_slice($publicationJob['steps'], -6)
        && ! isset($verifiedCheckout['if']) && ! isset($publish['if'])
        && 'verified' === $verifiedCheckout['id']
        && 'full' === $publicationFull['id']
        && 'publish-inputs' === $filteredTarget['working-directory']
        && '${{ inputs.target-sha }}' === $filteredTarget['env']['FF_TARGET']
        && '${{ inputs.target-sha }}' === $verifiedCheckout['env']['FF_TARGET']
        && '${{ steps.limited.outcome }}' === $verifiedCheckout['env']['FF_LIMITED']
        && '${{ steps.history.outcome }}' === $verifiedCheckout['env']['FF_HISTORY']
        && '${{ steps.history.outputs.complete }}' === $verifiedCheckout['env']['FF_COMPLETE']
        && '${{ steps.full.outcome }}' === $verifiedCheckout['env']['FF_FULL']
        && 'none' === $filteredTarget['env']['GIT_ALLOW_PROTOCOL']
        && 'none' === $verifiedCheckout['env']['GIT_ALLOW_PROTOCOL']
        && '1' === $filteredTarget['env']['GIT_NO_LAZY_FETCH']
        && '1' === $verifiedCheckout['env']['GIT_NO_LAZY_FETCH'],
    'A target mismatch must stop publication independently of any optional step or its partial outputs.',
);
++$assertions;
verifyWorkflow(
    $publicationJob['steps'][0] === $publicationScope
        && 'scope' === $publicationScope['id'] && 'bash' === $publicationScope['shell']
        && ! str_contains(json_encode($publicationScope), 'token')
        && ! str_contains(json_encode($publicationScope), 'secrets.')
        && ! str_contains(implode(' ', array_column($publicationJob['steps'], 'uses')), 'actions/github-script')
        && '${{ inputs.repository || github.repository }}' === $publicationScope['env']['FF_REPOSITORY']
        && '${{ github.repository }}' === $publicationScope['env']['FF_CALLER_REPOSITORY'],
    'Publication must select fixed paths locally before authentication without a token-bearing action.',
);
++$assertions;
verifyWorkflow(
    'blob:limit=524288' === $publicationInputs['with']['filter']
        && 0 === $publicationInputs['with']['fetch-depth'] && false === $publicationInputs['with']['persist-credentials']
        && false === $publicationInputs['with']['sparse-checkout-cone-mode']
        && "/.changelog\n/CHANGELOG.md" === $publicationInputs['with']['sparse-checkout']
        && "steps.scope.outputs.limited == 'true'" === $publicationInputs['if']
        && "steps.limited.outcome == 'success'" === $filteredTarget['if']
        && $filteredTarget['if'] === $publicationHistory['if']
        && 'publish-inputs' === $publicationInputs['with']['path']
        && 'publish-inputs' === $publicationHistory['working-directory']
        && '${{ inputs.target-sha }}' === $publicationInputs['with']['ref']
        && '${{ inputs.target-sha }}' === $publicationFull['with']['ref']
        && 'none' === $publicationHistory['env']['GIT_ALLOW_PROTOCOL']
        && '1' === $publicationHistory['env']['GIT_NO_LAZY_FETCH']
        && '1' === $publish['env']['GIT_NO_LAZY_FETCH']
        && $publicationFull['if'] === (
            "success() && !cancelled() && (steps.limited.outcome != 'success'"
            . " || steps.history.outcome != 'success' || steps.history.outputs.complete != 'true')"
        )
        && 'publish-full' === $publicationFull['with']['path']
        && ! isset($publicationFull['with']['filter']) && ! isset($publicationFull['with']['sparse-checkout'])
        && 0 === $publicationFull['with']['fetch-depth'] && false === $publicationFull['with']['persist-credentials']
        && '${{ steps.auth.outputs.token }}' === $publicationInputs['with']['token']
        && $publicationInputs['with']['token'] === $publicationFull['with']['token']
        && '${{ steps.verified.outputs.checkout }}/${{ inputs.working-directory }}' === $publish['with']['working-directory'],
    'Publication must verify local evidence offline or check out the exact same merge in a separate directory.',
);
++$assertions;
$limited = workflowStep($versionJob, 'Check Out Version Inputs');
$history = workflowStep($versionJob, 'Verify Local Fragment History');
$complete = workflowStep($versionJob, 'Check Out Complete Consumer Data');
$prepare = workflowStep($versionJob, 'Run The Shared Version Action');
verifyWorkflow(
    'blob:limit=65536' === $limited['with']['filter']
        && "steps.scope.outputs.result != ''" === $limited['if'] && $limited['if'] === $history['if']
        && 'version-inputs' === $limited['with']['path'] && $limited['with']['path'] === $history['working-directory']
        && '${{ steps.limited.outputs.commit }}' === $history['env']['FF_BASE']
        && 'none' === $history['env']['GIT_ALLOW_PROTOCOL'] && '1' === $history['env']['GIT_NO_LAZY_FETCH']
        && '1' === $prepare['env']['GIT_NO_LAZY_FETCH']
        && "steps.history.outputs.complete != 'true'" === $complete['if']
        && "\${{ steps.limited.outputs.commit || format('refs/heads/{0}', inputs.base-branch) }}" === $complete['with']['ref']
        && 'version-full' === $complete['with']['path']
        && ! isset($complete['with']['filter']) && ! isset($complete['with']['sparse-checkout'])
        && 0 === $complete['with']['fetch-depth'] && false === $complete['with']['persist-credentials']
        && '${{ steps.auth.outputs.token }}' === $limited['with']['token'] && $limited['with']['token'] === $complete['with']['token']
        && str_contains(
            $prepare['with']['working-directory'],
            "steps.history.outputs.complete == 'true' && 'version-inputs' || 'version-full'",
        ),
    'Version must prove local fragment history or use a separate complete checkout at the same revision.',
);
verifyWorkflow(
    '${{ steps.snapshot.outputs.version-head }}' === workflowStep(
        $feedback['jobs']['status'], 'Select Consumer Checkout',
    )['env']['FF_VERSION_HEAD']
        && '1' === workflowStep(
            $feedback['jobs']['status'], 'Validate And Render Feedback, Including Failed Contributions',
        )['env']['GIT_NO_LAZY_FETCH'],
    'Only the trusted snapshot can mark an exact generated head for selective feedback.',
);
$assertions += 2;
verifyWorkflow(
    ! isset($check['on']['workflow_call']['inputs']['app-client-id'])
        && ! isset($check['on']['workflow_call']['secrets']['app-private-key'])
        && ! isset($lifecycle['jobs']['check']['with']['app-client-id'])
        && ! isset($lifecycle['jobs']['check']['secrets']),
    'Untrusted PR-head checks must never receive App credentials.',
);
$assertions += 2;
foreach (['changelog', 'changelog-dependabot', 'changelog-history', 'changelog-pr-status',
    'changelog-publish', 'changelog-version'] as $entrypoint) {
    $workflow = Yaml::parseFile($root . '/.github/workflows/' . $entrypoint . '.yml');
    $contract = $workflow['on']['workflow_call'];
    verifyWorkflow(
        'string' === $contract['inputs']['app-client-id']['type']
            && '' === $contract['inputs']['app-client-id']['default']
            && false === $contract['secrets']['app-private-key']['required'],
        $entrypoint . ': App authentication must remain optional.',
    );
    foreach ($workflow['jobs'] as $name => $job) {
        if ('changelog' === $entrypoint) {
            if ('publish' === $name) {
                verifyWorkflow(
                    '${{ inputs.publish-app-client-id || inputs.app-client-id }}' === $job['with']['app-client-id']
                        && '${{ inputs.publish-environment }}' === $job['with']['environment']
                        && "\${{ inputs.publish-app-client-id != '' && secrets.publish-app-private-key || inputs.publish-app-client-id == '' && secrets.app-private-key || '' }}"
                            === $job['secrets']['app-private-key']
                        && "\${{ inputs.publish-app-client-id != '' && secrets.publish-app-private-key || '' }}" === $job['secrets']['RELEASE_CHANNEL_APP_PRIVATE_KEY']
                        && "\${{ inputs.publish-app-client-id == '' && secrets.token || '' }}"
                            === $job['secrets']['token'],
                    'Publication-only App credentials must not change the other lifecycle operations.',
                );
            } elseif ('check' !== $name && isset($job['uses'])) {
                verifyWorkflow(
                    '${{ inputs.app-client-id }}' === $job['with']['app-client-id']
                        && '${{ secrets.app-private-key }}' === $job['secrets']['app-private-key']
                        && '${{ secrets.token }}' === $job['secrets']['token'],
                    $name . ': forward only raw optional credentials; do not mix the fallback token with App mode.',
                );
            }
        } else {
            $authentication = workflowStep($job, 'Authenticate Trusted GitHub Operations');
            $runtime = workflowStep($job, 'Check Out The Called Workflow Runtime');
            $authenticationPosition = array_search($authentication, $job['steps'], true);
            $operation = 'changelog-pr-status' === $entrypoint ? $name : substr($entrypoint, strlen('changelog-'));
            verifyWorkflow(
                '${{ inputs.app-client-id }}' === $authentication['with']['app-client-id']
                    && ('changelog-publish' === $entrypoint
                        ? "\${{ secrets.app-private-key || (inputs.app-client-id != '' && secrets.RELEASE_CHANNEL_APP_PRIVATE_KEY) || '' }}"
                        : '${{ secrets.app-private-key }}') === $authentication['with']['app-private-key']
                    && '${{ secrets.token }}' === $authentication['with']['token']
                    && '${{ github.token }}' === $authentication['with']['fallback-token']
                    && ('changelog-dependabot' === $entrypoint
                        ? "\${{ github.event.pull_request.user.login == 'renovate[bot]' && 'renovate' || 'dependabot' }}"
                        : $operation) === $authentication['with']['operation']
                    && './.changelog-runtime/.github/actions/github-auth' === $authentication['uses']
                    && '${{ fromJSON(toJSON(job)).workflow_sha }}' === $runtime['with']['ref']
                    && false === $runtime['with']['persist-credentials']
                    && array_search($runtime, $job['steps'], true) < $authenticationPosition,
                $entrypoint . ': authentication must execute only from the checked-out immutable trusted runtime.',
            );
            foreach ($job['steps'] as $step) {
                if (($step['with']['path'] ?? null) === 'project') {
                    verifyWorkflow(
                        '${{ steps.auth.outputs.token }}' === $step['with']['token']
                            && false === $step['with']['persist-credentials']
                            && $authenticationPosition < array_search($step, $job['steps'], true),
                        $entrypoint . ': consumer checkout must use the selected token without persisting it.',
                    );
                }
                if (($step['id'] ?? null) === 'operation') {
                    verifyWorkflow(
                        '${{ steps.auth.outputs.token }}' === $step['with']['token']
                            && $authenticationPosition < array_search($step, $job['steps'], true),
                        $entrypoint . ': remote operations must use this job\'s selected token.',
                    );
                }
            }
        }
        verifyWorkflow(
            ! str_contains(json_encode($job['outputs'] ?? []), 'auth.outputs.token')
                && ! str_contains(json_encode($workflow['on']['workflow_call']['outputs'] ?? []), 'private-key'),
            $entrypoint . ': credentials must never cross a job/workflow output boundary.',
        );
        ++$assertions;
    }
    ++$assertions;
}
verifyWorkflow(
    '${{ steps.auth.outputs.token }}' === $sticky['with']['GITHUB_TOKEN']
        && 'comment' === workflowStep($comment, 'Authenticate Trusted GitHub Operations')['with']['operation'],
    'Sticky feedback must mint/select its own job-local token.',
);
++$assertions;

$filesystem = new Filesystem();
$directory = sys_get_temp_dir() . '/changelog-workflow-' . bin2hex(random_bytes(8));
$filesystem->mkdir($directory);

try {
    $publicationContext = [
        'FF_RUNTIME_REPOSITORY' => 'owner/vendor', 'FF_RUNTIME_SHA' => str_repeat('c', 40),
        'FF_EVENT_NAME' => 'pull_request_target', 'FF_EVENT_ACTION' => 'closed', 'FF_EVENT_MERGED' => 'true',
        'FF_EVENT_PR' => '1', 'FF_PR_NUMBER' => '1', 'FF_EVENT_HEAD' => str_repeat('a', 40),
        'FF_HEAD_SHA' => str_repeat('a', 40), 'FF_EVENT_TARGET' => str_repeat('b', 40),
        'FF_TARGET_SHA' => str_repeat('b', 40), 'FF_REPOSITORY' => 'owner/repo', 'FF_CALLER_REPOSITORY' => 'owner/repo',
        'FF_WORKING_DIRECTORY' => '.', 'FF_FRAGMENT_DIRECTORY' => '.changelog', 'FF_CHANGELOG_FILE' => 'CHANGELOG.md',
        'FF_GENERATED_FILES' => '[]', 'FF_TEMPLATE' => 'keep-a-changelog', 'FF_BASE_REF' => 'HEAD', 'FF_SOURCE' => 'tags',
    ];
    verifyWorkflow(
        "limited=true\n" === workflowGuard($publicationScope['run'], $directory, $publicationContext, 0),
        'Tag-based publication with standard inputs may limit the checkout.',
    );
    ++$assertions;
    foreach ([
        ['FF_REPOSITORY' => 'other/repo'], ['FF_FRAGMENT_DIRECTORY' => 'changes'],
        ['FF_CHANGELOG_FILE' => "CHANGELOG.md\n/*"], ['FF_GENERATED_FILES' => '["dist/changelog"]'],
        ['FF_TEMPLATE' => 'custom.php'], ['FF_BASE_REF' => 'head'], ['FF_SOURCE' => 'github'], ['FF_SOURCE' => 'auto'],
    ] as $custom) {
        verifyWorkflow(
            '' === workflowGuard($publicationScope['run'], $directory, $custom + $publicationContext, 0),
            'A custom publication input must retain the full checkout.',
        );
        ++$assertions;
    }
    foreach ([
        ['FF_WORKING_DIRECTORY' => 'lib'], ['FF_TARGET_SHA' => str_repeat('d', 40)],
        ['FF_TARGET_SHA' => 'HEAD', 'FF_EVENT_TARGET' => 'HEAD'],
    ] as $invalid) {
        verifyWorkflow(
            '' === workflowGuard($publicationScope['run'], $directory, $invalid + $publicationContext, 1),
            'An invalid publication context must fail before checkout selection.',
        );
        ++$assertions;
    }

    // Exercise both guards after consolidation replaces history and deletes the original note.
    foreach ([[128, 300000], [70000, 300000], [524288, 300000], [128, 524288]] as [$size, $centralSize]) {
        $fixture = $directory . '/history-' . $size . '-' . $centralSize;
        $filesystem->mkdir($fixture);
        $base = trim(workflowGuard(<<<'BASH'
            set -euo pipefail
            git init -q source
            git -C source config uploadpack.allowFilter true
            mkdir source/.changelog
            printf '%*s\n' "$SIZE" x > source/.changelog/old.md
            printf '%*s\n' "$CENTRAL_SIZE" c > source/CHANGELOG.md
            printf '%600000s\n' y > source/large.bin
            git -C source add .
            git -C source -c user.name=Fixture -c user.email=test@example.org commit -qm note
            git -C source rm -q .changelog/old.md
            printf 'consolidated\n' > source/CHANGELOG.md
            git -C source add CHANGELOG.md
            git -C source -c user.name=Fixture -c user.email=test@example.org commit -qm consume
            git -C source rev-parse HEAD > "$GITHUB_OUTPUT"
            git clone -q --no-local --no-checkout --filter=blob:limit=65536 source filtered
            git clone -q --no-local --no-checkout --filter="$PUBLISH_FILTER" source publish-inputs
            BASH, $fixture, [
            'SIZE' => (string) $size, 'CENTRAL_SIZE' => (string) $centralSize,
            'PUBLISH_FILTER' => $publicationInputs['with']['filter'], 'GIT_ALLOW_PROTOCOL' => 'file',
            'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_CONFIG_GLOBAL' => '/dev/null',
        ], 0));
        $result = workflowGuard($history['run'], $fixture . '/filtered', [...$history['env'], 'FF_BASE' => $base], 0);
        verifyWorkflow(
            (128 === $size ? 'complete=true' : '') === trim($result),
            'Only missing fragment history must trigger the complete checkout.',
        );
        workflowGuard(
            $history['run'],
            $fixture . '/filtered',
            [...$history['env'], 'FF_BASE' => str_repeat('a', 40)],
            1,
        );
        workflowGuard(
            $filteredTarget['run'],
            $fixture . '/publish-inputs',
            [...$filteredTarget['env'], 'FF_TARGET' => $base],
            0,
        );
        $publicationResult = workflowGuard(
            $publicationHistory['run'],
            $fixture . '/publish-inputs',
            $publicationHistory['env'],
            0,
        );
        verifyWorkflow(
            (max($size, $centralSize) < 524288 ? 'complete=true' : '') === trim($publicationResult),
            'Publication needs both historical inputs but not unrelated large blobs.',
        );
        workflowGuard(
            $filteredTarget['run'],
            $fixture . '/publish-inputs',
            [...$filteredTarget['env'], 'FF_TARGET' => str_repeat('a', 40)],
            1,
        );
        $assertions += 5;
    }

    // Reuse a complete history. The original repository stands in for an independent complete checkout.
    $fixture = $directory . '/history-128-300000';
    $base = trim(workflowGuard('git -C source rev-parse HEAD > "$GITHUB_OUTPUT"', $fixture, [], 0));
    $filesystem->rename($fixture . '/source', $fixture . '/publish-full');
    foreach ([
        ['success', 'success', 'true', 'skipped', 'publish-inputs'],
        ['skipped', 'skipped', '', 'success', 'publish-full'],
        ['failure', 'skipped', '', 'success', 'publish-full'],
        ['success', 'failure', 'true', 'success', 'publish-full'],
        ['success', 'success', '', 'success', 'publish-full'],
        ['success', 'failure', 'true', 'skipped', null],
        ['failure', 'skipped', '', 'failure', null],
        ['success', 'success', 'true', 'failure', null],
    ] as [$fetch, $walk, $completeOutput, $full, $expected]) {
        $signals = [
            ...$verifiedCheckout['env'], 'FF_TARGET' => $base, 'FF_LIMITED' => $fetch,
            'FF_HISTORY' => $walk, 'FF_COMPLETE' => $completeOutput, 'FF_FULL' => $full,
        ];
        $selected = workflowGuard($verifiedCheckout['run'], $fixture, $signals, null === $expected ? 1 : 0);
        verifyWorkflow(
            (null === $expected ? '' : 'checkout=' . $expected) === trim($selected),
            'A failed step must not select its partial checkout or history output.',
        );
        workflowGuard($verifiedCheckout['run'], $fixture, ['FF_TARGET' => str_repeat('a', 40)] + $signals, 1);
        $assertions += 2;
    }

    // Execute each real composite shell body with inert inputs and a PHP argv double.
    $filesystem->dumpFile($directory . '/daemon-mock', <<<'BASH'
        php() {
          printf '%s\0' "$@" > "$FF_CAPTURE_ARGS"
          printf '%s' "$FF_CHANGELOG_TOKEN" > "$FF_CAPTURE_TOKEN"
        }
        BASH);
    foreach (['check', 'dependabot', 'history', 'pr-status', 'publish', 'version'] as $actionName) {
        $action = Yaml::parseFile($root . '/.github/actions/' . $actionName . '/action.yml');
        $setup = $action['runs']['steps'][0];
        $execute = $action['runs']['steps'][1];
        verifyWorkflow(
            'composite' === $action['runs']['using'] && 2 === count($action['runs']['steps'])
                && 1 === preg_match('~\Ashivammathur/setup-php@[0-9]+\.[0-9]+\.[0-9]+\z~', $setup['uses'])
                && '8.3' === $setup['with']['php-version']
                && 'curl, iconv, mbstring, phar, zlib' === $setup['with']['extensions']
                && 'none' === $setup['with']['tools']
                && 'run' === $execute['id'] && 'bash' === $execute['shell']
                && '${{ github.action_path }}/../../../dist/changelog' === $execute['env']['FF_CHANGELOG_BINARY']
                && '${{ inputs.token }}' === $execute['env']['FF_CHANGELOG_TOKEN']
                && !str_contains($execute['run'], '${{'),
            'Composite Actions must provision PHP and execute only their trusted compiled runtime with inert environment inputs.',
        );
        $capture = $directory . '/action-argv';
        $tokenCapture = $directory . '/action-token';
        $environment = ['FF_CAPTURE_ARGS' => $capture, 'FF_CAPTURE_TOKEN' => $tokenCapture,
            'FF_CHANGELOG_BINARY' => '/trusted runtime/dist/changelog', 'FF_CHANGELOG_TOKEN' => 'synthetic-action-token'];
        $expected = ['/trusted runtime/dist/changelog', 'github', $actionName, '--no-interaction'];
        foreach ($execute['env'] as $variable => $expression) {
            if (!str_starts_with($variable, 'FF_INPUT_')) {
                continue;
            }
            verifyWorkflow(
                1 === preg_match('/\A\$\{\{ inputs\.([a-z0-9-]+) \}\}\z/', $expression, $match),
                'Action input mapping must remain explicit.',
            );
            $value = $match[1] . ' spaces; $(touch unexpected-action-input) "literal"' . "\nnext";
            $environment[$variable] = $value;
            $flag = match ($match[1]) {
                'working-directory' => 'cwd',
                'head-sha' => 'expected-head-sha',
                'base-sha' => 'since',
                default => $match[1],
            };
            $expected[] = '--' . $flag . '=' . $value;
        }
        workflowGuard($execute['run'], $directory, $environment, 0);
        verifyWorkflow(
            $expected === explode("\0", rtrim(file_get_contents($capture), "\0"))
                && 'synthetic-action-token' === file_get_contents($tokenCapture)
                && !is_file($directory . '/unexpected-action-input'),
            'Every composite argument must preserve its literal bytes, token and boundaries without executing input.',
        );
        if ('dependabot' === $actionName) {
            workflowGuard($execute['run'], $directory, ['FF_INPUT_BOT' => 'dependabot[bot]'] + $environment, 0);
            verifyWorkflow(
                array_values(
                    array_filter($expected, static fn(string $argument): bool => !str_starts_with($argument, '--bot=')),
                )
                    === explode("\0", rtrim(file_get_contents($capture), "\0")),
                'The default Dependabot route must retain compatibility with the previous compiled runtime.',
            );
            ++$assertions;
        }
        foreach ($action['outputs'] as $name => $output) {
            verifyWorkflow(
                '${{ steps.run.outputs.' . $name . ' }}' === $output['value'],
                'Composite outputs must expose the native operation step output.',
            );
        }
        ++$assertions;
    }

    verifyWorkflow(
        !is_file($root . '/.github/workflows/repository-phar-refresh.yml'),
        'Ordinary source PRs must never receive an unsigned compiled-executable autocommit.',
    );
    $proof = $repositoryCi['jobs']['version-proof'];
    verifyWorkflow(
        str_contains($proof['if'], "inputs.version-pr > 0")
            && "needs.version-proof.outputs.verified == 'true'" === $repositoryCi['jobs']['phar-build']['if']
            && str_contains($proof['steps'][4]['run'], 'composer install --working-dir=runtime')
            && str_contains($proof['steps'][5]['run'], '.kind == "managed-version"')
            && str_contains($proof['steps'][5]['run'], '.status == "valid"')
            && '${{ inputs.version-base || github.event.pull_request.base.sha }}' === $proof['steps'][1]['with']['ref']
            && '${{ inputs.version-head || github.event.pull_request.head.sha }}' === $proof['steps'][2]['with']['ref'],
        'Compilation requires a native exact-head signed ownership proof executed from the trusted source base.',
    );
    ++$assertions;
    $filesystem->dumpFile($directory . '/daemon-mock', <<<'BASH'
        gh() {
          case "$2" in
            */git/ref/heads/main) printf '%s\n' "$FF_CURRENT_BASE" ;;
            */pulls/17) printf '%s\n' "$FF_SNAPSHOT_JSON" ;;
            *) return 71 ;;
          esac
        }
        BASH);
    foreach ([
        'valid',
        'manual-main-qualified',
        'closed',
        'fork',
        'other-branch',
        'stale-base',
        'stale-head',
        'dispatch-moved',
        'new-main',
    ] as $case) {
        $head = str_repeat('a', 40);
        $base = str_repeat('b', 40);
        $snapshot = ['state' => 'closed' === $case ? 'closed' : 'open',
            'base' => ['ref' => 'main', 'sha' => 'stale-base' === $case ? $head : $base],
            'head' => ['ref' => 'other-branch' === $case ? 'feature' : 'changelog/version',
                'sha' => 'stale-head' === $case ? $base : $head,
                'repo' => ['full_name' => 'fork' === $case ? 'other/repo' : 'fixture/consumer']]];
        workflowGuard($proof['steps'][0]['run'], $directory, [
            'FF_PR' => '17', 'FF_HEAD' => $head, 'FF_BASE' => $base,
            'FF_EVENT' => 'workflow_dispatch', 'FF_REF' => 'manual-main-qualified' === $case ? 'refs/heads/main' : 'refs/heads/changelog/version',
            'FF_RUN_HEAD' => 'manual-main-qualified' === $case || 'dispatch-moved' === $case ? $base : $head,
            'GH_REPO' => 'fixture/consumer', 'FF_CURRENT_BASE' => 'new-main' === $case ? $head : $base,
            'FF_SNAPSHOT_JSON' => json_encode($snapshot, JSON_THROW_ON_ERROR),
        ], in_array($case, ['valid', 'manual-main-qualified'], true) ? 0 : 1);
        ++$assertions;
    }
    $filesystem->dumpFile($directory . '/daemon-mock', <<<'BASH'
        php() { printf '%s\n' "$FF_PROOF_JSON"; }
        BASH);
    $proofStep = $proof['steps'][5];
    foreach (['valid', 'invalid', 'obsolete', 'ordinary', 'stale-head', 'stale-base'] as $case) {
        $head = str_repeat('a', 40);
        $base = str_repeat('b', 40);
        $result = ['status' => in_array($case, ['invalid', 'obsolete'], true) ? $case : 'valid',
            'kind' => 'ordinary' === $case ? 'ordinary' : 'managed-version',
            'head_sha' => 'stale-head' === $case ? str_repeat('c', 40) : $head,
            'base_sha' => 'stale-base' === $case ? str_repeat('c', 40) : $base];
        $output = workflowGuard($proofStep['run'], $directory, [
            'FF_PR' => '17', 'FF_HEAD' => $head, 'FF_BASE' => $base,
            'FF_REPOSITORY' => 'fixture/consumer', 'FF_ACTOR' => 'github-actions[bot]',
            'RUNNER_TEMP' => $directory, 'FF_PROOF_JSON' => json_encode($result, JSON_THROW_ON_ERROR),
        ], 'valid' === $case ? 0 : 1);
        verifyWorkflow('valid' === $case ? 'verified=true' === trim($output) : '' === $output,
            'Only native valid managed proof for the exact base/head may permit compilation: ' . $case);
        ++$assertions;
    }
    $filesystem->remove($directory . '/daemon-mock');
    $feedbackConditionGuard = <<<'JS_WRAP'
    const snapshot = JSON.parse(process.env.FF_FEEDBACK_CONTEXT);
    const condition = process.env.FF_FEEDBACK_CONDITION.replace(
      /\bcancelled\(\)/g, snapshot.cancelled ? 'true' : 'false',
    ).replace(
      /\b(?:github|inputs|needs|steps)(?:\.[A-Za-z_][A-Za-z0-9_-]*)+/g,
      path => JSON.stringify(path.split('.').reduce((value, key) => value?.[key], snapshot) ?? ''),
    );
    core.setOutput('eligible', new Function('format', 'return Boolean(' + condition + ')')(
      (template, ...values) => template.replace(/\{(\d+)\}/g, (_, index) => String(values[Number(index)])),
    ));
    JS_WRAP;
    $reuse = workflowStep($repository['jobs']['version'], 'Reuse the exact signed version on the same source base');
    $filesystem->dumpFile($directory . '/daemon-mock', <<<'BASH'
        gh() { printf '%s\n' "$FF_EXISTING_PRS"; }
        git() {
          printf 'git %s\n' "$*" >> "$FF_REUSE_OPERATIONS"
          case "$1" in
            fetch) return 0 ;;
            log) printf 'Changelog-Base: %s\n' "$FF_EXISTING_BASE" ;;
            worktree) return 0 ;;
            *) return 71 ;;
          esac
        }
        php() {
          [[ "$1 $2 $3" == 'bin/changelog github pr-status' ]] || return 72
          printf 'proof\n' >> "$FF_REUSE_OPERATIONS"
          printf '%s\n' "$FF_EXISTING_PROOF"
        }
        BASH);
    foreach (['absent', 'bootstrap', 'refreshed', 'new-base', 'unowned', 'obsolete', 'duplicate', 'fork'] as $case) {
        $head = str_repeat('a', 40);
        $base = str_repeat('b', 40);
        $pr = ['number' => 17, 'state' => 'open', 'base' => ['ref' => 'main'],
            'head' => ['ref' => 'changelog/version', 'sha' => $head,
                'repo' => ['full_name' => 'fork' === $case ? 'other/repo' : 'fixture/consumer']]];
        $proofResult = ['status' => 'obsolete' === $case ? 'obsolete' : 'valid',
            'kind' => 'unowned' === $case ? 'ordinary' : 'managed-version', 'head_sha' => $head, 'base_sha' => $base];
        $operations = $directory . '/reuse-' . $case;
        $output = workflowGuard($reuse['run'], $directory, [
            'FF_REPOSITORY' => 'fixture/consumer', 'FF_BASE' => $base, 'FF_ACTOR' => 'github-actions[bot]',
            'RUNNER_TEMP' => $directory, 'FF_REUSE_OPERATIONS' => $operations,
            'FF_EXISTING_BASE' => 'new-base' === $case ? str_repeat('c', 40) : $base,
            'FF_EXISTING_PRS' => json_encode(
                'absent' === $case ? [] : ('duplicate' === $case ? [$pr, $pr] : [$pr]),
                JSON_THROW_ON_ERROR,
            ),
            'FF_EXISTING_PROOF' => json_encode($proofResult, JSON_THROW_ON_ERROR),
        ], in_array($case, ['unowned', 'obsolete', 'duplicate', 'fork'], true) ? 1 : 0);
        $reused = in_array($case, ['bootstrap', 'refreshed'], true);
        verifyWorkflow($reused ? str_contains($output, "pull-request=17\nhead-sha=$head\nreused=true") : '' === $output,
            'A retry reuses the exact native-owned head on the same base without a version write: ' . $case);
        verifyWorkflow(!is_file($operations) || !str_contains(file_get_contents($operations), 'push'),
            'Bootstrap inspection must never mutate the managed ref.');
        $assertions += 2;
    }
    $filesystem->remove($directory . '/daemon-mock');
    foreach (['true' => false, 'false' => true] as $reused => $prepareExpected) {
        $evaluated = workflowScriptGuard($feedbackConditionGuard, $directory, [
            'FF_FEEDBACK_CONTEXT' => json_encode(['steps' => [
                'base' => ['outputs' => ['current' => 'true']], 'existing' => ['outputs' => ['reused' => $reused]],
            ]], JSON_THROW_ON_ERROR),
            'FF_FEEDBACK_CONDITION' => $nativeVersion['if'],
        ], [], 0);
        verifyWorkflow(['eligible' => $prepareExpected] === $evaluated['outputs'],
            'A verified existing version head must bypass bootstrap writing on retry.');
        ++$assertions;
    }
    verifyWorkflow(1 === preg_match('/\$\{\{ (inputs\.version-pr.*?) \}\}$/',
        $repositoryCi['concurrency']['group'], $phaseMatch),
        'Reusable qualification must have its own phase in the concurrency group.');
    foreach ([[0, 100, 'source'], [17, 100, 'version-100'], [17, 101, 'version-101']] as [$number, $run, $phase]) {
        $evaluated = workflowScriptGuard($feedbackConditionGuard, $directory, [
            'FF_FEEDBACK_CONTEXT' => json_encode([
                'inputs' => ['version-pr' => $number], 'github' => ['run_id' => $run]],
                JSON_THROW_ON_ERROR,
            ),
            'FF_FEEDBACK_CONDITION' => '(' . $phaseMatch[1] . ') == ' . json_encode($phase, JSON_THROW_ON_ERROR),
        ], [], 0);
        verifyWorkflow(['eligible' => true] === $evaluated['outputs'],
            'A later source run must not cancel a qualifier from another parent run.');
        ++$assertions;
    }
    // Execute actual lifecycle selectors: successful service tests cannot detect a disabled event route.
    $lifecycleSnapshot = [
        'cancelled' => false,
        'github' => [
            'event_name' => 'pull_request_target', 'repository' => 'fixture/consumer',
            'ref' => 'refs/heads/main', 'base_ref' => 'main',
            'event' => [
                'action' => 'opened', 'repository' => ['default_branch' => 'main'],
                'pull_request' => [
                    'user' => ['login' => 'dependabot[bot]'], 'merged' => false,
                    'base' => ['ref' => 'main'],
                    'head' => ['ref' => 'dependabot/composer/group', 'repo' => ['full_name' => 'fixture/consumer']],
                ],
            ],
        ],
        'inputs' => [
            'base-branch' => '', 'managed-branch' => 'changelog/version', 'dry-run' => false,
            'prepare-release' => true, 'publish' => true,
            'dependabot-pull-request' => 0, 'dependabot-head-sha' => '',
        ],
        'needs' => ['version' => ['result' => 'skipped', 'outputs' => ['pull-request' => '', 'head-sha' => '']]],
    ];
    foreach ([
        'bot-opened' => [[], ['dependabot', 'feedback']],
        'bot-synchronized' => [['github' => ['event' => ['action' => 'synchronize']]], ['dependabot', 'feedback']],
        'renovate-opened' => [['github' => ['event' => ['pull_request' => ['user' => ['login' => 'renovate[bot]']]]]], [
            'dependabot',
            'feedback',
        ]],
        'bot-reopened' => [['github' => ['event' => ['action' => 'reopened']]], ['dependabot', 'feedback']],
        'human-pr' => [['github' => ['event' => ['pull_request' => ['user' => ['login' => 'contributor']]]]], [
            'feedback',
        ]],
        'fork-pr' => [['github' => ['event' => ['pull_request' => ['head' => ['repo' => ['full_name' => 'other/fork']]]]]], [
            'feedback',
        ]],
        'other-base' => [['github' => ['base_ref' => 'other']], []],
        'read-only-pr' => [['github' => ['event_name' => 'pull_request']], ['check']],
        'main-push' => [['github' => ['event_name' => 'push']], ['version', 'report']],
        'other-push' => [['github' => ['event_name' => 'push', 'ref' => 'refs/heads/other']], []],
        'manual-prepare' => [['github' => ['event_name' => 'workflow_dispatch']], ['version', 'report']],
        'manual-fragment' => [[
            'github' => ['event_name' => 'workflow_dispatch'],
            'inputs' => ['dependabot-pull-request' => 7, 'dependabot-head-sha' => str_repeat('a', 40)],
        ], ['dependabot']],
        'preview-fragment' => [[
            'github' => ['event_name' => 'workflow_dispatch'],
            'inputs' => ['dependabot-pull-request' => 7, 'dependabot-head-sha' => str_repeat(
                'a',
                40,
            ), 'dry-run' => true],
        ], []],
        'closed-unmerged' => [['github' => ['event' => ['action' => 'closed']]], []],
        'approved-managed-merge' => [['github' => ['event' => [
            'action' => 'closed', 'pull_request' => ['merged' => true, 'head' => ['ref' => 'changelog/version']],
        ]]], ['publish', 'report']],
        'ordinary-merge' => [['github' => ['event' => ['action' => 'closed', 'pull_request' => ['merged' => true]]]], []],
        'generated-head' => [[
            'github' => ['event_name' => 'workflow_call'],
            'needs' => ['version' => ['result' => 'success', 'outputs' => ['pull-request' => '7', 'head-sha' => str_repeat(
                'b',
                40,
            )]]],
        ], ['validate-version']],
    ] as $case => [$overrides, $eligibleJobs]) {
        $snapshot = array_replace_recursive($lifecycleSnapshot, $overrides);
        foreach (['check', 'dependabot', 'feedback', 'version', 'validate-version', 'publish', 'report'] as $jobName) {
            $evaluated = workflowScriptGuard($feedbackConditionGuard, $directory, [
                'FF_FEEDBACK_CONTEXT' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                'FF_FEEDBACK_CONDITION' => $lifecycle['jobs'][$jobName]['if'],
            ], [], 0);
            verifyWorkflow(
                ['eligible' => in_array($jobName, $eligibleJobs, true)] === $evaluated['outputs'],
                'Lifecycle event routing regressed: ' . $case . '/' . $jobName,
            );
            ++$assertions;
        }
    }
    $typedInputGuard = <<<'JS_WRAP'
    const snapshot = JSON.parse(process.env.FF_TYPED_CONTEXT);
    const expression = process.env.FF_TYPED_EXPRESSION.replace(
      /\b(?:github|inputs)(?:\.[A-Za-z_][A-Za-z0-9_-]*)+/g,
      path => JSON.stringify(path.split('.').reduce((value, key) => value?.[key], snapshot) ?? ''),
    );
    const format = (template, ...values) => template.replace(/\{(\d+)\}/g, (_, index) => String(values[Number(index)]));
    core.setOutput('value', new Function('format', 'fromJSON', 'return (' + expression + ')')(format, JSON.parse));
    JS_WRAP;
    foreach ([$repository, Yaml::parseFile($root . '/resources/workflows/changelog.yml')] as $caller) {
        foreach ([['120', 120], [120, 120], ['0', 0], [0, 0], ['', 0], [null, 0]] as [$number, $expected]) {
            $value = workflowScriptGuard($typedInputGuard, $directory, [
                'FF_TYPED_CONTEXT' => json_encode([
                    'inputs' => ['dependabot-pull-request' => $number]],
                    JSON_THROW_ON_ERROR,
                ),
                'FF_TYPED_EXPRESSION' => trim(
                    substr($caller['jobs']['changelog']['with']['dependabot-pull-request'], 3, -2),
                ),
            ], [], 0);
            verifyWorkflow(
                ['value' => $expected] === $value['outputs'],
                'Dispatch PR identifiers must reach reusable numeric inputs as numbers, including string-valued REST inputs.',
            );
            ++$assertions;
        }
        $rejected = workflowScriptGuard($typedInputGuard, $directory, [
            'FF_TYPED_CONTEXT' => json_encode([
                'inputs' => ['dependabot-pull-request' => '120oops']],
                JSON_THROW_ON_ERROR,
            ),
            'FF_TYPED_EXPRESSION' => trim(
                substr($caller['jobs']['changelog']['with']['dependabot-pull-request'], 3, -2),
            ),
        ], [], 1);
        verifyWorkflow([] === $rejected['outputs'], 'Malformed recovery numbers must not produce reusable inputs.');
        ++$assertions;
    }
    $actionWorkflow = Yaml::parseFile($root . '/.github/workflows/repository-action.yml');
    $composite = $actionWorkflow['jobs']['composite-action'];
    verifyWorkflow(
        ['pull_request'] === array_keys($actionWorkflow['on'])
            && ['contents' => 'read'] === $actionWorkflow['permissions']
            && '${{ github.event.pull_request.head.sha }}' === $composite['steps'][0]['with']['ref']
            && false === $composite['steps'][0]['with']['persist-credentials']
            && '${{ inputs.version-head || github.event.pull_request.head.sha || github.sha }}' === $repositoryCi['jobs']['phar-build']['steps'][0]['with']['ref']
            && !isset($composite['needs'])
            && 0 === count(
                array_filter($composite['steps'], static fn(array $step): bool => str_starts_with(
                    $step['uses'] ?? '',
                    'actions/download-artifact@',
                )),
            ),
        'The Action smoke must use the tracked binary at the same PR head, without inheriting a default-branch cache trigger or cross-workflow artifacts.',
    );
    foreach (['pull_request' => true, 'push' => false, 'workflow_dispatch' => false, 'workflow_call' => false, 'pull_request_target' => false] as $event => $eligible) {
        verifyWorkflow(
            $eligible === array_key_exists($event, $actionWorkflow['on']),
            'Only a pull request may trigger the local Action smoke.',
        );
        ++$assertions;
    }
    $compiled = $repositoryCi['jobs']['compiled'];
    $cancelledStep = workflowStep($compiled, 'Reject Cancelled Qualification');
    verifyWorkflow(
        'always()' === $compiled['if'] && 'cancelled()' === $cancelledStep['if'],
        'The required check must reject cancellation instead of skipping the job.',
    );
    workflowGuard($cancelledStep['run'], $directory, [], 1);
    $parity = workflowStep($compiled, 'Require Exact Final Head Parity');
    verifyWorkflow(
        str_contains($parity['if'], "github.event.pull_request.head.ref == 'changelog/version'")
            && str_contains($parity['if'], "github.ref == 'refs/heads/changelog/version'")
            && str_contains($parity['run'], 'cmp ')
            && str_contains(
                workflowStep($repository['jobs']['refresh-version'], 'Qualify the exact final head explicitly')['run'],
                'gh workflow run repository-ci.yml --ref changelog/version',
            ),
        'The final native head requires a real explicitly dispatched CI run and exact compiled parity.',
    );
    $versionSelectors = [
        'packaging' => $repositoryCi['jobs']['packaging']['steps'][0]['env']['FF_VERSION'],
        'compiled' => $compiled['steps'][0]['env']['VERSION_PR'],
    ];
    $paritySelectors = array_filter(
        $compiled['steps'],
        static fn(array $step): bool => isset($step['if']) && $step !== $cancelledStep,
    );
    verifyWorkflow(
        3 === count($paritySelectors),
        'The final-head checkout, download and comparison must each retain a parity selector.',
    );
    $parityDirectory = $directory . '/parity';
    $filesystem->dumpFile($parityDirectory . '/dist/changelog', 'approved');
    foreach (['approved' => 0, 'stale' => 1] as $candidate => $expected) {
        $filesystem->dumpFile($parityDirectory . '/phar/changelog', $candidate);
        workflowGuard($parity['run'], $parityDirectory, ['RUNNER_TEMP' => $parityDirectory], $expected);
    }
    $assertions += 5;
    foreach ([
        ['push', 'main', '', 0, 'fixture/consumer', false, false],
        ['push', 'main', '', 17, 'fixture/consumer', true, false],
        ['workflow_dispatch', 'main', '', 0, 'fixture/consumer', false, false],
        ['workflow_dispatch', 'main', '', 17, 'fixture/consumer', true, false],
        ['workflow_dispatch', 'feature', '', 0, 'fixture/consumer', false, false],
        ['workflow_dispatch', 'changelog/version', '', 0, 'fixture/consumer', false, false],
        ['workflow_dispatch', 'changelog/version', '', 17, 'fixture/consumer', true, true],
        ['pull_request', 'pull/17/merge', 'changelog/version', 0, 'fixture/consumer', true, true],
        ['pull_request', 'pull/17/merge', 'changelog/version', 0, 'fork/consumer', false, false],
        ['pull_request', 'pull/17/merge', 'feature', 0, 'fixture/consumer', false, false],
    ] as [$event, $ref, $branch, $number, $headRepository, $versionExpected, $parityExpected]) {
        $context = json_encode([
            'github' => ['event_name' => $event, 'ref' => 'refs/heads/' . $ref,
                'repository' => 'fixture/consumer',
                'event' => ['pull_request' => ['number' => 17,
                    'head' => ['ref' => $branch, 'repo' => ['full_name' => $headRepository]]]]],
            'inputs' => ['version-pr' => $number],
        ], JSON_THROW_ON_ERROR);
        $check = workflowScriptGuard($typedInputGuard, $directory, [
            'FF_TYPED_CONTEXT' => $context,
            'FF_TYPED_EXPRESSION' => trim(substr($compiled['name'], 3, -2)),
        ], [], 0);
        $manualSource = 'workflow_dispatch' === $event && 'changelog/version' !== $ref && 0 === $number;
        verifyWorkflow(
            ($manualSource ? 'Manual Source Validation' : 'Compiled CLI Matches Qualified Source') === $check['outputs']['value'],
            'Manual source validation must not satisfy the required check on a version head.',
        );
        ++$assertions;
        foreach ($versionSelectors as $name => $selector) {
            $evaluated = workflowScriptGuard($feedbackConditionGuard, $directory, [
                'FF_FEEDBACK_CONTEXT' => $context,
                'FF_FEEDBACK_CONDITION' => '(' . trim(substr($selector, 3, -2)) . ') > 0',
            ], [], 0);
            verifyWorkflow(['eligible' => $versionExpected] === $evaluated['outputs'],
                'Only an explicit managed operation or same-repository managed PR requires a candidate: ' . $name);
            ++$assertions;
        }
        $evaluated = workflowScriptGuard($feedbackConditionGuard, $directory, [
            'FF_FEEDBACK_CONTEXT' => $context,
            'FF_FEEDBACK_CONDITION' => $repositoryCi['jobs']['version-proof']['if'],
        ], [], 0);
        verifyWorkflow(['eligible' => $versionExpected] === $evaluated['outputs'],
            'The candidate consumers and native proof must select the same repository-scoped managed operation.');
        ++$assertions;
        foreach ($paritySelectors as $selector) {
            $evaluated = workflowScriptGuard($feedbackConditionGuard, $directory, [
                'FF_FEEDBACK_CONTEXT' => $context,
                'FF_FEEDBACK_CONDITION' => $selector['if'],
            ], [], 0);
            verifyWorkflow(['eligible' => $parityExpected] === $evaluated['outputs'],
                'Parity checkout, download and comparison require a final managed head from this repository.');
            ++$assertions;
        }
    }
    $qualification = workflowStep(
        $compiled,
        'Require Successful Source And Artifact Qualification',
    );
    $qualified = ['MANAGED_DISPATCH' => 'false', 'ARTIFACT_ID' => '123', 'CANDIDATE' => 'success', 'RUNTIME' => 'success', 'PACKAGING' => 'success',
        'COMPONENTS' => 'success', 'TESTS' => 'success', 'WINDOWS' => 'success'];
    workflowGuard($qualification['run'], $directory, [...$qualified, 'VERSION_PR' => '1', 'HEAD_BRANCH' => ''], 0);
    foreach (array_diff(array_keys($qualified), ['MANAGED_DISPATCH']) as $gate) {
        foreach (['failure', 'cancelled', 'skipped', ''] as $result) {
            workflowGuard($qualification['run'], $directory, [...$qualified, 'VERSION_PR' => '1', $gate => $result], 1);
            ++$assertions;
        }
    }
    workflowGuard($qualification['run'], $directory,
        [...$qualified, 'CANDIDATE' => 'skipped', 'RUNTIME' => 'skipped', 'VERSION_PR' => '0', 'HEAD_BRANCH' => 'feature'], 0);
    workflowGuard($qualification['run'], $directory,
        [...$qualified, 'CANDIDATE' => 'skipped', 'RUNTIME' => 'skipped', 'VERSION_PR' => '17', 'HEAD_BRANCH' => 'changelog/version'], 1);
    workflowGuard($qualification['run'], $directory,
        [...$qualified, 'MANAGED_DISPATCH' => 'true', 'VERSION_PR' => '0',
            'CANDIDATE' => 'skipped', 'RUNTIME' => 'skipped'], 1);
    workflowGuard($qualification['run'], $directory,
        [...$qualified, 'MANAGED_DISPATCH' => 'true', 'VERSION_PR' => '17'], 0);
    $assertions += 2;
    foreach (['valid', 'invalid', 'obsolete', ''] as $status) {
        foreach (['always', 'on-failure', 'never'] as $mode) {
            foreach ([false, true] as $cancelled) {
                $evaluated = workflowScriptGuard($feedbackConditionGuard, $directory, [
                    'FF_FEEDBACK_CONTEXT' => json_encode([
                        'cancelled' => $cancelled, 'inputs' => ['comment-mode' => $mode],
                        'needs' => ['status' => ['outputs' => ['status' => $status]]],
                    ], JSON_THROW_ON_ERROR),
                    'FF_FEEDBACK_CONDITION' => $comment['if'],
                ], [], 0);
                verifyWorkflow(
                    ['eligible' => ! $cancelled && 'obsolete' !== $status && 'never' !== $mode] === $evaluated['outputs'],
                    'Obsolete feedback must never enter the comment job; real failures retain their configured feedback.',
                );
                ++$assertions;
            }
        }
    }
    foreach (['success', 'failure', 'skipped', 'cancelled'] as $outcome) {
        $evaluated = workflowScriptGuard($feedbackConditionGuard, $directory, [
            'FF_FEEDBACK_CONTEXT' => json_encode([
                'steps' => ['operation' => ['outcome' => $outcome]]],
                JSON_THROW_ON_ERROR,
            ),
            'FF_FEEDBACK_CONDITION' => $preserveFailure['if'],
        ], [], 0);
        verifyWorkflow(
            ['eligible' => 'success' !== $outcome] === $evaluated['outputs'],
            'An explicit obsolete result exits successfully; all unsuccessful operation outcomes retain the failure gate.',
        );
        ++$assertions;
    }
    $movedBase = str_repeat('e', 40);
    $resolved = workflowScriptGuard(
        $feedback['jobs']['status']['steps'][0]['with']['script'],
        $directory,
        [
            'FF_RUNTIME_REPOSITORY' => 'php-fast-forward/changelog',
            'FF_RUNTIME_SHA' => str_repeat('c', 40),
            'FF_EVENT' => 'pull_request_target', 'FF_REF' => 'refs/heads/main',
            'FF_EVENT_PR' => '7', 'FF_PR' => '7', 'FF_HEAD' => str_repeat('d', 40),
            'FF_BASE' => '', 'FF_BRANCH' => 'main', 'FF_COMMENT_MODE' => 'always',
        ],
        ['state' => 'open', 'head' => ['sha' => str_repeat('d', 40)], 'base' => ['sha' => $movedBase, 'ref' => 'main']],
        0,
    );
    verifyWorkflow(
        ['base' => $movedBase] === $resolved['outputs'] && 1 === count($resolved['requests']),
        'Post-Dependabot feedback must read the moved API base for the newly authored immutable head.',
    );
    ++$assertions;
    $authenticationEnvironment = [
        'FF_AUTH_CLIENT_ID' => '', 'FF_AUTH_PRIVATE_KEY' => '', 'FF_AUTH_TOKEN' => '',
        'FF_AUTH_REPOSITORY' => 'fixture/consumer', 'FF_AUTH_OPERATION' => 'version',
        'FF_AUTH_READ_ALERTS' => 'false',
        'FF_AUTH_BRANCH' => 'main', 'FF_AUTH_EVENT' => 'push', 'FF_AUTH_REF' => 'refs/heads/main',
        'FF_AUTH_DEFAULT_BRANCH' => 'main', 'FF_AUTH_CALLER_REPOSITORY' => 'fixture/consumer',
        'FF_AUTH_ACTION' => 'opened', 'FF_AUTH_AUTHOR' => 'dependabot[bot]',
        'FF_AUTH_HEAD_REPOSITORY' => 'fixture/consumer', 'FF_AUTH_MERGED' => 'true',
    ];
    $appCredentials = ['FF_AUTH_CLIENT_ID' => 'Iv23.fixture', 'FF_AUTH_PRIVATE_KEY' => 'synthetic-private-key'];
    foreach ([
        [[], 0, false], [['FF_AUTH_TOKEN' => 'synthetic-existing-token'], 0, false],
        [$appCredentials, 0, true],
        [['FF_AUTH_CLIENT_ID' => 'Iv23.fixture'], 1, false],
        [['FF_AUTH_PRIVATE_KEY' => 'synthetic-private-key'], 1, false],
        [[...$appCredentials, 'FF_AUTH_TOKEN' => 'synthetic-existing-token'], 1, false],
        [[...$appCredentials, 'FF_AUTH_EVENT' => 'pull_request'], 1, false],
        [[...$appCredentials, 'FF_AUTH_REF' => 'refs/heads/feature'], 1, false],
        [[...$appCredentials, 'FF_AUTH_REPOSITORY' => "fixture/consumer\nowner=attacker"], 1, false],
        [[...$appCredentials, 'FF_AUTH_REPOSITORY' => 'fixture/consumer,other'], 1, false],
        [[...$appCredentials, 'FF_AUTH_OPERATION' => 'unknown'], 1, false],
        [[...$appCredentials, 'FF_AUTH_READ_ALERTS' => 'true'], 1, false],
        [[...$appCredentials, 'FF_AUTH_READ_ALERTS' => 'invalid'], 1, false],
        [[...$appCredentials, 'FF_AUTH_OPERATION' => 'status', 'FF_AUTH_EVENT' => 'pull_request_target'], 0, true],
        [[...$appCredentials, 'FF_AUTH_OPERATION' => 'comment', 'FF_AUTH_EVENT' => 'pull_request_target'], 0, true],
        [[...$appCredentials, 'FF_AUTH_OPERATION' => 'comment', 'FF_AUTH_EVENT' => 'pull_request_target', 'FF_AUTH_ACTION' => 'closed'], 1, false],
        [[...$appCredentials, 'FF_AUTH_OPERATION' => 'dependabot', 'FF_AUTH_EVENT' => 'pull_request_target'], 0, true],
        [[...$appCredentials, 'FF_AUTH_OPERATION' => 'dependabot', 'FF_AUTH_EVENT' => 'pull_request_target', 'FF_AUTH_AUTHOR' => 'human'], 1, false],
        [[...$appCredentials, 'FF_AUTH_OPERATION' => 'dependabot', 'FF_AUTH_EVENT' => 'pull_request_target', 'FF_AUTH_HEAD_REPOSITORY' => 'fork/consumer'], 1, false],
        [[...$appCredentials, 'FF_AUTH_OPERATION' => 'dependabot', 'FF_AUTH_EVENT' => 'workflow_dispatch'], 0, true],
        [[...$appCredentials, 'FF_AUTH_OPERATION' => 'renovate', 'FF_AUTH_EVENT' => 'pull_request_target', 'FF_AUTH_AUTHOR' => 'renovate[bot]'], 0, true],
        [[...$appCredentials, 'FF_AUTH_OPERATION' => 'renovate', 'FF_AUTH_EVENT' => 'pull_request_target', 'FF_AUTH_AUTHOR' => 'human'], 1, false],
        [[...$appCredentials, 'FF_AUTH_OPERATION' => 'renovate', 'FF_AUTH_EVENT' => 'pull_request_target', 'FF_AUTH_AUTHOR' => 'renovate[bot]', 'FF_AUTH_READ_ALERTS' => 'true'], 1, false],
        [[...$appCredentials, 'FF_AUTH_OPERATION' => 'renovate', 'FF_AUTH_EVENT' => 'workflow_dispatch'], 1, false],
        [[...$appCredentials, 'FF_AUTH_OPERATION' => 'dependabot', 'FF_AUTH_EVENT' => 'workflow_dispatch',
            'FF_AUTH_BRANCH' => 'feature', 'FF_AUTH_REF' => 'refs/heads/feature'], 1, false],
        [[...$appCredentials, 'FF_AUTH_OPERATION' => 'dependabot', 'FF_AUTH_EVENT' => 'workflow_dispatch',
            'FF_AUTH_REPOSITORY' => 'other/repo'], 1, false],
        [[...$appCredentials, 'FF_AUTH_OPERATION' => 'publish', 'FF_AUTH_EVENT' => 'pull_request_target', 'FF_AUTH_ACTION' => 'closed'], 0, true],
        [['FF_AUTH_CLIENT_ID' => 'Iv23.fixture', 'FF_AUTH_OPERATION' => 'publish',
            'FF_AUTH_EVENT' => 'pull_request_target', 'FF_AUTH_ACTION' => 'closed'], 1, false],
        [[...$appCredentials, 'FF_AUTH_OPERATION' => 'publish', 'FF_AUTH_EVENT' => 'pull_request_target', 'FF_AUTH_ACTION' => 'closed', 'FF_AUTH_MERGED' => 'false'], 1, false],
        [[...$appCredentials, 'FF_AUTH_OPERATION' => 'publish', 'FF_AUTH_EVENT' => 'pull_request_target'], 1, false],
        [[...$appCredentials, 'FF_AUTH_OPERATION' => 'history', 'FF_AUTH_EVENT' => 'workflow_dispatch'], 0, true],
    ] as [$overrides, $expected, $appEnabled]) {
        $output = workflowGuard($auth['runs']['steps'][0]['run'], $directory, [
            ...$authenticationEnvironment, ...$overrides,
        ], $expected);
        verifyWorkflow(
            0 === $expected ? str_contains($output, 'app=' . ($appEnabled ? 'true' : 'false') . "\n") : '' === $output,
            'Rejected credentials/events must produce no scope capable of authorizing a token.',
        );
        verifyWorkflow(! str_contains($output, 'synthetic-'), 'Scope outputs must contain no credential bytes.');
        ++$assertions;
    }
    foreach ([
        'version' => ['write', 'write', 'read', ''],
        'dependabot' => ['write', 'read', '', ''],
        'status' => ['read', 'read', 'read', 'write'],
        'comment' => ['read', 'write', '', ''],
        'publish' => ['write', 'read', '', ''],
        'history' => ['read', '', '', ''],
    ] as $operation => $permissions) {
        $event = match ($operation) {
            'dependabot', 'status', 'comment', 'publish' => 'pull_request_target',
            'history' => 'workflow_dispatch',
            default => 'push',
        };
        foreach ([false, true] as $appEnabled) {
            $output = workflowGuard($auth['runs']['steps'][0]['run'], $directory, [
                ...$authenticationEnvironment, ...($appEnabled ? $appCredentials : []),
                'FF_AUTH_OPERATION' => $operation, 'FF_AUTH_EVENT' => $event,
                'FF_AUTH_ACTION' => 'publish' === $operation ? 'closed' : 'opened',
            ], 0);
            verifyWorkflow(
                str_contains($output, 'app=' . ($appEnabled ? 'true' : 'false') . "\n"),
                'Permission cases must exercise both fallback and enabled App authentication.',
            );
            $permissionNames = ['contents', 'pull-requests', 'issues', 'statuses'];
            foreach (array_combine($permissionNames, $permissions) as $permission => $level) {
                verifyWorkflow(
                    str_contains($output, $permission . '=' . $level . "\n"),
                    'App permissions must match the exact operation.',
                );
                verifyWorkflow(
                    '${{ steps.scope.outputs.' . $permission . ' }}' === $mint['with']['permission-' . $permission],
                    'Permission scope must reach the official token action.',
                );
            }
            verifyWorkflow(
                str_contains($output, "owner=fixture\nrepository=consumer\n"),
                'Tokens must target only the selected repository.',
            );
            verifyWorkflow(
                str_contains($output, "vulnerability-alerts=\n"),
                'Default operations must not request access to Dependabot alerts.',
            );
            ++$assertions;
        }
    }
    foreach (['false' => '', 'true' => 'read'] as $requested => $permission) {
        $output = workflowGuard($auth['runs']['steps'][0]['run'], $directory, [
            ...$authenticationEnvironment, ...$appCredentials,
            'FF_AUTH_OPERATION' => 'dependabot', 'FF_AUTH_EVENT' => 'pull_request_target',
            'FF_AUTH_READ_ALERTS' => $requested,
        ], 0);
        verifyWorkflow(
            str_contains($output, 'vulnerability-alerts=' . $permission . "\n")
                && '${{ steps.scope.outputs.vulnerability-alerts }}' === $mint['with']['permission-vulnerability-alerts'],
            'Only explicitly requested Dependabot alert evidence may add read permission.',
        );
        ++$assertions;
    }
    $dependabotWorkflow = Yaml::parseFile($root . '/.github/workflows/changelog-dependabot.yml');
    $dependabotAuth = workflowStep($dependabotWorkflow['jobs']['changelog'], 'Authenticate Trusted GitHub Operations');
    verifyWorkflow(
        '[]' === $dependabotWorkflow['on']['workflow_call']['inputs']['security-alert-numbers']['default']
            && '${{ github.event.pull_request.user.login != \'renovate[bot]\' && inputs.security-alert-numbers != \'\' && inputs.security-alert-numbers != \'[]\' }}'
                === $dependabotAuth['with']['read-dependabot-alerts']
            && ! isset($lifecycle['jobs']['dependabot']['with']['security-alert-numbers']),
        'The facade must retain no alert grant; the individual workflow opts in only for explicit alert metadata.',
    );
    ++$assertions;
    foreach ([['fixture-app[bot]', 'fixture-app', 0], ['github-actions[bot]', 'fixture-app', 1],
        ['fixture-app[bot]', '', 1], ['$(touch unexpected)[bot]', 'fixture-app', 1]] as [$actor, $slug, $expected]) {
        workflowGuard($auth['runs']['steps'][2]['run'], $directory, [
            'FF_AUTH_ACTOR' => $actor, 'FF_AUTH_APP_SLUG' => $slug,
        ], $expected);
        ++$assertions;
    }
    verifyWorkflow(! is_file($directory . '/unexpected'), 'Bot login must remain literal data.');
    // GitHub's default Bash runner stops at the first failing output check.
    $documentationGuard = "set -e\n" . workflowStep($documentation, 'Require Rendered Guides And API')['run'];
    workflowGuard($documentationGuard, $directory, [], 1);

    foreach (['index.html', 'adoption.html'] as $page) {
        $filesystem->dumpFile($directory . '/.build/docs/' . $page, '<html>Fixture guide.</html>');
        workflowGuard($documentationGuard, $directory, [], 1);
    }

    $apiPage = $directory . '/.build/docs/namespaces/fastforward-changelog.html';
    $filesystem->dumpFile($apiPage, '');
    workflowGuard($documentationGuard, $directory, [], 1);
    $filesystem->dumpFile($apiPage, '<html>Fixture namespace reference.</html>');
    workflowGuard($documentationGuard, $directory, [], 0);
    $assertions += 5;

    $head = str_repeat('a', 40);
    $base = str_repeat('b', 40);
    $environment = [
        'FF_RUNTIME_REPOSITORY' => 'php-fast-forward/changelog', 'FF_RUNTIME_SHA' => str_repeat('c', 40),
        'FF_EVENT' => 'pull_request_target', 'FF_REF' => 'refs/heads/main',
        'FF_EVENT_PR' => '7', 'FF_PR' => '7', 'FF_HEAD' => $head,
        'FF_BASE' => $base, 'FF_BRANCH' => 'main', 'FF_COMMENT_MODE' => 'always',
    ];
    $pr = ['state' => 'open', 'head' => ['sha' => $head], 'base' => ['sha' => $base, 'ref' => 'main']];
    $guard = $feedback['jobs']['status']['steps'][0]['with']['script'];
    foreach ([
        [[], 0], [['FF_BASE' => ''], 0], [['FF_COMMENT_MODE' => 'on-failure'], 0],
        [['FF_COMMENT_MODE' => 'never'], 0], [['FF_EVENT' => 'push'], 0],
        [['FF_EVENT' => 'workflow_dispatch'], 0], [['FF_BRANCH' => 'master', 'FF_REF' => 'refs/heads/master'], 0],
        [['FF_EVENT' => 'pull_request'], 1], [['FF_EVENT_PR' => '8'], 1],
        [['FF_EVENT' => 'push', 'FF_REF' => 'refs/heads/feature'], 1],
        [['FF_EVENT' => 'workflow_dispatch', 'FF_REF' => 'refs/heads/feature'], 1],
        [['FF_RUNTIME_SHA' => 'main'], 1], [['FF_PR' => '7; touch unexpected'], 1],
        [['FF_HEAD' => 'moving-branch'], 1], [['FF_BASE' => 'short'], 1],
        [['FF_COMMENT_MODE' => 'sometimes'], 1], [['FF_RUNTIME_REPOSITORY' => ''], 1],
        [['FF_PR' => '9007199254740993'], 1], [['FF_PR' => '0'], 1],
        [['FF_PR' => '7\n'], 1],
        [['FF_BASE' => '', 'FF_FIXTURE_API_FAILURE' => '1'], 1],
    ] as [$overrides, $expected]) {
        $result = workflowScriptGuard($guard, $directory, [...$environment, ...$overrides], $pr, $expected);
        verifyWorkflow(
            0 !== $expected || ['base' => $base] === $result['outputs'],
            'Resolved base output must be an exact immutable SHA.',
        );
        verifyWorkflow(
            count($result['requests']) === ('' === ($overrides['FF_BASE'] ?? $base) ? 1 : 0),
            'Explicit bases and rejected identities must not query the API.',
        );
        ++$assertions;
    }
    workflowScriptGuard($guard, $directory, [...$environment, 'FF_BASE' => ''],
        [...$pr, 'base' => ['sha' => 'main', 'ref' => 'main']], 1);
    $managed = [...$environment, 'FF_EVENT' => 'push', 'FF_BASE' => '', 'FF_MANAGED_BRANCH' => 'changelog/version',
        'FF_AUTOMATION_ACTOR' => 'github-actions[bot]'];
    $repo = ['full_name' => 'fixture/consumer'];
    $snapshot = [...$pr, 'number' => 7, 'user' => ['type' => 'Bot', 'login' => 'github-actions[bot]'],
        'head' => [...$pr['head'], 'ref' => 'changelog/version', 'repo' => $repo], 'base' => [...$pr['base'], 'repo' => $repo]];
    foreach ([
        [], ['state' => 'closed'], ['number' => 8], ['user' => ['type' => 'User']], ['user' => ['login' => 'other[bot]']],
        ['head' => ['sha' => $base]], ['head' => ['ref' => 'other']], ['head' => ['repo' => ['full_name' => 'fork/repo']]],
        ['base' => ['ref' => 'other']], ['base' => ['repo' => ['full_name' => 'other/repo']]],
    ] as $changes) {
        $result = workflowScriptGuard($guard, $directory, $managed, array_replace_recursive($snapshot, $changes), 0);
        verifyWorkflow(
            ['base' => $base, ...([] === $changes ? ['version-head' => 'true'] : [])] === $result['outputs'],
            'Generated feedback requires the open same-repository Bot PR at the exact selected head and branches.',
        );
        ++$assertions;
    }
    verifyWorkflow(! is_file($directory . '/unexpected'), 'PR metadata must never become executable shell text.');
    $guard = $comment['steps'][0]['with']['script'];
    foreach ([
        [$pr, $base, true], [$pr, '', true],
        [[...$pr, 'state' => 'closed'], $base, false],
        [[...$pr, 'head' => ['sha' => str_repeat('d', 40)]], $base, false],
        [[...$pr, 'base' => ['sha' => str_repeat('d', 40), 'ref' => 'main']], $base, false],
        [[...$pr, 'base' => ['sha' => $base, 'ref' => 'other']], $base, false],
    ] as [$snapshot, $expectedBase, $current]) {
        $result = workflowScriptGuard($guard, $directory, [...$environment, 'FF_BASE' => $expectedBase], $snapshot, 0);
        verifyWorkflow(
            ($current ? ['current' => 'true'] : []) === $result['outputs'],
            'Moved or closed PR feedback must not overwrite a newer comment.',
        );
        ++$assertions;
    }
    foreach ([['FF_PR' => '7; touch unexpected'], ['FF_PR' => '9007199254740993'],
        ['FF_HEAD' => 'moving-branch'], ['FF_BASE' => 'main'], ['FF_FIXTURE_API_FAILURE' => '1']] as $overrides) {
        workflowScriptGuard($guard, $directory, [...$environment, ...$overrides], $pr, 1);
        ++$assertions;
    }
    foreach ([$feedback['jobs']['status']['steps'][0], $comment['steps'][0]] as $step) {
        verifyWorkflow(
            'actions/github-script@v9.0.0' === $step['uses']
                && '${{ secrets.token || github.token }}' === $step['with']['github-token']
                && ! str_contains($step['with']['script'], '${{'),
            'SDK guards must use the verified action version and inert environment input.',
        );
        ++$assertions;
    }
    workflowGuard($preserveFailure['run'], $directory, [], 1);
    $assertions += 3;
} finally {
    $filesystem->remove($directory);
}

$channels = Yaml::parseFile($root . '/.github/workflows/repository-release-channels.yml');
$channelJob = $channels['jobs']['channel'];
verifyWorkflow(
    ['release' => ['types' => ['published', 'edited']]] === $channels['on']
        && ! isset($repository['jobs']['channels'])
        && 'release-channels' === $channelJob['environment']
        && ['contents' => 'read'] === $channelJob['permissions']
        && 'release-channels-${{ github.repository }}' === $channels['concurrency']['group']
        && false === $channels['concurrency']['cancel-in-progress']
        && str_contains($channelJob['if'], "github.repository == 'php-fast-forward/changelog'")
        && str_contains($channelJob['if'], 'github.event.release.draft == false')
        && str_contains($channelJob['if'], 'github.event.release.prerelease == false'),
    'Channels require a real published stable release event, a trusted repository and a non-cancelling lock.',
);
++$assertions;
verifyWorkflow(
    'Actions-R-Us/actions-tagger@330ddfac760021349fef7ff62b372f2f691c20fb'
        === workflowStep($channelJob, 'Update The Released Major Branch')['uses']
        && [
            'token' => '${{ steps.channel-app.outputs.token }}',
            'prefer_branch_releases' => 'true', 'publish_latest_tag' => '${{ steps.release.outputs.latest }}',
        ] === workflowStep($channelJob, 'Update The Released Major Branch')['with']
        && [
            'client-id' => '${{ vars.RELEASE_CHANNEL_APP_CLIENT_ID }}',
            'private-key' => '${{ secrets.RELEASE_CHANNEL_APP_PRIVATE_KEY }}',
            'owner' => 'php-fast-forward', 'repositories' => 'changelog',
            'permission-contents' => 'write', 'permission-workflows' => 'write',
            'skip-token-revoke' => 'false',
        ] === workflowStep($channelJob, 'Create The Channel App Token')['with']
        && 3 === count($channelJob['steps'])
        && "steps.release.outputs.promote == 'true'" === workflowStep($channelJob, 'Create The Channel App Token')['if']
        && "steps.release.outputs.promote == 'true'" === workflowStep(
            $channelJob,
            'Update The Released Major Branch',
        )['if'],
    'The requested Marketplace branch-mode candidate uses the repository-scoped App without restoring a custom updater.',
);
++$assertions;

$channelDirectory = sys_get_temp_dir() . '/changelog-channel-selection-' . bin2hex(random_bytes(6));
$filesystem->mkdir($channelDirectory);
try {
    $selection = workflowStep($channelJob, 'Select The Published Release Channels');
    verifyWorkflow(
        'actions/github-script@v9.0.0' === $selection['uses'],
        'Release selection uses the existing SDK action.',
    );
    $tags = array_map(static fn(string $name): array => ['name' => $name],
        ['v0.4.1', 'v0.4.2', 'v1.0.0', 'v1.1.0', 'latest']);
    foreach ([
        ['v0.4.2', array_slice($tags, 0, 2), ['promote' => true, 'latest' => true], 0],
        ['v0.4.1', $tags, ['promote' => false, 'latest' => false], 0],
        ['v1.0.0', array_slice($tags, 0, 3), ['promote' => true, 'latest' => true], 0],
        ['v1.0.0', $tags, ['promote' => false, 'latest' => false], 0],
        ['v0.4.3', [...$tags, ['name' => 'v0.4.3']], ['promote' => true, 'latest' => false], 0],
        ['v0', $tags, [], 1], ['v1.0.0-rc1', $tags, [], 1], ["v0.4.2\n", $tags, [], 1],
    ] as [$tag, $catalog, $outputs, $status]) {
        $result = workflowScriptGuard($selection['with']['script'], $channelDirectory, [
            'FF_RELEASE_TAG' => $tag,
        ], ['tags' => $catalog], $status);
        verifyWorkflow(
            $outputs === $result['outputs'],
            'Release selection must suppress stale majors and cross-major latest regression.',
        );
        ++$assertions;
    }
    workflowScriptGuard($selection['with']['script'], $channelDirectory, [
        'FF_RELEASE_TAG' => 'v0.4.2', 'FF_FIXTURE_API_FAILURE' => '1',
    ], [], 1);
    ++$assertions;
    $wrongEndpoint = str_replace(
        'github.rest.repos.listTags',
        'github.rest.pulls.get',
        $selection['with']['script'],
        $endpointReplacements,
    );
    verifyWorkflow(1 === $endpointReplacements, 'The endpoint mutation must replace the actual tag request.');
    workflowScriptGuard($wrongEndpoint, $channelDirectory, ['FF_RELEASE_TAG' => 'v0.4.2'], ['tags' => $tags], 1);
    $assertions += 2;
    $activation = sprintf(
        "const vars = { RELEASE_CHANNEL_PUBLICATION_ENABLED: process.env.FF_PUBLICATION_ENABLED };
"
        . "const secrets = { RELEASE_CHANNEL_APP_PRIVATE_KEY: 'synthetic-staged-publisher-key' };
"
        . "core.setOutput('client-id', %s); core.setOutput('environment', %s); core.setOutput('key-enabled', Boolean(%s));",
        substr($repositoryLifecycle['with']['publish-app-client-id'], 3, -2),
        substr($repositoryLifecycle['with']['publish-environment'], 3, -2),
        substr($repositoryLifecycle['secrets']['publish-app-private-key'], 3, -2),
    );
    foreach (['', 'false', 'true'] as $enabled) {
        $result = workflowScriptGuard($activation, $channelDirectory, ['FF_PUBLICATION_ENABLED' => $enabled], [], 0);
        verifyWorkflow(
            ['client-id' => 'true' === $enabled ? 'Iv23liHqRng02H747IYa' : '',
                'environment' => 'true' === $enabled ? 'release-channels' : '',
                'key-enabled' => 'true' === $enabled] === $result['outputs'],
            'The publisher App must be opt-in so unstaged credentials cannot break the existing publication route.',
        );
        ++$assertions;
    }
    $channelActivation = "const vars = { RELEASE_CHANNEL_PUBLICATION_ENABLED: process.env.FF_PUBLICATION_ENABLED };\n"
        . "github.repository = 'php-fast-forward/changelog'; github.event = { release: { draft: false, prerelease: false } };\n"
        . "core.setOutput('enabled', Boolean(" . $channelJob['if'] . '));';
    foreach (['', 'false', 'true'] as $enabled) {
        $result = workflowScriptGuard(
            $channelActivation,
            $channelDirectory,
            ['FF_PUBLICATION_ENABLED' => $enabled],
            [],
            0,
        );
        verifyWorkflow(
            ['enabled' => 'true' === $enabled] === $result['outputs'],
            'Staged channel credentials must remain inactive until the explicit repository opt-in.',
        );
        ++$assertions;
    }

    // Evaluate the actual YAML credential expressions and then execute the auth boundary.
    $keyExpression = workflowStep($publicationJob, 'Authenticate Trusted GitHub Operations')['with']['app-private-key'];
    $expression = static fn(string $value): string => (string) preg_replace(
        '/\b(inputs|secrets)\.([A-Za-z0-9_-]+)/',
        '$1["$2"]',
        substr($value, 3, -2),
    );
    foreach ([
        ['', '', '', '', 'raw-token', 'staged-key', '', '', 'raw-token', 0],
        ['', '', '', '', '', 'staged-key', '', '', '', 0],
        ['', '', 'explicit-key', '', 'raw-token', 'staged-key', '', 'explicit-key', 'raw-token', 1],
        ['', '', 'explicit-key', '', '', 'staged-key', '', 'explicit-key', '', 1],
        ['legacy-id', '', 'legacy-key', 'unused-publisher-key', '', 'staged-key', 'legacy-id', 'legacy-key', '', 0],
        [
            'legacy-id',
            'publisher-id',
            'legacy-key',
            'publisher-key',
            'raw-token',
            'staged-key',
            'publisher-id',
            'publisher-key',
            '',
            0,
        ],
        ['legacy-id', 'publisher-id', 'legacy-key', '', '', 'staged-key', 'publisher-id', 'staged-key', '', 0],
        ['legacy-id', 'publisher-id', 'legacy-key', '', '', '', 'publisher-id', '', '', 1],
    ] as [$legacyId, $publisherId, $legacyKey, $publisherKey, $token, $environmentKey, $expectedId, $expectedKey, $expectedToken, $status]) {
        $script = 'let inputs = ' . json_encode([
            'app-client-id' => $legacyId, 'publish-app-client-id' => $publisherId],
            JSON_THROW_ON_ERROR,
        )
            . '; let secrets = ' . json_encode([
                'app-private-key' => $legacyKey, 'publish-app-private-key' => $publisherKey, 'token' => $token],
                JSON_THROW_ON_ERROR,
            ) . ";\n"
            . 'const id = ' . $expression($lifecycle['jobs']['publish']['with']['app-client-id']) . ";\n"
            . 'const key = ' . $expression($lifecycle['jobs']['publish']['secrets']['app-private-key']) . ";\n"
            . 'const token = ' . $expression($lifecycle['jobs']['publish']['secrets']['token']) . ";\n"
            . 'inputs = { "app-client-id": id }; secrets = { "app-private-key": key, "RELEASE_CHANNEL_APP_PRIVATE_KEY": '
            . json_encode($environmentKey, JSON_THROW_ON_ERROR) . " };\n"
            . 'core.setOutput("id", id); core.setOutput("key", ' . $expression($keyExpression) . '); core.setOutput("token", token);';
        $result = workflowScriptGuard($script, $channelDirectory, [], [], 0)['outputs'];
        verifyWorkflow(
            ['id' => $expectedId, 'key' => $expectedKey, 'token' => $expectedToken] === $result,
            'Publication credentials must preserve one selected identity, ignore staged keys in token mode and never borrow a legacy key for a different App.',
        );
        workflowGuard($auth['runs']['steps'][0]['run'], $channelDirectory, [
            'FF_AUTH_CLIENT_ID' => $result['id'], 'FF_AUTH_PRIVATE_KEY' => $result['key'],
            'FF_AUTH_TOKEN' => $result['token'], 'FF_AUTH_REPOSITORY' => 'owner/repository',
            'FF_AUTH_OPERATION' => 'publish', 'FF_AUTH_READ_ALERTS' => 'false',
            'FF_AUTH_EVENT' => 'pull_request_target', 'FF_AUTH_ACTION' => 'closed',
            'FF_AUTH_MERGED' => 'true', 'FF_AUTH_HEAD_REPOSITORY' => 'owner/repository',
        ], $status);
        $assertions += 2;
    }
} finally {
    $filesystem->remove($channelDirectory);
}

verifyWorkflow(
    1 === preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', 'RELEASE_CHANNEL_APP_PRIVATE_KEY')
        && 0 === preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', 'app-private-key')
        && isset($publicationWorkflow['on']['workflow_call']['secrets']['RELEASE_CHANNEL_APP_PRIVATE_KEY'])
        && "\${{ inputs.publish-app-client-id != '' && secrets.publish-app-private-key || '' }}"
            === $lifecycle['jobs']['publish']['secrets']['RELEASE_CHANNEL_APP_PRIVATE_KEY']
        && "\${{ secrets.app-private-key || (inputs.app-client-id != '' && secrets.RELEASE_CHANNEL_APP_PRIVATE_KEY) || '' }}"
            === workflowStep($publicationJob, 'Authenticate Trusted GitHub Operations')['with']['app-private-key'],
    'Environment secrets require a valid underscore name forwarded separately from logical workflow-call aliases.',
);
++$assertions;

verifyWorkflow(
    '' === $lifecycle['on']['workflow_call']['inputs']['publish-app-client-id']['default']
        && '' === $lifecycle['on']['workflow_call']['inputs']['publish-environment']['default']
        && '' === $publicationWorkflow['on']['workflow_call']['inputs']['environment']['default']
        && '${{ inputs.environment }}' === $publicationJob['environment']
        && false === $publicationWorkflow['on']['workflow_call']['secrets']['RELEASE_CHANNEL_APP_PRIVATE_KEY']['required']
        && ! isset(workflowStep($publicationJob, 'Authenticate Trusted GitHub Operations')['with']['automation-actor'])
        && '${{ inputs.automation-actor }}'
            === workflowStep($publicationJob, 'Run The Shared Publish Action')['with']['automation-actor']
        && str_contains(
            $repositoryLifecycle['with']['publish-app-client-id'],
            'vars.RELEASE_CHANNEL_PUBLICATION_ENABLED',
        )
        && str_contains(
            $repositoryLifecycle['with']['publish-environment'],
            'vars.RELEASE_CHANNEL_PUBLICATION_ENABLED',
        ),
    'A separate publisher App must preserve the original managed-PR Bot verification and default consumer behavior.',
);
++$assertions;

$report = $lifecycle['jobs']['report'];
verifyWorkflow(
    ['version', 'publish'] === $report['needs']
        && str_contains($report['if'], '!cancelled()')
        && [] === $report['permissions']
        && '${{ fromJSON(inputs.runs-on) }}' === $report['runs-on'],
    'The lifecycle report must observe both stages even after failure or skips without requesting API permissions.',
);
++$assertions;
$summaryStep = workflowStep($report, 'Summarize The Lifecycle Without Changing Its Outcome');
verifyWorkflow(
    '${{ inputs.prepare-release }}' === $summaryStep['env']['FF_PREPARATION_ENABLED'],
    'The visible summary must receive the configured preparation setting.',
);
++$assertions;
$summaryDirectory = sys_get_temp_dir() . '/changelog-summary-' . bin2hex(random_bytes(6));
$filesystem->mkdir($summaryDirectory);
try {
    foreach ([
        ['success', 'skipped', 'true', 'true', 'false', 'created', '', 'Automatic publication is enabled.', ''],
        ['success', 'skipped', 'true', 'false', 'false', 'created', '', 'Publication is disabled', '::warning::'],
        ['skipped', 'success', 'true', 'true', 'false', '', 'published', 'Publication result: `published`.', ''],
        ['skipped', 'failure', 'true', 'true', 'false', '', '', 'Action required', '::error::'],
        ['failure', 'skipped', 'true', 'true', 'false', '', '', 'Action required', '::error::'],
        ['success', 'skipped', 'true', 'true', 'true', 'dry-run', '', 'Preview only', ''],
        ['success', 'skipped', 'true', 'false', 'true', 'dry-run', '', 'Preview only', ''],
        ['skipped', 'skipped', 'false', 'true', 'false', '', '', 'Version preparation is disabled', ''],
        ['skipped', 'skipped', 'false', 'false', 'false', '', '', 'Publication is also disabled', ''],
        ['skipped', 'success', 'false', 'true', 'false', '', 'published', 'Publication remains enabled', ''],
        ['skipped', 'skipped', 'false', 'false', 'true', '', '', 'Preview only', ''],
    ] as $index => [$preparation, $publication, $prepareEnabled, $enabled, $dryRun, $versionStatus, $publicationState, $expectedText, $annotation]) {
        $summaryFile = $summaryDirectory . '/summary-' . $index;
        $process = new Process(['bash', '-c', $summaryStep['run']], $summaryDirectory, [
            'GITHUB_STEP_SUMMARY' => $summaryFile, 'GITHUB_TOKEN' => false, 'GH_TOKEN' => false, 'BASH_ENV' => false,
            'FF_PREPARATION' => $preparation, 'FF_PUBLICATION' => $publication,
            'FF_PREPARATION_ENABLED' => $prepareEnabled,
            'FF_VERSION_STATUS' => $versionStatus, 'FF_PUBLICATION_STATE' => $publicationState,
            'FF_PUBLICATION_ENABLED' => $enabled, 'FF_DRY_RUN' => $dryRun,
            'FF_PULL_REQUEST' => 'false' === $prepareEnabled ? '' : '7',
            'FF_VERSION' => 'false' === $prepareEnabled ? '' : '1.7.2',
            'FF_TAG' => 'v1.7.2', 'FF_SHA' => str_repeat('a', 40),
        ]);
        $process->setTimeout(10);
        $process->mustRun();
        $summary = file_get_contents($summaryFile);
        verifyWorkflow(
            str_contains($summary, $expectedText),
            'The visible summary lost its explicit lifecycle explanation.',
        );
        verifyWorkflow(
            str_contains($summary, '| Prepare version PR | ' . $preparation),
            'Preparation and publication must be reported separately.',
        );
        verifyWorkflow(
            '' === $annotation || str_contains($process->getOutput(), $annotation),
            'Explicitly disabled or failed publication needs a visible annotation.',
        );
        verifyWorkflow(
            'true' !== $dryRun || ! str_contains($process->getOutput(), '::warning::'),
            'Preview mode must not claim publication was missed.',
        );
        verifyWorkflow(
            'false' !== $prepareEnabled || (! str_contains($summary, 'Preparation creates a reviewable PR')
                && ! str_contains($summary, 'Merging a version PR updates')
                && ! str_contains($summary, 'Reported version PR:')
                && ! str_contains($process->getOutput(), '::warning::')),
            'Disabled preparation must not imply a version PR was created or warn about its missing publication.',
        );
        $assertions += 5;
    }
    foreach ([['FF_PREPARATION' => 'unrecognized'], ['FF_PUBLICATION_ENABLED' => 'unrecognized'],
        ['FF_PREPARATION_ENABLED' => 'unrecognized']] as $index => $override) {
        $invalidSummary = $summaryDirectory . '/invalid-' . $index;
        $process = new Process(['bash', '-c', $summaryStep['run']], $summaryDirectory, [
            'GITHUB_STEP_SUMMARY' => $invalidSummary, 'GITHUB_TOKEN' => false, 'GH_TOKEN' => false, 'BASH_ENV' => false,
            'FF_PREPARATION' => 'success', 'FF_PUBLICATION' => 'skipped', 'FF_PUBLICATION_ENABLED' => 'true',
            'FF_PREPARATION_ENABLED' => 'true',
            'FF_DRY_RUN' => 'false', 'FF_VERSION_STATUS' => '', 'FF_PUBLICATION_STATE' => '',
            'FF_PULL_REQUEST' => '', 'FF_VERSION' => '', 'FF_TAG' => '', 'FF_SHA' => '', ...$override,
        ]);
        $process->setTimeout(10);
        verifyWorkflow(
            1 === $process->run() && ! is_file($invalidSummary),
            'Invalid context must not render an invented lifecycle outcome.',
        );
        ++$assertions;
    }
} finally {
    $filesystem->remove($summaryDirectory);
}

$impact = Yaml::parseFile($root . '/.github/workflows/repository-impact.yml');
$impactGuard = workflowStep($impact['jobs']['impact'], 'Select Validation From Immutable PR Changes');
verifyWorkflow(
    ['contents' => 'read'] === $impact['permissions']
        && '${{ github.event.pull_request.base.sha || github.sha }}' === $impactGuard['env']['FF_CLASSIFIER_SHA']
        && str_contains($impactGuard['run'], 'git --no-replace-objects cat-file blob')
        && 0 === workflowStep($impact['jobs']['impact'], 'Check Out The Comparison History')['with']['fetch-depth']
        && false === workflowStep(
            $impact['jobs']['impact'],
            'Check Out The Comparison History',
        )['with']['persist-credentials'],
    'Validation scope must use complete read-only history and retain no checkout credential.',
);
foreach ([$repositoryCi, $repositoryDocumentation] as $workflow) {
    verifyWorkflow(
        './.github/workflows/repository-impact.yml' === $workflow['jobs']['impact']['uses']
            && ! isset($workflow['on']['pull_request']['paths'])
            && ! isset($workflow['on']['pull_request']['paths-ignore']),
        'Required workflow contexts must remain present on editorial and release PRs.',
    );
}
foreach (['packaging', 'component-compatibility', 'tests'] as $jobName) {
    $job = $repositoryCi['jobs'][$jobName];
    $expectedNeeds = 'packaging' === $jobName ? ['impact', 'candidate'] : 'impact';
    verifyWorkflow(
        $expectedNeeds === $job['needs'] && '${{ always() && !cancelled() }}' === $job['if']
            && str_contains($job['steps'][0]['run'], 'exit 1')
            && '${{ needs.impact.result }}' === $job['steps'][0]['env']['FF_RESULT'],
        'A failed or missing impact decision must fail each required matrix context.',
    );
    foreach (array_slice($job['steps'], 2) as $step) {
        verifyWorkflow(
            str_contains($step['if'], "needs.impact.outputs.runtime == 'true'"),
            'Every expensive matrix step must require the runtime scope: ' . $step['name'],
        );
        ++$assertions;
    }
}
foreach ([['success', 'true', 0], ['success', 'false', 0], ['failure', 'false', 1],
    ['skipped', 'false', 1], ['success', '', 1], ['success', 'anything', 1]] as [$result, $runtime, $expected]) {
    $decision = new Process(['bash', '-c', $repositoryCi['jobs']['tests']['steps'][0]['run']], $root, [
        'FF_RESULT' => $result, 'FF_RUNTIME' => $runtime, 'BASH_ENV' => false,
        'GITHUB_TOKEN' => false, 'GH_TOKEN' => false,
    ]);
    $decision->setTimeout(10);
    verifyWorkflow($expected === $decision->run(), 'The actual required-check gate must reject incomplete scope.');
    ++$assertions;
}
verifyWorkflow(
    str_contains($repositoryCi['jobs']['coverage-report']['if'], "needs.impact.outputs.runtime == 'true'")
        && str_contains(
            workflowStep($repositoryCi['jobs']['tests'], 'Run The Package Quality And Unit Coverage Gates')['if'],
            "matrix.os == 'ubuntu-latest'",
        )
        && str_contains(
            workflowStep($repositoryCi['jobs']['tests'], 'Test Unit Contracts On This Platform')['if'],
            "matrix.os != 'ubuntu-latest'",
        ),
    'One Linux job owns quality and 100% coverage; every other platform still executes unit contracts.',
);
$documentationJob = $repositoryDocumentation['jobs']['documentation'];
verifyWorkflow(
    'impact' === $documentationJob['needs']
        && '${{ always() && !cancelled() }}' === $documentationJob['if']
        && str_contains($documentationJob['steps'][0]['run'], 'exit 1'),
    'Documentation must also reject failed or incomplete scope decisions.',
);
foreach (array_slice($documentationJob['steps'], 2) as $step) {
    verifyWorkflow(
        "needs.impact.outputs.documentation == 'true'" === $step['if'],
        'Every documentation build step must require changed documentation inputs.',
    );
    ++$assertions;
}
$impactFixtures = new Process(['node', '--test', $root . '/tests/Workflow/ci-impact.test.mjs'], $root, [
    'GITHUB_TOKEN' => false, 'GH_TOKEN' => false, 'GH_HOST' => false,
    'FF_IMPACT_GUARD' => $impactGuard['run'],
]);
$impactFixtures->setTimeout(30);
$impactFixtures->mustRun();
echo $impactFixtures->getOutput();
$assertions += 9;

$dispatchFixtures = new Process([
    'node', '--test',
    $root . '/tests/Workflow/dependabot-dispatch.test.cjs',
    $root . '/tests/Workflow/pr-checkout.test.cjs',
], $root);
$dispatchFixtures->setTimeout(30);
$dispatchFixtures->mustRun();
echo $dispatchFixtures->getOutput();
$assertions += 9;

echo json_encode(['status' => 'passed', 'workflow_cases' => $assertions, 'network_requests' => 0,
    'publication' => false, 'consumer_installation' => false], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
