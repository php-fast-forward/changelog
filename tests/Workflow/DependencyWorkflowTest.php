<?php

declare(strict_types=1);

namespace FastForward\Changelog\Tests\Workflow;

use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Yaml\Yaml;

#[CoversNothing]
final class DependencyWorkflowTest extends WorkflowGuardTestCase
{
    /** Checks trusted action references and the exact revision handed off to feedback. */
    public function testFeedbackUsesTheNewFragmentHead(): void
    {
        $lifecycle = self::workflow('changelog');
        $repository = self::workflow('repository-changelog');
        $repositoryLifecycle = $repository['jobs']['changelog'];

        $dependabot = self::workflow('changelog-dependabot');
        $fragment = $dependabot['jobs']['changelog'];
        $runtime = self::step($fragment, 'Check Out The Called Workflow Runtime');
        $operation = self::step($fragment, 'Run The Shared Dependency Action');
        $lifecycleFeedback = $lifecycle['jobs']['feedback'];
        self::assertTrue(
            '${{ fromJSON(toJSON(job)).workflow_sha }}' === $runtime['with']['ref']
                && '${{ fromJSON(toJSON(job)).workflow_repository }}' === $runtime['with']['repository']
                && false === $runtime['with']['persist-credentials'],
            'Privileged Dependabot runtime must use the trusted workflow commit, never a stale PR base snapshot.',
        );
        self::assertTrue(
            '${{ steps.operation.outputs.head-sha }}' === $fragment['outputs']['head-sha']
                && 'operation' === $operation['id']
                && './.changelog-runtime/.github/actions/dependabot' === $operation['uses'],
            'Dependabot must forward the fragment action head for same-run feedback.',
        );
        self::assertTrue(
            'dependabot' === $lifecycleFeedback['needs'] && str_contains($lifecycleFeedback['if'], '!cancelled()'),
            'Feedback must follow fragment creation and preserve failures instead of suppressing diagnostics.',
        );
        self::assertTrue(
            '${{ needs.dependabot.outputs.head-sha || github.event.pull_request.head.sha }}'
                === $lifecycleFeedback['with']['head-sha']
                && '${{ github.event.pull_request.number }}' === $lifecycleFeedback['with']['pull-request'],
            'Feedback must validate the new fragment head or the unchanged immutable event head.',
        );
        self::assertTrue(
            '${{ needs.dependabot.result != \'success\' && github.event.pull_request.base.sha || \'\' }}'
                === $lifecycleFeedback['with']['base-sha'],
            'Successful Dependabot authoring must resolve the live API base; other feedback retains the event base.',
        );
        self::assertTrue(
            'always' === $repositoryLifecycle['with']['comment-mode']
                && '${{ secrets.CHANGELOG_TOKEN || github.token }}' === $repositoryLifecycle['secrets']['token'],
            'Repository feedback must update its sticky comment using the existing trusted token contract.',
        );
    }

    /** Checks that manual recovery stays on the hosted runner without invoking release operations. */
    public function testManualRecoveryUsesVerifiedMetadata(): void
    {
        $lifecycle = self::workflow('changelog');
        $dependabot = self::workflow('changelog-dependabot');
        $fragment = $dependabot['jobs']['changelog'];

        $dispatchMetadata = self::step($fragment, 'Collect Verified Dispatch Metadata');
        $dispatchCheckout = self::step($fragment, 'Check Out The Verified Metadata Action');
        self::assertTrue(
            "github.event_name == 'workflow_dispatch'" === $dispatchMetadata['if']
                && "github.event_name == 'workflow_dispatch'" === $dispatchCheckout['if']
                && 'dependabot/fetch-metadata' === $dispatchCheckout['with']['repository']
                && '25dd0e34f4fe68f24cc83900b1fe3fe149efef98' === $dispatchCheckout['with']['ref']
                && false === $dispatchCheckout['with']['persist-credentials']
                && str_contains($fragment['runs-on'], 'ubuntu-latest')
                && '${{ steps.dispatch-metadata.outputs.base-sha || github.event.pull_request.base.sha }}'
                    === self::step($fragment, 'Check Out Consumer Data')['with']['ref'],
            'Manual recovery must use trusted code, a hosted runner and the immutable API base.',
        );
        self::assertTrue(
            str_contains(
                $lifecycle['jobs']['version']['if'],
                "inputs.dependabot-pull-request == 0 && inputs.dependabot-head-sha == ''",
            )
                && str_contains($lifecycle['jobs']['publish']['if'], "github.event_name == 'pull_request_target'")
                && str_contains($lifecycle['jobs']['check']['if'], "github.event_name == 'pull_request'"),
            'Recovery must preserve the ordinary check and must not route to versioning or publication.',
        );

        // This pinned action reads optional lookup flags as strings: even the literal "false" enables a lookup.
        foreach ($dependabot['jobs'] as $job) {
            foreach ($job['steps'] ?? [] as $step) {
                if (($step['uses'] ?? null) !== 'dependabot/fetch-metadata@v3.1.0') {
                    continue;
                }
                self::assertTrue(
                    '' === ($step['with']['alert-lookup'] ?? '') && '' === ($step['with']['compat-lookup'] ?? '')
                        && 'false' === $step['with']['skip-verification']
                        && 'false' === $step['with']['skip-commit-verification'],
                    'Dependabot metadata must omit truthy lookup flags while retaining origin and commit verification.',
                );
            }
        }
    }

    /** Runs the actual callers with numeric, string and invalid dispatch inputs. */
    public function testRecoveryPullRequestNumbersAreTyped(): void
    {
        $root = dirname(__DIR__, 2);
        $repository = self::workflow('repository-changelog');
        $directory = $this->workspace();

        foreach ([$repository, Yaml::parseFile($root . '/resources/workflows/changelog.yml')] as $caller) {
            foreach ([['120', 120], [120, 120], ['0', 0], [0, 0], ['', 0], [null, 0]] as [$number, $expected]) {
                $value = self::script(self::TYPED_INPUT, $directory, [
                    'FF_TYPED_CONTEXT' => json_encode([
                        'inputs' => ['dependabot-pull-request' => $number]],
                        JSON_THROW_ON_ERROR,
                    ),
                    'FF_TYPED_EXPRESSION' => trim(
                        substr($caller['jobs']['changelog']['with']['dependabot-pull-request'], 3, -2),
                    ),
                ], [], 0);
                self::assertTrue(
                    ['value' => $expected] === $value['outputs'],
                    'Dispatch PR identifiers must reach reusable numeric inputs as numbers, including string-valued REST inputs.',
                );
            }
            $rejected = self::script(self::TYPED_INPUT, $directory, [
                'FF_TYPED_CONTEXT' => json_encode([
                    'inputs' => ['dependabot-pull-request' => '120oops']],
                    JSON_THROW_ON_ERROR,
                ),
                'FF_TYPED_EXPRESSION' => trim(
                    substr($caller['jobs']['changelog']['with']['dependabot-pull-request'], 3, -2),
                ),
            ], [], 1);
            self::assertSame(
                [],
                $rejected['outputs'],
                'Malformed recovery numbers must not produce reusable inputs.',
            );
        }
    }

    /** Checks that a newly authored bot head is compared against the current API base. */
    public function testFeedbackResolvesTheCurrentBaseAfterAuthoring(): void
    {
        $feedback = self::workflow('changelog-pr-status');
        $directory = $this->workspace();

        $movedBase = str_repeat('e', 40);
        $resolved = self::script(
            $feedback['jobs']['status']['steps'][0]['with']['script'],
            $directory,
            [
                'FF_RUNTIME_REPOSITORY' => 'php-fast-forward/changelog',
                'FF_RUNTIME_SHA' => str_repeat('c', 40),
                'FF_EVENT' => 'pull_request_target', 'FF_REF' => 'refs/heads/main',
                'FF_EVENT_PR' => '7', 'FF_PR' => '7', 'FF_HEAD' => str_repeat('d', 40),
                'FF_BASE' => '', 'FF_BRANCH' => 'main', 'FF_COMMENT_MODE' => 'always',
            ],
            ['state' => 'open', 'head' => ['sha' => str_repeat(
                'd',
                40,
            )], 'base' => ['sha' => $movedBase, 'ref' => 'main']],
            0,
        );
        self::assertTrue(
            ['base' => $movedBase] === $resolved['outputs'] && 1 === count($resolved['requests']),
            'Post-Dependabot feedback must read the moved API base for the newly authored immutable head.',
        );
    }
}
