<?php

declare(strict_types=1);

namespace FastForward\Changelog\Tests\Workflow;

use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Process\Process;

#[CoversNothing]
final class ValidationScopeTest extends WorkflowTestCase
{
    /** Checks read-only history, trusted classifier selection and required workflow contexts. */
    public function testImpactUsesCompleteImmutableHistory(): void
    {
        $repositoryCi = self::workflow('repository-ci');
        $repositoryDocumentation = self::workflow('repository-documentation');

        $impact = self::workflow('repository-impact');
        $impactGuard = self::step($impact['jobs']['impact'], 'Select Validation From Immutable PR Changes');
        self::assertTrue(
            ['contents' => 'read'] === $impact['permissions']
                && '${{ github.event.pull_request.base.sha || github.sha }}' === $impactGuard['env']['FF_CLASSIFIER_SHA']
                && str_contains($impactGuard['run'], 'git --no-replace-objects cat-file blob')
                && 0 === self::step(
                    $impact['jobs']['impact'],
                    'Check Out The Comparison History',
                )['with']['fetch-depth']
                && false === self::step(
                    $impact['jobs']['impact'],
                    'Check Out The Comparison History',
                )['with']['persist-credentials'],
            'Validation scope must use complete read-only history and retain no checkout credential.',
        );
        foreach ([$repositoryCi, $repositoryDocumentation] as $workflow) {
            self::assertTrue(
                './.github/workflows/repository-impact.yml' === $workflow['jobs']['impact']['uses']
                    && ! isset($workflow['on']['pull_request']['paths'])
                    && ! isset($workflow['on']['pull_request']['paths-ignore']),
                'Required workflow contexts must remain present on editorial and release PRs.',
            );
        }
    }

    /** Checks every costly step and exercises the scope decision with missing or invalid results. */
    public function testRuntimeJobsRejectIncompleteDecisions(): void
    {
        $root = dirname(__DIR__, 2);
        $repositoryCi = self::workflow('repository-ci');

        foreach (['packaging', 'component-compatibility', 'tests'] as $jobName) {
            $job = $repositoryCi['jobs'][$jobName];
            $expectedNeeds = 'packaging' === $jobName ? ['impact', 'candidate', 'version-proof'] : 'impact';
            $condition = 'packaging' === $jobName
                ? '${{ always() && !cancelled() && needs.version-proof.outputs.superseded != \'true\' }}'
                : '${{ always() && !cancelled() }}';
            self::assertTrue(
                $expectedNeeds === $job['needs'] && $condition === $job['if']
                    && str_contains($job['steps'][0]['run'], 'exit 1')
                    && '${{ needs.impact.result }}' === $job['steps'][0]['env']['FF_RESULT'],
                'A failed or missing impact decision must fail each required matrix context.',
            );
            foreach (array_slice($job['steps'], 2) as $step) {
                self::assertTrue(
                    str_contains($step['if'], "needs.impact.outputs.runtime == 'true'"),
                    'Every expensive matrix step must require the runtime scope: ' . $step['name'],
                );
            }
        }
        foreach ([['success', 'true', 0], ['success', 'false', 0], ['failure', 'false', 1],
            ['skipped', 'false', 1], ['success', '', 1], [
                'success',
                'anything',
                1,
            ]] as [$result, $runtime, $expected]) {
            $decision = new Process(['bash', '-c', $repositoryCi['jobs']['tests']['steps'][0]['run']], $root, [
                'FF_RESULT' => $result, 'FF_RUNTIME' => $runtime, 'FF_WINDOWS' => 'true', 'BASH_ENV' => false,
                'GITHUB_TOKEN' => false, 'GH_TOKEN' => false,
            ]);
            $decision->setTimeout(10);
            self::assertTrue(
                $expected === $decision->run(),
                'The actual required-check gate must reject incomplete scope.',
            );
        }
        foreach (['true' => 0, 'false' => 0, '' => 1, 'unknown' => 1] as $windows => $expected) {
            $decision = new Process(['bash', '-c', $repositoryCi['jobs']['tests']['steps'][0]['run']], $root, [
                'FF_RESULT' => 'success', 'FF_RUNTIME' => 'true', 'FF_WINDOWS' => $windows,
                'BASH_ENV' => false, 'GITHUB_TOKEN' => false, 'GH_TOKEN' => false,
            ]);
            $decision->setTimeout(10);
            self::assertSame($expected, $decision->run(), 'Windows scope must be explicit before a context can pass.');
        }
    }

    /** Checks platform coverage ownership and scope guards for all documentation steps. */
    public function testCoverageAndDocumentationRespectScope(): void
    {
        $repositoryCi = self::workflow('repository-ci');
        $repositoryDocumentation = self::workflow('repository-documentation');

        self::assertTrue(
            str_contains($repositoryCi['jobs']['coverage-report']['if'], "needs.impact.outputs.runtime == 'true'")
                && str_contains(
                    self::step($repositoryCi['jobs']['tests'], 'Run The Package Quality And Unit Coverage Gates')['if'],
                    "matrix.os == 'ubuntu-latest'",
                )
                && str_contains(
                    self::step($repositoryCi['jobs']['tests'], 'Test Unit Contracts On This Platform')['if'],
                    "matrix.os != 'ubuntu-latest'",
                ),
            'One Linux job owns quality and 100% coverage; every other platform still executes unit contracts.',
        );
        $documentationJob = $repositoryDocumentation['jobs']['documentation'];
        self::assertTrue(
            'impact' === $documentationJob['needs']
                && '${{ always() && !cancelled() }}' === $documentationJob['if']
                && str_contains($documentationJob['steps'][0]['run'], 'exit 1'),
            'Documentation must also reject failed or incomplete scope decisions.',
        );
        foreach (array_slice($documentationJob['steps'], 2) as $step) {
            self::assertTrue(
                "needs.impact.outputs.documentation == 'true'" === $step['if'],
                'Every documentation build step must require changed documentation inputs.',
            );
        }
    }
}
