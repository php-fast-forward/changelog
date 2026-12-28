<?php

declare(strict_types=1);

namespace FastForward\Changelog\Tests\Workflow;

use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Yaml\Yaml;

#[CoversNothing]
final class FeedbackWorkflowTest extends WorkflowGuardTestCase
{
    /** Checks required and unknown inputs against each called action. */
    public function testActionsReceiveDeclaredInputs(): void
    {
        $root = dirname(__DIR__, 2);
        $feedback = self::workflow('changelog-pr-status');

        foreach ($feedback['jobs']['status']['steps'] as $step) {
            if (! str_starts_with($step['uses'] ?? '', './.changelog-runtime/.github/actions/')) {
                continue;
            }
            $action = Yaml::parseFile($root . str_replace('./.changelog-runtime', '', $step['uses']) . '/action.yml');
            $provided = $step['with'] ?? [];
            $unknown = array_diff(array_keys($provided), array_keys($action['inputs']));
            self::assertTrue([] === $unknown, 'Feedback uses an unknown action input.');
            foreach ($action['inputs'] as $key => $input) {
                self::assertTrue(
                    ! ($input['required'] ?? false) || array_key_exists((string) $key, $provided),
                    'Feedback omits a required action input.',
                );
            }
        }
    }

    /** Checks fallback comments, recovery and the final contribution gate. */
    public function testCommentsPreserveValidationFailures(): void
    {
        $feedback = self::workflow('changelog-pr-status');

        $comment = $feedback['jobs']['comment'];
        $sticky = self::step($comment, 'Create Or Update One Changelog Comment');
        $preserveFailure = self::step($feedback['jobs']['status'], 'Preserve The Contribution Gate Failure');
        self::assertTrue(
            str_contains($comment['if'], '!cancelled()'),
            'Failed validation must not suppress the feedback job.',
        );
        self::assertTrue(
            isset($sticky['with']['only_update']),
            'Recovery in on-failure mode must update an existing failed comment.',
        );
        self::assertTrue(
            str_contains($sticky['with']['message'], 'Validation could not complete'),
            'Operational failures need controlled fallback feedback.',
        );
        self::assertTrue(
            'exit 1' === $preserveFailure['run'],
            'Feedback rendering must retain the failing contribution gate.',
        );
    }

    /** Evaluates the comment and failure guards across operation outcomes. */
    public function testCommentModeRespectsCancellationAndObsoleteResults(): void
    {
        $feedback = self::workflow('changelog-pr-status');
        $comment = $feedback['jobs']['comment'];
        $preserveFailure = self::step($feedback['jobs']['status'], 'Preserve The Contribution Gate Failure');
        $directory = $this->workspace();

        foreach (['valid', 'invalid', 'obsolete', ''] as $status) {
            foreach (['always', 'on-failure', 'never'] as $mode) {
                foreach ([false, true] as $cancelled) {
                    $evaluated = self::script(self::CONDITION, $directory, [
                        'FF_FEEDBACK_CONTEXT' => json_encode([
                            'cancelled' => $cancelled, 'inputs' => ['comment-mode' => $mode],
                            'needs' => ['status' => ['outputs' => ['status' => $status]]],
                        ], JSON_THROW_ON_ERROR),
                        'FF_FEEDBACK_CONDITION' => $comment['if'],
                    ], [], 0);
                    self::assertSame(
                        ['eligible' => ! $cancelled && 'obsolete' !== $status && 'never' !== $mode], $evaluated['outputs'],
                        'Obsolete feedback must never enter the comment job; real failures retain their configured feedback.',
                    );
                }
            }
        }
        foreach (['success', 'failure', 'skipped', 'cancelled'] as $outcome) {
            $evaluated = self::script(self::CONDITION, $directory, [
                'FF_FEEDBACK_CONTEXT' => json_encode([
                    'steps' => ['operation' => ['outcome' => $outcome]]],
                    JSON_THROW_ON_ERROR,
                ),
                'FF_FEEDBACK_CONDITION' => $preserveFailure['if'],
            ], [], 0);
            self::assertSame(
                ['eligible' => 'success' !== $outcome], $evaluated['outputs'],
                'An explicit obsolete result exits successfully; all unsuccessful operation outcomes retain the failure gate.',
            );
        }
    }

    /** Runs the status and comment guards against valid, obsolete and malformed snapshots. */
    public function testOnlyCurrentSnapshotsAllowFeedback(): void
    {
        $feedback = self::workflow('changelog-pr-status');
        $comment = $feedback['jobs']['comment'];
        $preserveFailure = self::step($feedback['jobs']['status'], 'Preserve The Contribution Gate Failure');
        $directory = $this->workspace();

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
            $result = self::script($guard, $directory, [...$environment, ...$overrides], $pr, $expected);
            self::assertTrue(
                0 !== $expected || ['base' => $base] === $result['outputs'],
                'Resolved base output must be an exact immutable SHA.',
            );
            self::assertTrue(
                count($result['requests']) === ('' === ($overrides['FF_BASE'] ?? $base) ? 1 : 0),
                'Explicit bases and rejected identities must not query the API.',
            );
        }
        self::script($guard, $directory, [...$environment, 'FF_BASE' => ''],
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
            $result = self::script($guard, $directory, $managed, array_replace_recursive($snapshot, $changes), 0);
            self::assertTrue(
                ['base' => $base, ...([] === $changes ? ['version-head' => 'true'] : [])] === $result['outputs'],
                'Generated feedback requires the open same-repository Bot PR at the exact selected head and branches.',
            );
        }
        self::assertTrue(! is_file($directory . '/unexpected'), 'PR metadata must never become executable shell text.');
        $guard = $comment['steps'][0]['with']['script'];
        foreach ([
            [$pr, $base, true], [$pr, '', true],
            [[...$pr, 'state' => 'closed'], $base, false],
            [[...$pr, 'head' => ['sha' => str_repeat('d', 40)]], $base, false],
            [[...$pr, 'base' => ['sha' => str_repeat('d', 40), 'ref' => 'main']], $base, false],
            [[...$pr, 'base' => ['sha' => $base, 'ref' => 'other']], $base, false],
        ] as [$snapshot, $expectedBase, $current]) {
            $result = self::script($guard, $directory, [...$environment, 'FF_BASE' => $expectedBase], $snapshot, 0);
            self::assertTrue(
                ($current ? ['current' => 'true'] : []) === $result['outputs'],
                'Moved or closed PR feedback must not overwrite a newer comment.',
            );
        }
        foreach ([['FF_PR' => '7; touch unexpected'], ['FF_PR' => '9007199254740993'],
            ['FF_HEAD' => 'moving-branch'], ['FF_BASE' => 'main'], ['FF_FIXTURE_API_FAILURE' => '1']] as $overrides) {
            self::script($guard, $directory, [...$environment, ...$overrides], $pr, 1);
        }
        foreach ([$feedback['jobs']['status']['steps'][0], $comment['steps'][0]] as $step) {
            self::assertTrue(
                'actions/github-script@v9.0.0' === $step['uses']
                    && '${{ secrets.token || github.token }}' === $step['with']['github-token']
                    && ! str_contains($step['with']['script'], '${{'),
                'SDK guards must use the verified action version and inert environment input.',
            );
        }
        self::guard($preserveFailure['run'], $directory, [], 1);
    }
}
