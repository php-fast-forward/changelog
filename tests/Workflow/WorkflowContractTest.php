<?php

declare(strict_types=1);

namespace FastForward\Changelog\Tests\Workflow;

use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Yaml\Yaml;

#[CoversNothing]
final class WorkflowContractTest extends WorkflowTestCase
{
    /** Checks that fork data is never executed and unsafe checkout stays local to the validation step. */
    public function testForkCheckoutsStayReadOnly(): void
    {
        $root = dirname(__DIR__, 2);
        $feedback = self::workflow('changelog-pr-status');

        $consumerData = self::step($feedback['jobs']['status'], 'Check Out Consumer Data Without Executing It');
        self::assertTrue(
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
        foreach ($feedback['jobs']['status']['steps'] as $step) {
            if (isset($step['uses'])) {
                self::assertTrue(
                    in_array($step['uses'], [
                        'actions/github-script@v9.0.0', 'actions/checkout@v7.0.1',
                        '$/.github/actions/github-auth', '$/.github/actions/checkout-scope',
                        '$/.github/actions/pr-comparison', '$/.github/actions/pr-status',
                    ], true),
                    'Fork data must never introduce a consumer action or an unreviewed executable dependency.',
                );
            }
            if (isset($step['run']) || isset($step['with']['script'])) {
                self::assertTrue(
                    in_array($step['name'], [
                        'Resolve Trusted Context And Immutable Comparison', 'Select Consumer Checkout',
                        'Prepare Offline PR Comparison', 'Preserve The Contribution Gate Failure',
                    ], true),
                    'Only the snapshot guard, trusted checkout helpers and gate-result step may execute inline code in the fork-data job.',
                );
            }
        }
        foreach (glob($root . '/.github/workflows/*.yml') as $path) {
            foreach (Yaml::parseFile($path)['jobs'] as $jobName => $job) {
                foreach ($job['steps'] ?? [] as $step) {
                    if ($step['with']['allow-unsafe-pr-checkout'] ?? false) {
                        self::assertTrue(
                            'changelog-pr-status.yml' === basename($path)
                                && 'status' === $jobName && $consumerData === $step,
                            'The fork-checkout opt-in must never spread beyond the trusted data-validation step.',
                        );
                    }
                }
            }
        }
    }

    /** Follows the pull request reference policy from public inputs through the action arguments. */
    public function testResolutionPolicyReachesEveryConsumer(): void
    {
        $lifecycle = self::workflow('changelog');

        foreach ([
            'changelog',
            'changelog-check',
            'changelog-pr-status',
            'changelog-version',
            'changelog-publish',
        ] as $workflowName) {
            $workflow = self::workflow($workflowName);
            $referenceInput = $workflow['on']['workflow_call']['inputs']['resolve-pull-requests'];
            self::assertTrue(
                'boolean' === $referenceInput['type'] && true === $referenceInput['default'],
                $workflowName . ' must expose the enabled reference policy as a boolean.',
            );
        }

        foreach (['check', 'feedback', 'version', 'validate-version', 'publish'] as $jobName) {
            self::assertTrue(
                '${{ inputs.resolve-pull-requests }}' === $lifecycle['jobs'][$jobName]['with']['resolve-pull-requests'],
                $jobName . ' must receive the same release-evidence reference policy.',
            );
        }

        $statusAction = self::action('pr-status');
        self::assertTrue(
            true === $statusAction['inputs']['head-sha']['required']
                && ! array_key_exists('value', $statusAction['inputs']['head-sha'])
                && '${{ inputs.head-sha }}' === $statusAction['runs']['steps'][1]['env']['FF_INPUT_HEAD_SHA']
                && '${{ steps.run.outputs.head-sha }}' === $statusAction['outputs']['head-sha']['value'],
            'PR status must accept the exact head as an input and expose step expressions only as outputs.',
        );

        foreach (['check', 'pr-status', 'version', 'publish'] as $actionName) {
            $action = self::action($actionName);
            self::assertTrue(
                'true' === $action['inputs']['resolve-pull-requests']['default']
                    && '${{ inputs.resolve-pull-requests }}' === $action['runs']['steps'][1]['env']['FF_INPUT_RESOLVE_PULL_REQUESTS']
                    && str_contains(
                        $action['runs']['steps'][1]['run'],
                        '"--resolve-pull-requests=$FF_INPUT_RESOLVE_PULL_REQUESTS"',
                    ),
                $actionName . ' must pass its reference policy directly to the CLI.',
            );
        }
    }

    /** Checks caller runner selection and the hosted runner exception for manual recovery. */
    public function testCallerControlsTheRunner(): void
    {
        foreach (['changelog', 'changelog-check', 'changelog-dependabot', 'changelog-history',
            'changelog-pr-status', 'changelog-publish', 'changelog-version'] as $entrypoint) {
            $workflow = self::workflow($entrypoint);
            $runner = $workflow['on']['workflow_call']['inputs']['runs-on'] ?? [];
            self::assertTrue(
                'string' === ($runner['type'] ?? null) && '["ubuntu-latest"]' === ($runner['default'] ?? null),
                $entrypoint . ': caller-selectable runner with hosted default is required.',
            );
            foreach ($workflow['jobs'] as $job) {
                $jobRunner = 'changelog-dependabot' === $entrypoint
                    ? '${{ fromJSON(github.event_name == \'workflow_dispatch\' && \'["ubuntu-latest"]\' || inputs.runs-on) }}'
                    : '${{ fromJSON(inputs.runs-on) }}';
                self::assertTrue(
                    isset($job['uses'])
                        ? '${{ inputs.runs-on }}' === ($job['with']['runs-on'] ?? null)
                        : $jobRunner === ($job['runs-on'] ?? null),
                    $entrypoint . ': runner routing must match the public contract.',
                );
            }
        }
    }

    /** Checks that each local caller supplies the required inputs and permissions at its own revision. */
    public function testNestedCallsMatchInputsAndPermissions(): void
    {
        $root = dirname(__DIR__, 2);
        $feedback = self::workflow('changelog-pr-status');
        $lifecycle = self::workflow('changelog');
        $repository = self::workflow('repository-changelog');

        foreach ([$feedback, $lifecycle, $repository] as $workflow) {
            foreach ($workflow['jobs'] as $name => $job) {
                if (! isset($job['uses'])) {
                    continue;
                }
                self::assertTrue(
                    str_starts_with($job['uses'], './.github/workflows/'),
                    'Nested runtime must resolve at the called revision.',
                );
                $called = Yaml::parseFile($root . '/' . substr($job['uses'], 2));
                $contract = $called['on']['workflow_call'];
                $provided = $job['with'] ?? [];
                $unknown = array_diff(array_keys($provided), array_keys($contract['inputs'] ?? []));
                self::assertTrue([] === $unknown, $name . ': unknown inputs.');
                foreach ($contract['inputs'] ?? [] as $key => $input) {
                    self::assertTrue(
                        ! ($input['required'] ?? false) || array_key_exists((string) $key, $provided),
                        $name . ': missing ' . $key,
                    );
                }
                foreach ($called['jobs'] as $child) {
                    foreach ($child['permissions'] ?? [] as $permission => $level) {
                        $ranks = ['none' => 0, 'read' => 1, 'write' => 2];
                        self::assertTrue(
                            $ranks[$job['permissions'][$permission] ?? 'none'] >= $ranks[$level],
                            $name . ': withheld permission ' . $permission,
                        );
                    }
                }
            }
        }
    }

    /** Prevents retired callers from running alongside the public and repository workflows. */
    public function testOnlyCurrentWorkflowsArePresent(): void
    {
        $root = dirname(__DIR__, 2);

        foreach ([
            'check-changelog',
            'dependabot-changelog',
            'release-changelog',
            'publish-changelog',
            'tests',
            'docker-cli',
        ] as $retired) {
            self::assertTrue(
                ! is_file($root . '/.github/workflows/' . $retired . '.yml'),
                'Previous internal workflows must not compete with the single repository caller: ' . $retired,
            );
        }
        self::assertCount(14, preg_grep('/\.ya?ml\z/', scandir($root . '/.github/workflows')));
        self::assertCount(7, glob($root . '/.github/workflows/changelog*.yml'));
        self::assertCount(7, glob($root . '/.github/workflows/repository-*.yml'));
        self::assertSame(['workflow_dispatch'], array_keys(self::workflow('repository-app-check')['on']));
    }

    /** Checks that the facade reports the version, tag and commit from publication. */
    public function testPublicationIdentityComesFromThePublisher(): void
    {
        $lifecycle = self::workflow('changelog');

        foreach (['version', 'tag', 'sha'] as $output) {
            self::assertTrue(
                '${{ jobs.publish.outputs.' . $output . ' }}' === $lifecycle['on']['workflow_call']['outputs']['published-' . $output]['value'],
                'Published identity must originate in publication rather than version preparation.',
            );
        }
    }

    /** Checks the publication and feedback defaults and follows the version title through each layer. */
    public function testLifecycleDefaultsReachTheCli(): void
    {
        $lifecycle = self::workflow('changelog');

        self::assertTrue(
            true === $lifecycle['on']['workflow_call']['inputs']['publish']['default'],
            'The normal lifecycle must publish approved merges unless the consumer explicitly disables publication.',
        );
        self::assertTrue(
            'always' === $lifecycle['on']['workflow_call']['inputs']['comment-mode']['default'],
            'Feedback must default to one updated comment.',
        );
        $versionWorkflow = self::workflow('changelog-version');
        $versionAction = self::action('version');
        self::assertTrue(
            'chore(release): {repository} v{current_version} → v{next_version}' === $lifecycle['on']['workflow_call']['inputs']['version-pr-title']['default']
                && '${{ inputs.version-pr-title }}' === $lifecycle['jobs']['version']['with']['title']
                && 'chore(release): {repository} v{current_version} → v{next_version}' === $versionWorkflow['on']['workflow_call']['inputs']['title']['default']
                && '${{ inputs.title }}' === self::step(
                    $versionWorkflow['jobs']['changelog'],
                    'Run The Shared Version Action',
                )['with']['title']
                && '${{ inputs.title }}' === $versionAction['runs']['steps'][1]['env']['FF_INPUT_TITLE']
                && str_contains($versionAction['runs']['steps'][1]['run'], '"--title=$FF_INPUT_TITLE"'),
            'The facade must forward the optional title through the existing workflow, action and CLI without changing defaults.',
        );
    }
}
