<?php

declare(strict_types=1);

namespace FastForward\Changelog\Tests\Workflow;

use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
final class AuthenticationWorkflowTest extends WorkflowGuardTestCase
{
    private const array AUTH_ENVIRONMENT = [
        'FF_AUTH_CLIENT_ID' => '', 'FF_AUTH_PRIVATE_KEY' => '', 'FF_AUTH_TOKEN' => '',
        'FF_AUTH_REPOSITORY' => 'fixture/consumer', 'FF_AUTH_OPERATION' => 'version',
        'FF_AUTH_READ_ALERTS' => 'false',
        'FF_AUTH_BRANCH' => 'main', 'FF_AUTH_EVENT' => 'push', 'FF_AUTH_REF' => 'refs/heads/main',
        'FF_AUTH_DEFAULT_BRANCH' => 'main', 'FF_AUTH_CALLER_REPOSITORY' => 'fixture/consumer',
        'FF_AUTH_ACTION' => 'opened', 'FF_AUTH_AUTHOR' => 'dependabot[bot]',
        'FF_AUTH_HEAD_REPOSITORY' => 'fixture/consumer', 'FF_AUTH_MERGED' => 'true',
    ];

    private const array APP_CREDENTIALS = ['FF_AUTH_CLIENT_ID' => 'Iv23.fixture', 'FF_AUTH_PRIVATE_KEY' => 'synthetic-private-key'];

    /** Checks repository selection, revocation and fallback token wiring. */
    public function testAppTokensAreScopedAndRevoked(): void
    {
        $auth = self::action('github-auth');
        $mint = $auth['runs']['steps'][1];
        self::assertTrue(
            'actions/create-github-app-token@v3.3.0' === $mint['uses']
                && "steps.scope.outputs.app == 'true'" === $mint['if']
                && 'false' === $mint['with']['skip-token-revoke']
                && '${{ steps.scope.outputs.owner }}' === $mint['with']['owner']
                && '${{ steps.scope.outputs.repository }}' === $mint['with']['repositories'],
            'App tokens must use the verified release, one explicit repository and automatic revocation.',
        );
        self::assertTrue(
            ['token'] === array_keys($auth['outputs'])
                && '${{ steps.app.outputs.token || inputs.token || inputs.fallback-token }}' === $auth['outputs']['token']['value'],
            'Authentication must preserve raw-token and built-in fallback without persisting credentials.',
        );
    }

    /** Checks authentication ordering and that job outputs never expose credentials. */
    public function testOnlyTrustedJobsReceiveAppCredentials(): void
    {
        $feedback = self::workflow('changelog-pr-status');
        $lifecycle = self::workflow('changelog');
        $comment = $feedback['jobs']['comment'];
        $sticky = self::step($comment, 'Create Or Update One Changelog Comment');
        $check = self::workflow('changelog-check');

        self::assertTrue(
            ! isset($check['on']['workflow_call']['inputs']['app-client-id'])
                && ! isset($check['on']['workflow_call']['secrets']['app-private-key'])
                && ! isset($lifecycle['jobs']['check']['with']['app-client-id'])
                && ! isset($lifecycle['jobs']['check']['secrets']),
            'Untrusted PR-head checks must never receive App credentials.',
        );
        foreach (['changelog', 'changelog-dependabot', 'changelog-history', 'changelog-pr-status',
            'changelog-publish', 'changelog-version'] as $entrypoint) {
            $workflow = self::workflow($entrypoint);
            $contract = $workflow['on']['workflow_call'];
            self::assertTrue(
                'string' === $contract['inputs']['app-client-id']['type']
                    && '' === $contract['inputs']['app-client-id']['default']
                    && false === $contract['secrets']['app-private-key']['required'],
                $entrypoint . ': App authentication must remain optional.',
            );
            foreach ($workflow['jobs'] as $name => $job) {
                if ('changelog' === $entrypoint) {
                    if ('publish' === $name) {
                        self::assertTrue(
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
                        self::assertTrue(
                            '${{ inputs.app-client-id }}' === $job['with']['app-client-id']
                                && '${{ secrets.app-private-key }}' === $job['secrets']['app-private-key']
                                && '${{ secrets.token }}' === $job['secrets']['token'],
                            $name . ': forward only raw optional credentials; do not mix the fallback token with App mode.',
                        );
                    }
                } else {
                    $authentication = self::step($job, 'Authenticate Trusted GitHub Operations');
                    $runtime = self::step($job, 'Check Out The Called Workflow Runtime');
                    $authenticationPosition = array_search($authentication, $job['steps'], true);
                    $operation = 'changelog-pr-status' === $entrypoint ? $name : substr(
                        $entrypoint,
                        strlen('changelog-'),
                    );
                    self::assertTrue(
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
                            self::assertTrue(
                                '${{ steps.auth.outputs.token }}' === $step['with']['token']
                                    && false === $step['with']['persist-credentials']
                                    && $authenticationPosition < array_search($step, $job['steps'], true),
                                $entrypoint . ': consumer checkout must use the selected token without persisting it.',
                            );
                        }
                        if (($step['id'] ?? null) === 'operation') {
                            self::assertTrue(
                                '${{ steps.auth.outputs.token }}' === $step['with']['token']
                                    && $authenticationPosition < array_search($step, $job['steps'], true),
                                $entrypoint . ': remote operations must use this job\'s selected token.',
                            );
                        }
                    }
                }
                self::assertTrue(
                    ! str_contains(json_encode($job['outputs'] ?? []), 'auth.outputs.token')
                        && ! str_contains(
                            json_encode($workflow['on']['workflow_call']['outputs'] ?? []),
                            'private-key',
                        ),
                    $entrypoint . ': credentials must never cross a job/workflow output boundary.',
                );
            }
        }
        self::assertTrue(
            '${{ steps.auth.outputs.token }}' === $sticky['with']['GITHUB_TOKEN']
                && 'comment' === self::step($comment, 'Authenticate Trusted GitHub Operations')['with']['operation'],
            'Sticky feedback must mint/select its own job-local token.',
        );
    }

    /** Executes the token scope guard with valid and invalid credential combinations. */
    public function testScopeRejectsMixedCredentialsAndInvalidEvents(): void
    {
        $auth = self::action('github-auth');
        $directory = $this->workspace();

        foreach ([
            [[], 0, false], [['FF_AUTH_TOKEN' => 'synthetic-existing-token'], 0, false],
            [self::APP_CREDENTIALS, 0, true],
            [['FF_AUTH_CLIENT_ID' => 'Iv23.fixture'], 1, false],
            [['FF_AUTH_PRIVATE_KEY' => 'synthetic-private-key'], 1, false],
            [[...self::APP_CREDENTIALS, 'FF_AUTH_TOKEN' => 'synthetic-existing-token'], 1, false],
            [[...self::APP_CREDENTIALS, 'FF_AUTH_EVENT' => 'pull_request'], 1, false],
            [[...self::APP_CREDENTIALS, 'FF_AUTH_REF' => 'refs/heads/feature'], 1, false],
            [[...self::APP_CREDENTIALS, 'FF_AUTH_REPOSITORY' => "fixture/consumer\nowner=attacker"], 1, false],
            [[...self::APP_CREDENTIALS, 'FF_AUTH_REPOSITORY' => 'fixture/consumer,other'], 1, false],
            [[...self::APP_CREDENTIALS, 'FF_AUTH_OPERATION' => 'unknown'], 1, false],
            [[...self::APP_CREDENTIALS, 'FF_AUTH_READ_ALERTS' => 'true'], 1, false],
            [[...self::APP_CREDENTIALS, 'FF_AUTH_READ_ALERTS' => 'invalid'], 1, false],
            [[...self::APP_CREDENTIALS, 'FF_AUTH_OPERATION' => 'status', 'FF_AUTH_EVENT' => 'pull_request_target'], 0, true],
            [[...self::APP_CREDENTIALS, 'FF_AUTH_OPERATION' => 'comment', 'FF_AUTH_EVENT' => 'pull_request_target'], 0, true],
            [[...self::APP_CREDENTIALS, 'FF_AUTH_OPERATION' => 'comment', 'FF_AUTH_EVENT' => 'pull_request_target', 'FF_AUTH_ACTION' => 'closed'], 1, false],
            [[...self::APP_CREDENTIALS, 'FF_AUTH_OPERATION' => 'dependabot', 'FF_AUTH_EVENT' => 'pull_request_target'], 0, true],
            [[...self::APP_CREDENTIALS, 'FF_AUTH_OPERATION' => 'dependabot', 'FF_AUTH_EVENT' => 'pull_request_target', 'FF_AUTH_AUTHOR' => 'human'], 1, false],
            [[...self::APP_CREDENTIALS, 'FF_AUTH_OPERATION' => 'dependabot', 'FF_AUTH_EVENT' => 'pull_request_target', 'FF_AUTH_HEAD_REPOSITORY' => 'fork/consumer'], 1, false],
            [[...self::APP_CREDENTIALS, 'FF_AUTH_OPERATION' => 'dependabot', 'FF_AUTH_EVENT' => 'workflow_dispatch'], 0, true],
            [[...self::APP_CREDENTIALS, 'FF_AUTH_OPERATION' => 'renovate', 'FF_AUTH_EVENT' => 'pull_request_target', 'FF_AUTH_AUTHOR' => 'renovate[bot]'], 0, true],
            [[...self::APP_CREDENTIALS, 'FF_AUTH_OPERATION' => 'renovate', 'FF_AUTH_EVENT' => 'pull_request_target', 'FF_AUTH_AUTHOR' => 'human'], 1, false],
            [[...self::APP_CREDENTIALS, 'FF_AUTH_OPERATION' => 'renovate', 'FF_AUTH_EVENT' => 'pull_request_target', 'FF_AUTH_AUTHOR' => 'renovate[bot]', 'FF_AUTH_READ_ALERTS' => 'true'], 1, false],
            [[...self::APP_CREDENTIALS, 'FF_AUTH_OPERATION' => 'renovate', 'FF_AUTH_EVENT' => 'workflow_dispatch'], 1, false],
            [[...self::APP_CREDENTIALS, 'FF_AUTH_OPERATION' => 'dependabot', 'FF_AUTH_EVENT' => 'workflow_dispatch',
                'FF_AUTH_BRANCH' => 'feature', 'FF_AUTH_REF' => 'refs/heads/feature'], 1, false],
            [[...self::APP_CREDENTIALS, 'FF_AUTH_OPERATION' => 'dependabot', 'FF_AUTH_EVENT' => 'workflow_dispatch',
                'FF_AUTH_REPOSITORY' => 'other/repo'], 1, false],
            [[...self::APP_CREDENTIALS, 'FF_AUTH_OPERATION' => 'publish', 'FF_AUTH_EVENT' => 'pull_request_target', 'FF_AUTH_ACTION' => 'closed'], 0, true],
            [['FF_AUTH_CLIENT_ID' => 'Iv23.fixture', 'FF_AUTH_OPERATION' => 'publish',
                'FF_AUTH_EVENT' => 'pull_request_target', 'FF_AUTH_ACTION' => 'closed'], 1, false],
            [[...self::APP_CREDENTIALS, 'FF_AUTH_OPERATION' => 'publish', 'FF_AUTH_EVENT' => 'pull_request_target', 'FF_AUTH_ACTION' => 'closed', 'FF_AUTH_MERGED' => 'false'], 1, false],
            [[...self::APP_CREDENTIALS, 'FF_AUTH_OPERATION' => 'publish', 'FF_AUTH_EVENT' => 'pull_request_target'], 1, false],
            [[...self::APP_CREDENTIALS, 'FF_AUTH_OPERATION' => 'history', 'FF_AUTH_EVENT' => 'workflow_dispatch'], 0, true],
        ] as [$overrides, $expected, $appEnabled]) {
            $output = self::guard($auth['runs']['steps'][0]['run'], $directory, [
                ...self::AUTH_ENVIRONMENT, ...$overrides,
            ], $expected);
            self::assertTrue(
                0 === $expected ? str_contains(
                    $output,
                    'app=' . ($appEnabled ? 'true' : 'false') . "\n",
                ) : '' === $output,
                'Rejected credentials/events must produce no scope capable of authorizing a token.',
            );
            self::assertTrue(! str_contains($output, 'synthetic-'), 'Scope outputs must contain no credential bytes.');
        }
    }

    /** Checks that each operation requests its exact grants and only explicit alert lookups add read access. */
    public function testPermissionsMatchEachOperation(): void
    {
        $lifecycle = self::workflow('changelog');
        $auth = self::action('github-auth');
        $mint = $auth['runs']['steps'][1];
        $directory = $this->workspace();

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
                $output = self::guard($auth['runs']['steps'][0]['run'], $directory, [
                    ...self::AUTH_ENVIRONMENT, ...($appEnabled ? self::APP_CREDENTIALS : []),
                    'FF_AUTH_OPERATION' => $operation, 'FF_AUTH_EVENT' => $event,
                    'FF_AUTH_ACTION' => 'publish' === $operation ? 'closed' : 'opened',
                ], 0);
                self::assertTrue(
                    str_contains($output, 'app=' . ($appEnabled ? 'true' : 'false') . "\n"),
                    'Permission cases must exercise both fallback and enabled App authentication.',
                );
                $permissionNames = ['contents', 'pull-requests', 'issues', 'statuses'];
                foreach (array_combine($permissionNames, $permissions) as $permission => $level) {
                    self::assertTrue(
                        str_contains($output, $permission . '=' . $level . "\n"),
                        'App permissions must match the exact operation.',
                    );
                    self::assertTrue(
                        '${{ steps.scope.outputs.' . $permission . ' }}' === $mint['with']['permission-' . $permission],
                        'Permission scope must reach the official token action.',
                    );
                }
                self::assertTrue(
                    str_contains($output, "owner=fixture\nrepository=consumer\n"),
                    'Tokens must target only the selected repository.',
                );
                self::assertTrue(
                    str_contains($output, "vulnerability-alerts=\n"),
                    'Default operations must not request access to Dependabot alerts.',
                );
            }
        }
        foreach (['false' => '', 'true' => 'read'] as $requested => $permission) {
            $output = self::guard($auth['runs']['steps'][0]['run'], $directory, [
                ...self::AUTH_ENVIRONMENT, ...self::APP_CREDENTIALS,
                'FF_AUTH_OPERATION' => 'dependabot', 'FF_AUTH_EVENT' => 'pull_request_target',
                'FF_AUTH_READ_ALERTS' => $requested,
            ], 0);
            self::assertTrue(
                str_contains($output, 'vulnerability-alerts=' . $permission . "\n")
                    && '${{ steps.scope.outputs.vulnerability-alerts }}' === $mint['with']['permission-vulnerability-alerts'],
                'Only explicitly requested Dependabot alert evidence may add read permission.',
            );
        }
        $dependabotWorkflow = self::workflow('changelog-dependabot');
        $dependabotAuth = self::step(
            $dependabotWorkflow['jobs']['changelog'],
            'Authenticate Trusted GitHub Operations',
        );
        self::assertTrue(
            '[]' === $dependabotWorkflow['on']['workflow_call']['inputs']['security-alert-numbers']['default']
                && '${{ github.event.pull_request.user.login != \'renovate[bot]\' && inputs.security-alert-numbers != \'\' && inputs.security-alert-numbers != \'[]\' }}'
                    === $dependabotAuth['with']['read-dependabot-alerts']
                && ! isset($lifecycle['jobs']['dependabot']['with']['security-alert-numbers']),
            'The facade must retain no alert grant; the individual workflow opts in only for explicit alert metadata.',
        );
    }

    /** Checks that only the selected application identity passes the actor guard. */
    public function testBotIdentityRemainsLiteral(): void
    {
        $auth = self::action('github-auth');
        $directory = $this->workspace();

        foreach ([['fixture-app[bot]', 'fixture-app', 0], ['github-actions[bot]', 'fixture-app', 1],
            ['fixture-app[bot]', '', 1], [
                '$(touch unexpected)[bot]',
                'fixture-app',
                1,
            ]] as [$actor, $slug, $expected]) {
            self::guard($auth['runs']['steps'][2]['run'], $directory, [
                'FF_AUTH_ACTOR' => $actor, 'FF_AUTH_APP_SLUG' => $slug,
            ], $expected);
        }
        self::assertTrue(! is_file($directory . '/unexpected'), 'Bot login must remain literal data.');
    }
}
