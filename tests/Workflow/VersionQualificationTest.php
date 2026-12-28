<?php

declare(strict_types=1);

namespace FastForward\Changelog\Tests\Workflow;

use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Filesystem\Filesystem;

#[CoversNothing]
final class VersionQualificationTest extends WorkflowGuardTestCase
{
    /** Runs the snapshot and native proof gates against stale, unowned and valid versions. */
    public function testVersionProofRequiresAnExactOwnedSnapshot(): void
    {
        $root = dirname(__DIR__, 2);
        $repositoryCi = self::workflow('repository-ci');
        $filesystem = new Filesystem();
        $directory = $this->workspace();

        self::assertTrue(
            ! is_file($root . '/.github/workflows/repository-phar-refresh.yml'),
            'Ordinary source PRs must never receive an unsigned compiled-executable autocommit.',
        );
        $proof = $repositoryCi['jobs']['version-proof'];
        self::assertTrue(
            str_contains($proof['if'], "inputs.version-pr > 0")
                && "needs.version-proof.outputs.verified == 'true'" === $repositoryCi['jobs']['phar-build']['if']
                && str_contains($proof['steps'][4]['run'], 'composer install --working-dir=runtime')
                && str_contains($proof['steps'][5]['run'], '.kind == "managed-version"')
                && str_contains($proof['steps'][5]['run'], '.status == "valid"')
                && '${{ inputs.version-base || github.event.pull_request.base.sha }}' === $proof['steps'][1]['with']['ref']
                && '${{ inputs.version-head || github.event.pull_request.head.sha }}' === $proof['steps'][2]['with']['ref'],
            'Compilation requires a native exact-head signed ownership proof executed from the trusted source base.',
        );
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
            self::guard($proof['steps'][0]['run'], $directory, [
                'FF_PR' => '17', 'FF_HEAD' => $head, 'FF_BASE' => $base,
                'FF_EVENT' => 'workflow_dispatch', 'FF_REF' => 'manual-main-qualified' === $case ? 'refs/heads/main' : 'refs/heads/changelog/version',
                'FF_RUN_HEAD' => 'manual-main-qualified' === $case || 'dispatch-moved' === $case ? $base : $head,
                'GH_REPO' => 'fixture/consumer', 'FF_CURRENT_BASE' => 'new-main' === $case ? $head : $base,
                'FF_SNAPSHOT_JSON' => json_encode($snapshot, JSON_THROW_ON_ERROR),
            ], in_array($case, ['valid', 'manual-main-qualified'], true) ? 0 : 1);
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
            $output = self::guard($proofStep['run'], $directory, [
                'FF_PR' => '17', 'FF_HEAD' => $head, 'FF_BASE' => $base,
                'FF_REPOSITORY' => 'fixture/consumer', 'FF_ACTOR' => 'github-actions[bot]',
                'RUNNER_TEMP' => $directory, 'FF_PROOF_JSON' => json_encode($result, JSON_THROW_ON_ERROR),
            ], 'valid' === $case ? 0 : 1);
            self::assertTrue('valid' === $case ? 'verified=true' === trim($output) : '' === $output,
                'Only native valid managed proof for the exact base/head may permit compilation: ' . $case);
        }
        $filesystem->remove($directory . '/daemon-mock');
    }

    /** Checks retries against synthetic PR metadata, ownership results and recorded Git operations. */
    public function testRetryReusesOnlyAnOwnedVersionOnTheCurrentBase(): void
    {
        $repository = self::workflow('repository-changelog');
        $nativeVersion = self::step($repository['jobs']['version'], 'Prepare the signed version PR without compiling');
        $filesystem = new Filesystem();
        $directory = $this->workspace();

        $reuse = self::step($repository['jobs']['version'], 'Reuse the exact signed version on the same source base');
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
        foreach ([
            'absent',
            'bootstrap',
            'refreshed',
            'new-base',
            'unowned',
            'obsolete',
            'duplicate',
            'fork',
        ] as $case) {
            $head = str_repeat('a', 40);
            $base = str_repeat('b', 40);
            $pr = ['number' => 17, 'state' => 'open', 'base' => ['ref' => 'main'],
                'head' => ['ref' => 'changelog/version', 'sha' => $head,
                    'repo' => ['full_name' => 'fork' === $case ? 'other/repo' : 'fixture/consumer']]];
            $proofResult = ['status' => 'obsolete' === $case ? 'obsolete' : 'valid',
                'kind' => 'unowned' === $case ? 'ordinary' : 'managed-version', 'head_sha' => $head, 'base_sha' => $base];
            $operations = $directory . '/reuse-' . $case;
            $output = self::guard($reuse['run'], $directory, [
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
            self::assertTrue(
                $reused ? str_contains($output, "pull-request=17\nhead-sha=$head\nreused=true") : '' === $output,
                'A retry reuses the exact native-owned head on the same base without a version write: ' . $case,
            );
            self::assertTrue(! is_file($operations) || ! str_contains(file_get_contents($operations), 'push'),
                'Bootstrap inspection must never mutate the managed ref.');
        }
        foreach (['true' => false, 'false' => true] as $reused => $prepareExpected) {
            $evaluated = self::script(self::CONDITION, $directory, [
                'FF_FEEDBACK_CONTEXT' => json_encode(['steps' => [
                    'base' => ['outputs' => ['current' => 'true']], 'existing' => ['outputs' => ['reused' => $reused]],
                ]], JSON_THROW_ON_ERROR),
                'FF_FEEDBACK_CONDITION' => $nativeVersion['if'],
            ], [], 0);
            self::assertSame(['eligible' => $prepareExpected], $evaluated['outputs'],
                'A verified existing version head must bypass bootstrap writing on retry.');
        }
    }

    /** Evaluates the concurrency expression across source and version runs. */
    public function testConcurrentRunsSeparateSourceAndVersionPhases(): void
    {
        $repositoryCi = self::workflow('repository-ci');
        $directory = $this->workspace();

        self::assertTrue(1 === preg_match('/\$\{\{ (inputs\.version-pr.*?) \}\}$/',
            $repositoryCi['concurrency']['group'], $phaseMatch),
            'Reusable qualification must have its own phase in the concurrency group.');
        foreach ([[0, 100, 'source'], [17, 100, 'version-100'], [17, 101, 'version-101']] as [$number, $run, $phase]) {
            $evaluated = self::script(self::CONDITION, $directory, [
                'FF_FEEDBACK_CONTEXT' => json_encode([
                    'inputs' => ['version-pr' => $number], 'github' => ['run_id' => $run]],
                    JSON_THROW_ON_ERROR,
                ),
                'FF_FEEDBACK_CONDITION' => '(' . $phaseMatch[1] . ') == ' . json_encode($phase, JSON_THROW_ON_ERROR),
            ], [], 0);
            self::assertSame(['eligible' => true], $evaluated['outputs'],
                'A later source run must not cancel a qualifier from another parent run.');
        }
    }

    /** Checks cancellation and compares matching and stale compiled executables. */
    public function testFinalHeadUsesTheQualifiedBytes(): void
    {
        $repository = self::workflow('repository-changelog');
        $repositoryCi = self::workflow('repository-ci');
        $filesystem = new Filesystem();
        $directory = $this->workspace();

        $compiled = $repositoryCi['jobs']['compiled'];
        $cancelledStep = self::step($compiled, 'Reject Cancelled Qualification');
        self::assertTrue(
            'always()' === $compiled['if'] && 'cancelled()' === $cancelledStep['if'],
            'The required check must reject cancellation instead of skipping the job.',
        );
        self::guard($cancelledStep['run'], $directory, [], 1);
        $parity = self::step($compiled, 'Require Exact Final Head Parity');
        self::assertTrue(
            str_contains($parity['if'], "github.event.pull_request.head.ref == 'changelog/version'")
                && str_contains($parity['if'], "github.ref == 'refs/heads/changelog/version'")
                && str_contains($parity['run'], 'cmp ')
                && str_contains(
                    self::step(
                        $repository['jobs']['refresh-version'],
                        'Qualify the exact final head explicitly',
                    )['run'],
                    'gh workflow run repository-ci.yml --ref changelog/version',
                ),
            'The final native head requires a real explicitly dispatched CI run and exact compiled parity.',
        );
        $parityDirectory = $directory . '/parity';
        $filesystem->dumpFile($parityDirectory . '/dist/changelog', 'approved');
        foreach (['approved' => 0, 'stale' => 1] as $candidate => $expected) {
            $filesystem->dumpFile($parityDirectory . '/phar/changelog', $candidate);
            self::guard($parity['run'], $parityDirectory, ['RUNNER_TEMP' => $parityDirectory], $expected);
        }
    }

    /** Evaluates the required check name, candidate guards and parity selectors across event contexts. */
    public function testOnlyManagedOperationsRequireVersionQualification(): void
    {
        $repositoryCi = self::workflow('repository-ci');
        $directory = $this->workspace();
        $compiled = $repositoryCi['jobs']['compiled'];
        $cancelledStep = self::step($compiled, 'Reject Cancelled Qualification');

        $versionSelectors = [
            'packaging' => $repositoryCi['jobs']['packaging']['steps'][0]['env']['FF_VERSION'],
            'compiled' => $compiled['steps'][0]['env']['VERSION_PR'],
        ];
        $paritySelectors = array_filter(
            $compiled['steps'],
            static fn(array $step): bool => isset($step['if']) && $step !== $cancelledStep,
        );
        self::assertCount(
            3,
            $paritySelectors,
            'The final-head checkout, download and comparison must each retain a parity selector.',
        );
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
            $check = self::script(self::TYPED_INPUT, $directory, [
                'FF_TYPED_CONTEXT' => $context,
                'FF_TYPED_EXPRESSION' => trim(substr($compiled['name'], 3, -2)),
            ], [], 0);
            $manualSource = 'workflow_dispatch' === $event && 'changelog/version' !== $ref && 0 === $number;
            self::assertTrue(
                ($manualSource ? 'Manual Source Validation' : 'Compiled CLI Matches Qualified Source') === $check['outputs']['value'],
                'Manual source validation must not satisfy the required check on a version head.',
            );
            foreach ($versionSelectors as $name => $selector) {
                $evaluated = self::script(self::CONDITION, $directory, [
                    'FF_FEEDBACK_CONTEXT' => $context,
                    'FF_FEEDBACK_CONDITION' => '(' . trim(substr($selector, 3, -2)) . ') > 0',
                ], [], 0);
                self::assertSame(['eligible' => $versionExpected], $evaluated['outputs'],
                    'Only an explicit managed operation or same-repository managed PR requires a candidate: ' . $name);
            }
            $evaluated = self::script(self::CONDITION, $directory, [
                'FF_FEEDBACK_CONTEXT' => $context,
                'FF_FEEDBACK_CONDITION' => $repositoryCi['jobs']['version-proof']['if'],
            ], [], 0);
            self::assertSame(['eligible' => $versionExpected], $evaluated['outputs'],
                'The candidate consumers and native proof must select the same repository-scoped managed operation.');
            foreach ($paritySelectors as $selector) {
                $evaluated = self::script(self::CONDITION, $directory, [
                    'FF_FEEDBACK_CONTEXT' => $context,
                    'FF_FEEDBACK_CONDITION' => $selector['if'],
                ], [], 0);
                self::assertSame(['eligible' => $parityExpected], $evaluated['outputs'],
                    'Parity checkout, download and comparison require a final managed head from this repository.');
            }
        }
    }

    /** Runs the final gate with failed, skipped, cancelled and incomplete upstream results. */
    public function testQualificationRejectsIncompleteJobResults(): void
    {
        $repositoryCi = self::workflow('repository-ci');
        $directory = $this->workspace();
        $compiled = $repositoryCi['jobs']['compiled'];

        $qualification = self::step(
            $compiled,
            'Require Successful Source And Artifact Qualification',
        );
        $qualified = ['MANAGED_DISPATCH' => 'false', 'ARTIFACT_ID' => '123', 'CANDIDATE' => 'success', 'RUNTIME' => 'success', 'PACKAGING' => 'success',
            'COMPONENTS' => 'success', 'TESTS' => 'success', 'WINDOWS' => 'success'];
        self::guard($qualification['run'], $directory, [...$qualified, 'VERSION_PR' => '1', 'HEAD_BRANCH' => ''], 0);
        foreach (array_diff(array_keys($qualified), ['MANAGED_DISPATCH']) as $gate) {
            foreach (['failure', 'cancelled', 'skipped', ''] as $result) {
                self::guard(
                    $qualification['run'],
                    $directory,
                    [...$qualified, 'VERSION_PR' => '1', $gate => $result],
                    1,
                );
            }
        }
        self::guard($qualification['run'], $directory,
            [...$qualified, 'CANDIDATE' => 'skipped', 'RUNTIME' => 'skipped', 'VERSION_PR' => '0', 'HEAD_BRANCH' => 'feature'], 0);
        self::guard($qualification['run'], $directory,
            [...$qualified, 'CANDIDATE' => 'skipped', 'RUNTIME' => 'skipped', 'VERSION_PR' => '17', 'HEAD_BRANCH' => 'changelog/version'], 1);
        self::guard($qualification['run'], $directory,
            [...$qualified, 'MANAGED_DISPATCH' => 'true', 'VERSION_PR' => '0',
                'CANDIDATE' => 'skipped', 'RUNTIME' => 'skipped'], 1);
        self::guard($qualification['run'], $directory,
            [...$qualified, 'MANAGED_DISPATCH' => 'true', 'VERSION_PR' => '17'], 0);
    }
}
