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
        self::assertSame('snapshot', $proof['steps'][0]['id']);
        self::assertSame('${{ steps.snapshot.outputs.superseded }}', $proof['outputs']['superseded']);
        foreach (array_slice($proof['steps'], 1) as $step) {
            self::assertSame("steps.snapshot.outputs.superseded != 'true'", $step['if']);
        }
        self::assertTrue(
            str_contains($proof['if'], "inputs.version-pr > 0")
                && str_contains($proof['steps'][4]['run'], 'composer install --working-dir=runtime')
                && str_contains($proof['steps'][5]['run'], '.kind == "managed-version"')
                && str_contains($proof['steps'][5]['run'], '.status == "valid"')
                && '${{ inputs.version-base || github.event.pull_request.base.sha }}' === $proof['steps'][1]['with']['ref']
                && '${{ inputs.version-head || github.event.pull_request.head.sha }}' === $proof['steps'][2]['with']['ref'],
            'Final qualification requires a native exact-head signed ownership proof from the trusted source base.',
        );
        $filesystem->dumpFile($directory . '/daemon-mock', <<<'BASH'
            sleep() { return 1; }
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
            'managed-pr',
            'wrong-dispatch-ref',
            'missing-artifact',
            'bad-artifact',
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
            $snapshotOutput = self::guard($proof['steps'][0]['run'], $directory, [
                'GITHUB_JOB' => 'version-proof',
                'FF_PR' => '17', 'FF_HEAD' => $head, 'FF_BASE' => $base,
                'FF_EVENT' => 'managed-pr' === $case ? 'pull_request' : 'workflow_dispatch',
                'FF_REF' => 'wrong-dispatch-ref' === $case ? 'refs/heads/main' : 'refs/heads/changelog/version',
                'FF_RUN_HEAD' => 'dispatch-moved' === $case ? $base : $head,
                'FF_ARTIFACT' => match ($case) {
                    'missing-artifact', 'managed-pr' => '',
                    'bad-artifact' => '0',
                    default => '123',
                },
                'GH_REPO' => 'fixture/consumer', 'FF_CURRENT_BASE' => 'new-main' === $case ? $head : $base,
                'FF_SNAPSHOT_JSON' => json_encode($snapshot, JSON_THROW_ON_ERROR),
            ], in_array($case, ['valid', 'managed-pr'], true) ? 0 : 1);
            self::assertSame('', $snapshotOutput, $case);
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
                'Only native valid managed proof for the exact base/head may select an artifact: ' . $case);
        }
        $filesystem->remove($directory . '/daemon-mock');
    }

    /** A newer main alone cannot retire the check. The open PR and its live branch must agree on a new head. */
    public function testSupersededVersionRequiresAConfirmedReplacement(): void
    {
        $guard = self::workflow('repository-ci')['jobs']['version-proof']['steps'][0]['run'];
        $directory = $this->workspace();
        (new Filesystem())->dumpFile($directory . '/daemon-mock', <<<'BASH'
            sleep() {
              [[ "$1" == 20 ]] || return 71
              FF_SNAPSHOT_JSON="$FF_UPDATED_JSON"
            }
            gh() {
              case "$2" in
                */git/ref/heads/main) echo "$FF_CURRENT_BASE" ;;
                */git/ref/heads/changelog/version) echo "$FF_LIVE_HEAD" ;;
                */pulls/17) echo "$FF_SNAPSHOT_JSON" ;;
                *) return 71 ;;
              esac
            }
            BASH);
        $head = str_repeat('a', 40);
        $current = str_repeat('c', 40);
        $replacement = str_repeat('d', 40);
        $pr = [
            'state' => 'open', 'base' => ['ref' => 'main', 'sha' => $current],
            'head' => ['ref' => 'changelog/version', 'sha' => $replacement, 'repo' => ['full_name' => 'fixture/consumer']],
        ];
        $updated = json_encode($pr, JSON_THROW_ON_ERROR);
        $pr['head']['sha'] = $head;
        $pending = json_encode($pr, JSON_THROW_ON_ERROR);
        $environment = [
            'GITHUB_JOB' => 'version-proof',
            'FF_EVENT' => 'pull_request', 'FF_PR' => '17', 'FF_HEAD' => $head, 'FF_BASE' => str_repeat('b', 40),
            'FF_ARTIFACT' => '', 'FF_REF' => 'refs/pull/17/merge', 'FF_RUN_HEAD' => str_repeat('e', 40),
            'GH_REPO' => 'fixture/consumer', 'FF_CURRENT_BASE' => $current, 'FF_LIVE_HEAD' => $replacement,
            'FF_SNAPSHOT_JSON' => $updated, 'FF_UPDATED_JSON' => $updated, 'GITHUB_STEP_SUMMARY' => $directory . '/summary',
        ];
        foreach ([$updated, $pending] as $initial) {
            $output = self::guard($guard, $directory, [...$environment, 'FF_SNAPSHOT_JSON' => $initial], 0);
            self::assertSame('superseded=true', trim($output));
        }
        foreach ([
            ['GITHUB_JOB' => 'compiled'],
            ['FF_SNAPSHOT_JSON' => $pending, 'FF_UPDATED_JSON' => $pending, 'FF_LIVE_HEAD' => $head],
            ['FF_CURRENT_BASE' => 'invalid'], ['FF_LIVE_HEAD' => $head], ['FF_LIVE_HEAD' => 'invalid'],
            ['FF_SNAPSHOT_JSON' => str_replace($replacement, 'invalid', $updated), 'FF_LIVE_HEAD' => 'invalid'],
            ['FF_SNAPSHOT_JSON' => str_replace('open', 'closed', $updated)],
            ['FF_SNAPSHOT_JSON' => str_replace('fixture', 'fork', $updated)],
            ['FF_SNAPSHOT_JSON' => str_replace('main', 'release', $updated)],
            ['FF_SNAPSHOT_JSON' => str_replace('version', 'feature', $updated)],
        ] as $invalid) {
            self::assertSame('', self::guard($guard, $directory, $invalid + $environment, 1));
        }
    }

    /** A retry must bind both identifiers to the signed write or stop before invoking the CLI. */
    public function testRetryReusesOnlyAnOwnedVersionOnTheCurrentBase(): void
    {
        $version = self::workflow('repository-changelog')['jobs']['version'];
        $write = self::step($version, 'Prepare the signed version PR');
        $directory = $this->workspace();
        (new Filesystem())->dumpFile($directory . '/daemon-mock', <<<'BASH'
            php() {
              [[ "$1 $2 $3" == 'bin/changelog github version' ]] || return 72
              printf '%s\n' "$@" >> "$GITHUB_OUTPUT"
            }
            BASH);
        $head = str_repeat('a', 40);
        $environment = [
            'FF_REPOSITORY' => 'fixture/consumer', 'FF_BASE' => str_repeat('b', 40),
            'FF_ACTOR' => 'github-actions[bot]', 'FF_CHANGELOG_TOKEN' => 'synthetic-fixture-token',
        ];
        foreach ([
            ['', '', 0],
            ['17', $head, 0],
            ['', $head, 1],
            ['17', '', 1],
            ['-1', $head, 1],
            ['17', 'bad', 1],
        ] as [$pr, $sha, $status]) {
            $inputs = [...$environment, 'FF_PR' => $pr, 'FF_HEAD' => $sha];
            $arguments = self::guard($write['run'], $directory, $inputs, $status);
            if (0 !== $status) {
                self::assertSame('', $arguments);

                continue;
            }
            self::assertStringContainsString('--generated-files=["dist/changelog"]', $arguments);
            self::assertSame('' !== $pr, str_contains($arguments, '--pull-request='));
            self::assertSame('' !== $pr, str_contains($arguments, '--expected-head-sha='));
            if ('' !== $pr) {
                self::assertStringContainsString('--pull-request=17', $arguments);
                self::assertStringContainsString('--expected-head-sha=' . $head, $arguments);
            }
        }
    }

    /** Dispatch qualification only for the actual writer result and the artifact approved for it. */
    public function testDispatchBindsTheFinalHeadAndCandidate(): void
    {
        $version = self::workflow('repository-changelog')['jobs']['version'];
        $dispatch = self::step($version, 'Qualify the exact final head explicitly');
        self::assertSame('${{ needs.quality.outputs.artifact }}', $dispatch['env']['FF_ARTIFACT']);
        self::assertSame('${{ steps.version.outputs.head-sha }}', $dispatch['env']['FF_HEAD']);
        $directory = $this->workspace();
        (new Filesystem())->dumpFile($directory . '/daemon-mock', <<<'BASH'
            gh() { printf '%s\n' "$*" >> "$GITHUB_OUTPUT"; }
            BASH);
        $environment = [
            'GH_REPO' => 'fixture/consumer', 'FF_PR' => '17', 'FF_ORIGINAL_PR' => '17',
            'FF_HEAD' => str_repeat('a', 40), 'FF_BASE' => str_repeat('b', 40), 'FF_ARTIFACT' => '123',
        ];
        foreach (['17', ''] as $original) {
            $command = self::guard($dispatch['run'], $directory, [...$environment, 'FF_ORIGINAL_PR' => $original], 0);
            self::assertStringContainsString('workflow run repository-ci.yml --ref changelog/version', $command);
            foreach (['pr', 'base', 'head', 'artifact'] as $key) {
                $value = $environment['FF_' . strtoupper($key)];
                self::assertStringContainsString('version-' . $key . '=' . $value, $command);
            }
        }
        foreach (['FF_PR' => '', 'FF_ORIGINAL_PR' => '18', 'FF_HEAD' => 'moving', 'FF_ARTIFACT' => ''] as $name => $bad) {
            self::assertSame('', self::guard($dispatch['run'], $directory, [...$environment, $name => $bad], 1));
        }
    }

    /** Serialize builds of the same main revision independently of the final managed ref. */
    public function testConcurrentRunsSeparateSourceAndVersionPhases(): void
    {
        $lock = self::workflow('repository-ci')['concurrency'];
        self::assertSame('tests-${{ github.workflow }}-${{ github.ref }}', $lock['group']);
    }

    /** Manual source checks and Dependabot recovery stay exclusive for numeric and string inputs. */
    public function testManualVersionPreparationExcludesDependabotRecovery(): void
    {
        $jobs = self::workflow('repository-changelog')['jobs'];
        $prepare = trim(substr($jobs['quality']['with']['prepare-version'], 3, -2));
        foreach ([
            ['main', 0, '', true],
            ['main', '0', '', true],
            ['feature', '0', '', true],
            ['main', 17, '', false],
            ['main', '17', str_repeat('b', 40), false],
            ['main', '0', str_repeat('b', 40), false],
        ] as [$branch, $number, $head, $source]) {
            $context = [
                'github' => ['event_name' => 'workflow_dispatch', 'ref' => 'refs/heads/' . $branch],
                'inputs' => ['dependabot-pull-request' => $number, 'dependabot-head-sha' => $head],
                'needs' => ['quality' => ['result' => 'success', 'outputs' => ['artifact' => '17']]],
            ];
            self::assertSame($source, $this->eligible($jobs['quality']['if'], $context));
            self::assertSame(! $source, $this->eligible($jobs['changelog']['if'], $context));
            self::assertSame('main' === $branch, $this->eligible($prepare, $context));
            self::assertSame($source && 'main' === $branch, $this->eligible($jobs['version']['if'], $context));
        }
    }

    /** Only a trusted preparation request on main may consume a build slot after source validation. */
    public function testOnlyMainCanBuildAfterTheSourceChecks(): void
    {
        $ci = self::workflow('repository-ci');
        $build = $ci['jobs']['phar-build'];
        self::assertEqualsCanonicalizing(['impact', 'component-compatibility', 'tests', 'windows'], $build['needs']);
        self::assertFalse($ci['on']['workflow_call']['inputs']['prepare-version']['default']);
        self::assertTrue($ci['concurrency']['cancel-in-progress']);
        foreach ([
            ['push', 'main', true, true],
            ['workflow_dispatch', 'main', true, true],
            ['workflow_dispatch', 'main', false, false],
            ['workflow_dispatch', 'changelog/version', true, false],
            ['push', 'feature', true, false],
            ['pull_request', 'main', true, false],
            ['pull_request_target', 'main', true, false],
        ] as [$event, $branch, $prepare, $eligible]) {
            $context = [
                'github' => ['event_name' => $event, 'ref' => 'refs/heads/' . $branch],
                'inputs' => ['prepare-version' => $prepare],
            ];
            self::assertSame($eligible, $this->eligible($build['if'], $context), "$event on $branch");
        }
    }

    /** Only an actionable dry run on the live main revision may authorize compilation and upload. */
    public function testPreviewRejectsStaleMainAndSkipsEmptyReleases(): void
    {
        $build = self::workflow('repository-ci')['jobs']['phar-build'];
        self::assertSame('${{ github.sha }}', $build['steps'][0]['with']['ref']);
        self::assertFalse($build['steps'][0]['with']['persist-credentials']);
        $preview = self::step($build, 'Preview the version on current main');
        $compile = self::step($build, 'Build once from a Git-free production runtime');
        $upload = array_column($build['steps'], null, 'id')['candidate'];
        self::assertSame('changelog-build-${{ github.sha }}-${{ github.run_attempt }}', $upload['with']['name']);
        self::assertSame($compile['if'], $upload['if']);
        $head = trim(substr($build['outputs']['head-sha'], 3, -2));
        foreach (['' => '', '17' => 'existing'] as $number => $expectedHead) {
            $previewOutputs = ['pull-request' => (string) $number, 'head-sha' => 'existing'];
            $context = ['steps' => ['plan' => ['outputs' => $previewOutputs]]];
            self::assertTrue($this->eligible("($head) === '$expectedHead'", $context));
        }
        self::assertSame(1, substr_count(implode("\n", array_column($build['steps'], 'run')), 'box compile '));

        $directory = $this->workspace();
        (new Filesystem())->dumpFile($directory . '/daemon-mock', <<<'BASH'
            gh() { echo "$FF_CURRENT_BASE"; }
            php() {
              [[ "$1 $2 $3" == 'bin/changelog github version' && "$*" == *--dry-run=true* ]] || return 71
              echo "status=$FF_PLAN" >> "$GITHUB_OUTPUT"
            }
            BASH);
        $base = str_repeat('b', 40);
        $environment = ['FF_REPOSITORY' => 'fixture/consumer', 'FF_ACTOR' => 'github-actions[bot]', 'FF_BASE' => $base];
        foreach (['stale' => false, 'none' => false, 'dry-run' => true, 'unchanged' => true, 'invalid' => false] as $plan => $eligible) {
            $output = self::guard($preview['run'], $directory, [
                ...$environment,
                'FF_CURRENT_BASE' => 'stale' === $plan ? str_repeat('c', 40) : $base,
                'FF_PLAN' => 'stale' === $plan ? 'dry-run' : $plan,
            ], 0);
            self::assertSame("status=$plan", trim($output));
            $context = ['steps' => ['plan' => ['outputs' => ['status' => $plan]]]];
            self::assertSame($eligible, $this->eligible($compile['if'], $context), $plan);
        }
    }

    /** The final resolver runs from trusted source and all consumers download the same exact artifact. */
    public function testCandidateIdentityReachesEachConsumer(): void
    {
        $ci = self::workflow('repository-ci');
        $candidate = $ci['jobs']['candidate'];
        $checkout = $candidate['steps'][0];
        $steps = array_column($candidate['steps'], null, 'id');
        self::assertSame('${{ inputs.version-base || github.event.pull_request.base.sha }}', $checkout['with']['ref']);
        self::assertSame($checkout['if'], $steps['resolve']['if']);
        foreach (['true', 'false', ''] as $verified) {
            $context = ['needs' => ['version-proof' => ['outputs' => ['verified' => $verified]]]];
            self::assertSame('true' === $verified, $this->eligible($checkout['if'], $context));
        }
        self::assertStringContainsString(
            './runtime/.github/scripts/qualified-phar.cjs',
            $steps['resolve']['with']['script'],
        );
        $identity = $steps['identity'];
        $directory = $this->workspace();
        foreach ([['17', '123', 0], ['', '123', 1], ['17', '0', 1], ['bad', '123', 1]] as [$id, $run, $status]) {
            $output = self::guard($identity['run'], $directory, ['ARTIFACT_ID' => $id, 'RUN_ID' => $run], $status);
            self::assertSame(0 === $status ? "artifact=$id\nrun=$run" : '', trim($output));
        }
        foreach (['phar-runtime', 'packaging', 'compiled'] as $name) {
            $downloads = array_filter($ci['jobs'][$name]['steps'], static fn(array $step): bool => str_starts_with(
                $step['uses'] ?? '',
                'actions/download-artifact@',
            ));
            self::assertCount(1, $downloads, $name);
            $inputs = reset($downloads)['with'];
            self::assertSame('${{ needs.candidate.outputs.artifact }}', $inputs['artifact-ids']);
            self::assertSame('${{ needs.candidate.outputs.run }}', $inputs['run-id']);
            self::assertSame('${{ runner.temp }}/phar', $inputs['path']);
        }
    }

    /** Checks cancellation and compares matching and stale compiled executables. */
    public function testFinalHeadUsesTheQualifiedBytes(): void
    {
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
        $snapshot = $repositoryCi['jobs']['version-proof']['steps'][0];
        $fresh = self::step($compiled, 'Confirm the version PR and main are still current');
        self::assertSame($snapshot['env'], $fresh['env']);
        self::assertSame($snapshot['run'], $fresh['run']);
        self::assertSame($snapshot['env']['FF_HEAD'], $parity['env']['FF_HEAD']);
        $filesystem->dumpFile($directory . '/daemon-mock', <<<'BASH'
            git() {
              case "$*" in
                'rev-parse HEAD') echo "$CHECKED_OUT" ;;
                'ls-tree HEAD -- dist/changelog') printf '%s blob abc\tdist/changelog\n' "$MODE" ;;
                *) return 71 ;;
              esac
            }
            BASH);
        $tracked = $directory . '/dist/changelog';
        $filesystem->dumpFile($tracked, 'approved');
        $filesystem->chmod($tracked, 0755);
        $head = str_repeat('a', 40);
        $inputs = ['RUNNER_TEMP' => $directory, 'FF_HEAD' => $head, 'CHECKED_OUT' => $head, 'MODE' => '100755'];
        foreach (['approved' => 0, 'stale' => 1] as $candidate => $expected) {
            $filesystem->dumpFile($directory . '/phar/changelog', $candidate);
            self::guard($parity['run'], $directory, $inputs, $expected);
        }
        $filesystem->dumpFile($directory . '/phar/changelog', 'approved');
        self::guard($parity['run'], $directory, [...$inputs, 'CHECKED_OUT' => str_repeat('c', 40)], 1);
        self::guard($parity['run'], $directory, [...$inputs, 'MODE' => '100644'], 1);
        $filesystem->chmod($tracked, 0644);
        self::guard($parity['run'], $directory, $inputs, 1);
    }

    /** A managed version must run every gate even when the diff includes only history. */
    public function testManagedVersionBypassesThePathClassifier(): void
    {
        $scope = array_column(self::workflow('repository-impact')['jobs']['impact']['steps'], null, 'id')['scope'];
        $directory = $this->workspace();
        $base = str_repeat('b', 40);
        $output = self::guard($scope['run'], $directory, [
            'FF_EVENT' => 'pull_request',
            'FF_MANAGED' => 'true',
            'FF_CLASSIFIER_SHA' => $base,
            'FF_BASE_SHA' => $base,
            'GITHUB_STEP_SUMMARY' => $directory . '/summary',
        ], 0);
        self::assertSame("runtime=true\ndocumentation=true\nwindows=true", trim($output));
    }

    /** Evaluates the required check name, candidate guards and parity selectors across event contexts. */
    public function testOnlyManagedOperationsRequireVersionQualification(): void
    {
        $repositoryCi = self::workflow('repository-ci');
        $directory = $this->workspace();
        $compiled = $repositoryCi['jobs']['compiled'];
        $cancelledStep = self::step($compiled, 'Reject Cancelled Qualification');

        $scope = array_column(self::workflow('repository-impact')['jobs']['impact']['steps'], null, 'id')['scope'];
        $managed = trim(substr($scope['env']['FF_MANAGED'], 3, -2));
        $versionSelectors = [
            'packaging' => $repositoryCi['jobs']['packaging']['steps'][0]['env']['FF_VERSION'],
            'compiled' => $compiled['steps'][0]['env']['VERSION_PR'],
        ];
        $paritySelectors = array_filter(
            $compiled['steps'],
            static fn(array $step): bool => isset($step['if']) && $step !== $cancelledStep,
        );
        self::assertCount(
            4,
            $paritySelectors,
            'The final checkout, download, comparison and freshness check must each retain a selector.',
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
            $context = [
                'github' => ['event_name' => $event, 'ref' => 'refs/heads/' . $ref,
                    'repository' => 'fixture/consumer',
                    'event' => ['pull_request' => ['number' => 17,
                        'head' => ['ref' => $branch, 'repo' => ['full_name' => $headRepository]]]]],
                'inputs' => ['version-pr' => $number],
                'needs' => ['version-proof' => [
                    'result' => $parityExpected ? 'success' : ($versionExpected ? 'failure' : 'skipped'),
                    'outputs' => ['verified' => $parityExpected ? 'true' : ''],
                ]],
            ];
            $check = self::script(self::TYPED_INPUT, $directory, [
                'FF_TYPED_CONTEXT' => json_encode($context, JSON_THROW_ON_ERROR),
                'FF_TYPED_EXPRESSION' => trim(substr($compiled['name'], 3, -2)),
            ], [], 0);
            $manualSource = 'workflow_dispatch' === $event && 'changelog/version' !== $ref;
            self::assertTrue(
                ($manualSource ? 'Manual Source Validation' : 'Compiled CLI Matches Qualified Source') === $check['outputs']['value'],
                'Manual source validation must not satisfy the required check on a version head.',
            );
            self::assertSame('pull_request' === $event && $parityExpected, $this->eligible($managed, $context));
            foreach ($versionSelectors as $name => $selector) {
                $eligible = $this->eligible('(' . trim(substr($selector, 3, -2)) . ') > 0', $context);
                self::assertSame($versionExpected, $eligible,
                    'Only an explicit managed operation or same-repository managed PR requires a candidate: ' . $name);
            }
            self::assertSame($versionExpected, $this->eligible($repositoryCi['jobs']['version-proof']['if'], $context),
                'The candidate consumers and native proof must select the same repository-scoped managed operation.');
            foreach ($paritySelectors as $selector) {
                self::assertSame($parityExpected, $this->eligible($selector['if'], $context),
                    'Parity checkout, download and comparison require a final managed head from this repository.');
            }
        }
    }

    /** A retired check must not start qualification or use the required check name. */
    public function testSupersededVersionCannotQualifyAnArtifact(): void
    {
        $jobs = self::workflow('repository-ci')['jobs'];
        $compiled = $jobs['compiled'];
        $packaging = $jobs['packaging'];
        self::assertContains('version-proof', $packaging['needs']);
        self::assertSame('${{ needs.version-proof.outputs.superseded }}', $compiled['steps'][0]['env']['SUPERSEDED']);
        foreach ([
            ['success', 'true', '', true],
            ['success', '', 'true', false],
            ['success', '', '', false],
            ['failure', 'true', '', false],
        ] as [$result, $verified, $superseded, $qualify]) {
            $context = [
                'github' => ['event_name' => 'pull_request'],
                'needs' => ['version-proof' => [
                    'result' => $result,
                    'outputs' => ['verified' => $verified, 'superseded' => $superseded],
                ]],
            ];
            self::assertSame($qualify, $this->eligible($jobs['candidate']['if'], $context));
            self::assertSame('true' !== $superseded, $this->eligible(trim(substr($packaging['if'], 3, -2)), $context));
            foreach ($compiled['steps'] as $step) {
                if (isset($step['if']) && 'cancelled()' !== $step['if']) {
                    self::assertSame($qualify, $this->eligible($step['if'], $context));
                }
            }
            $check = self::script(self::TYPED_INPUT, $this->workspace(), [
                'FF_TYPED_CONTEXT' => json_encode($context, JSON_THROW_ON_ERROR),
                'FF_TYPED_EXPRESSION' => trim(substr($compiled['name'], 3, -2)),
            ], [], 0);
            self::assertSame(
                'true' === $superseded ? 'Superseded Version Snapshot' : 'Compiled CLI Matches Qualified Source',
                $check['outputs']['value'],
            );
        }
    }

    /** Evaluate the workflow's own selector against a synthetic Actions context. */
    private function eligible(string $expression, array $context): bool
    {
        $result = self::script(self::CONDITION, $this->workspace(), [
            'FF_FEEDBACK_CONTEXT' => json_encode($context, JSON_THROW_ON_ERROR),
            'FF_FEEDBACK_CONDITION' => $expression,
        ], [], 0);

        return $result['outputs']['eligible'];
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
        self::assertEqualsCanonicalizing([
            'impact', 'version-proof', 'phar-build', 'candidate', 'phar-runtime',
            'packaging', 'component-compatibility', 'tests', 'windows',
        ], $compiled['needs']);
        $run = $qualification['run'];
        $source = [
            'IMPACT' => 'success', 'PACKAGING' => 'success', 'COMPONENTS' => 'success',
            'TESTS' => 'success', 'WINDOWS' => 'success', 'RUNTIME_SCOPE' => 'true', 'WINDOWS_SCOPE' => 'true',
            'MANAGED_DISPATCH' => 'false', 'VERSION_PR' => '0', 'PREPARE' => 'false',
            'PROOF' => 'skipped', 'VERIFIED' => '', 'SUPERSEDED' => '', 'BUILD' => 'skipped', 'PLAN' => '', 'BUILT' => '',
            'CANDIDATE' => 'skipped', 'RUNTIME' => 'skipped', 'ARTIFACT_ID' => '', 'RUN_ID' => '',
        ];
        self::guard($run, $directory, $source, 0);
        self::guard($run, $directory, [...$source, 'RUNTIME_SCOPE' => 'false'], 0);
        self::guard($run, $directory, [...$source, 'MANAGED_DISPATCH' => 'true'], 1);
        foreach (['IMPACT', 'PACKAGING', 'COMPONENTS', 'TESTS', 'WINDOWS'] as $gate) {
            foreach (['failure', 'cancelled', 'skipped', ''] as $result) {
                self::guard($run, $directory, [...$source, $gate => $result], 1);
            }
        }
        foreach (['PROOF', 'BUILD', 'CANDIDATE', 'RUNTIME'] as $gate) {
            self::guard($run, $directory, [...$source, $gate => 'failure'], 1);
        }

        $retired = [...$source, 'VERSION_PR' => '17', 'PROOF' => 'success', 'SUPERSEDED' => 'true', 'PACKAGING' => 'skipped'];
        self::guard($run, $directory, $retired, 0);
        foreach ([
            'VERSION_PR' => '0', 'PROOF' => 'failure', 'VERIFIED' => 'true', 'SUPERSEDED' => '',
            'BUILD' => 'success', 'PACKAGING' => 'success', 'CANDIDATE' => 'success', 'RUNTIME' => 'success',
            'ARTIFACT_ID' => '123', 'RUN_ID' => '456', 'BUILT' => '789', 'IMPACT' => 'failure', 'COMPONENTS' => 'skipped',
            'TESTS' => 'cancelled', 'WINDOWS' => 'failure',
        ] as $key => $value) {
            self::guard($run, $directory, [...$retired, $key => $value], 1);
        }

        $preview = [...$source, 'PREPARE' => 'true', 'BUILD' => 'success'];
        foreach (['none', 'stale'] as $plan) {
            self::guard($run, $directory, [...$preview, 'PLAN' => $plan], 0);
        }
        foreach (['', 'invalid', 'dry-run', 'unchanged'] as $plan) {
            self::guard($run, $directory, [...$preview, 'PLAN' => $plan], 1);
        }
        self::guard($run, $directory, [...$preview, 'PLAN' => 'none', 'BUILD' => 'skipped'], 1);

        $qualified = ['CANDIDATE' => 'success', 'RUNTIME' => 'success', 'ARTIFACT_ID' => '123', 'RUN_ID' => '456'];
        $main = [...$preview, ...$qualified, 'PLAN' => 'dry-run', 'BUILT' => '123'];
        self::guard($run, $directory, [...$main, 'PLAN' => 'unchanged'], 0);
        self::guard($run, $directory, [...$main, 'BUILT' => '999'], 1);

        $managed = [...$source, ...$qualified, 'VERSION_PR' => '17', 'PROOF' => 'success', 'VERIFIED' => 'true'];
        self::guard($run, $directory, [...$managed, 'MANAGED_DISPATCH' => 'true'], 0);
        self::guard($run, $directory, [...$managed, 'VERIFIED' => 'false'], 1);
        self::guard($run, $directory, [...$managed, 'BUILD' => 'success'], 1);
        foreach (['BUILD' => $main, 'PROOF' => $managed] as $required => $context) {
            self::guard($run, $directory, $context, 0);
            self::guard($run, $directory, [...$context, 'RUNTIME_SCOPE' => 'false'], 1);
            foreach (['false', '', 'unknown'] as $windows) {
                self::guard($run, $directory, [...$context, 'WINDOWS_SCOPE' => $windows], 1);
            }
            foreach ([$required, 'CANDIDATE', 'RUNTIME'] as $gate) {
                foreach (['failure', 'cancelled', 'skipped', ''] as $result) {
                    self::guard($run, $directory, [...$context, $gate => $result], 1);
                }
            }
            foreach (['ARTIFACT_ID', 'RUN_ID'] as $key) {
                foreach (['', '0', 'bad'] as $value) {
                    self::guard($run, $directory, [...$context, $key => $value], 1);
                }
            }
        }
    }
}
