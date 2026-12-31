<?php

declare(strict_types=1);

namespace FastForward\Changelog\Tests\Workflow;

use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Filesystem\Filesystem;

#[CoversNothing]
final class RepositoryWorkflowTest extends WorkflowGuardTestCase
{
    /** Checks the platform and coverage names used by branch protection and artifact lookup. */
    public function testCheckNamesStayStable(): void
    {
        $repositoryCi = self::workflow('repository-ci');

        self::assertTrue(
            'Repository: Tests' === $repositoryCi['name']
                && $repositoryCi['name'] === self::step(
                    $repositoryCi['jobs']['coverage-report'],
                    'Compare And Summarize Line Coverage',
                )['with']['artifact_download_workflow_names'],
            'Coverage must resolve artifacts from the renamed repository CI workflow.',
        );
        self::assertTrue(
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
    }

    /** Checks event filters, exact-head ownership and read-only permissions for contributions. */
    public function testContributionAndPublicationUseSeparateEvents(): void
    {
        $lifecycle = self::workflow('changelog');
        $repository = self::workflow('repository-changelog');

        self::assertTrue(
            [
                'pull_request' => [
                    'branches' => ['main'],
                    'types' => ['opened', 'synchronize', 'reopened', 'ready_for_review', 'labeled', 'unlabeled'],
                ],
                'pull_request_target' => ['branches' => ['main'], 'types' => [
                    'opened',
                    'synchronize',
                    'reopened',
                    'closed',
                ]],
                'push' => ['branches' => ['main']],
            ] === array_diff_key($repository['on'], ['workflow_dispatch' => true])
                && ['dependabot-pull-request', 'dependabot-head-sha']
                    === array_keys($repository['on']['workflow_dispatch']['inputs'] ?? []),
            'The internal caller preserves contribution/publication events and limits manual recovery inputs.',
        );
        $repositoryCheck = $repository['jobs']['check'];
        $repositoryLifecycle = $repository['jobs']['changelog'];
        self::assertTrue(
            'Repository: Changelog' === $repository['name']
                && 'Check Contribution' === $repositoryCheck['name']
                && 'Check Changelog' === self::workflow('changelog-check')['jobs']['changelog']['name']
                && './.github/workflows/changelog-check.yml' === $repositoryCheck['uses']
                && "github.event_name == 'pull_request'" === $repositoryCheck['if']
                && ['contents' => 'read', 'pull-requests' => 'read', 'issues' => 'read'] === $repositoryCheck['permissions']
                && ! isset($repositoryCheck['secrets']),
            'The PR route must preserve its exact required context, read-only token and direct modular call without secrets.',
        );
        self::assertTrue(
            './.github/workflows/changelog.yml' === $repositoryLifecycle['uses']
                && str_contains($repositoryLifecycle['if'], "github.event_name == 'pull_request_target'")
                && '${{ fromJSON(format(\'{0}\', inputs.dependabot-pull-request || 0)) }}' === $repositoryLifecycle['with']['dependabot-pull-request']
                && false === $repositoryLifecycle['with']['prepare-release']
                && true === $repositoryLifecycle['with']['publish']
                && 'main' === $repositoryLifecycle['with']['base-branch']
                && '${{ vars.CHANGELOG_AUTOMATION_ACTOR || \'github-actions[bot]\' }}'
                    === $repositoryLifecycle['with']['automation-actor'],
            'Trusted PR events use the local facade; qualified main uses the existing immutable-base native preparation action.',
        );
        self::assertTrue(
            ! isset($repository['concurrency']) && ! isset($repositoryLifecycle['concurrency'])
                && ! isset($lifecycle['concurrency'])
                && 'check-changelog-${{ github.repository }}-${{ github.event.pull_request.number }}'
                    === $repositoryCheck['concurrency']['group']
                && true === $repositoryCheck['concurrency']['cancel-in-progress'],
            'Only the read-only check caller may hold a cancellation lock; trusted facade calls must delegate their locks.',
        );
    }

    /** Follow the qualified artifact and optional preview snapshot through one signed write. */
    public function testVersionWriterUsesTheQualifiedMainBuild(): void
    {
        $jobs = self::workflow('repository-changelog')['jobs'];
        $ci = self::workflow('repository-ci');
        self::assertArrayNotHasKey('qualify-version', $jobs);
        self::assertArrayNotHasKey('refresh-version', $jobs);
        self::assertSame('./.github/workflows/repository-ci.yml', $jobs['quality']['uses']);
        self::assertSame('boolean', $ci['on']['workflow_call']['inputs']['prepare-version']['type']);
        self::assertFalse($ci['on']['workflow_call']['inputs']['prepare-version']['default']);
        $outputs = $ci['on']['workflow_call']['outputs'];
        self::assertSame('${{ jobs.compiled.outputs.artifact }}', $outputs['artifact']['value']);
        self::assertSame('${{ needs.candidate.outputs.artifact }}', $ci['jobs']['compiled']['outputs']['artifact']);
        foreach (['pull-request', 'head-sha', 'maintenance'] as $key) {
            self::assertSame('${{ jobs.phar-build.outputs.' . $key . ' }}', $outputs[$key]['value']);
            self::assertStringContainsString('steps.plan.outputs.' . $key, $ci['jobs']['phar-build']['outputs'][$key]);
        }
        self::assertArrayNotHasKey('prepare-version', $ci['on']['workflow_dispatch']['inputs']);
        self::assertSame('${{ github.ref == \'refs/heads/main\' }}', $jobs['quality']['with']['prepare-version']);

        $version = $jobs['version'];
        self::assertSame('quality', $version['needs']);
        self::assertStringContainsString("needs.quality.outputs.artifact != ''", $version['if']);
        self::assertSame('changelog-${{ github.repository }}-main', $version['concurrency']['group']);
        self::assertFalse($version['concurrency']['cancel-in-progress']);
        $steps = $version['steps'];
        self::assertSame('base', $steps[0]['id']);
        foreach (array_slice($steps, 1) as $step) {
            self::assertSame("steps.base.outputs.current == 'true'", $step['if']);
        }
        $downloads = array_filter($steps, static fn(array $step): bool => str_starts_with(
            $step['uses'] ?? '',
            'actions/download-artifact@',
        ));
        self::assertCount(1, $downloads);
        self::assertSame('${{ needs.quality.outputs.artifact }}', reset($downloads)['with']['artifact-ids']);
        $stage = self::step($version, 'Stage the qualified executable as data');
        self::assertSame('${{ needs.quality.outputs.maintenance }}', $stage['env']['FF_MAINTENANCE']);
        $native = self::step($version, 'Prepare the signed version PR');
        self::assertSame('${{ needs.quality.outputs.pull-request }}', $native['env']['FF_PR']);
        self::assertSame('${{ needs.quality.outputs.head-sha }}', $native['env']['FF_HEAD']);
        $scripts = implode("\n", array_column($steps, 'run'));
        self::assertSame(1, substr_count($scripts, 'php bin/changelog github version'));
        self::assertStringContainsString('--generated-files=', $native['run']);
        self::assertSame('${{ needs.version.outputs.head-sha }}', $jobs['feedback']['with']['head-sha']);
        self::assertSame('${{ github.sha }}', $jobs['feedback']['with']['base-sha']);
    }

    /** The current source must still match the qualified commit after acquiring the release lock. */
    public function testWriterRejectsASupersededOrInvalidMain(): void
    {
        $version = self::workflow('repository-changelog')['jobs']['version'];
        $check = self::step($version, 'Skip a qualification superseded by a newer main');
        $directory = $this->workspace();
        (new Filesystem())->dumpFile($directory . '/daemon-mock', 'gh() { echo "$FF_CURRENT_BASE"; }');
        $base = str_repeat('b', 40);
        $environment = [
            'GH_REPO' => 'fixture/consumer',
            'QUALIFIED_BASE' => $base,
            'GITHUB_STEP_SUMMARY' => $directory . '/summary',
        ];
        $run = "set -e\n" . $check['run'];
        foreach ([$base => 'current=true', str_repeat('c', 40) => 'current=false', 'bad' => ''] as $sha => $expected) {
            $status = '' === $expected ? 1 : 0;
            $output = self::guard($run, $directory, [...$environment, 'FF_CURRENT_BASE' => $sha], $status);
            self::assertSame($expected, trim($output));
        }
    }

    /** The writer may replace a tracked executable only with the downloaded regular file. */
    public function testStagingPreservesExecutableModeAndRejectsLinks(): void
    {
        $version = self::workflow('repository-changelog')['jobs']['version'];
        $stage = self::step($version, 'Stage the qualified executable as data');
        self::assertSame('${{ needs.quality.outputs.maintenance }}', $stage['env']['FF_MAINTENANCE']);
        $directory = $this->workspace();
        $filesystem = new Filesystem();
        $filesystem->dumpFile($directory . '/daemon-mock', <<<'BASH'
            git() {
              [[ "$*" == 'ls-tree HEAD -- dist/changelog' ]] || return 71
              printf '%s blob abc\tdist/changelog\n' "$FF_MODE"
            }
            BASH);
        $tracked = $directory . '/dist/changelog';
        $candidate = $directory . '/phar/changelog';
        $filesystem->dumpFile($tracked, 'prior');
        $filesystem->dumpFile($candidate, 'qualified');
        $environment = ['RUNNER_TEMP' => $directory, 'FF_MODE' => '100755', 'FF_MAINTENANCE' => 'false'];
        $maintenance = [...$environment, 'FF_MAINTENANCE' => 'true'];
        self::guard($stage['run'], $directory, [...$environment, 'FF_MAINTENANCE' => ''], 1);
        self::guard($stage['run'], $directory, [...$environment, 'FF_MODE' => '100644'], 1);
        self::guard($stage['run'], $directory, $maintenance, 1);
        self::assertStringEqualsFile($tracked, 'prior');
        self::guard($stage['run'], $directory, $environment, 0);
        self::assertStringEqualsFile($tracked, 'qualified');
        self::assertTrue(is_executable($tracked));
        self::guard($stage['run'], $directory, $maintenance, 0);
        $filesystem->rename($candidate, $directory . '/other');
        $filesystem->symlink($directory . '/other', $candidate);
        self::guard($stage['run'], $directory, $environment, 1);
    }

    /** Checks that versioning and publication share a lock independent of feedback and fragments. */
    public function testMutationLocksKeepReleaseOperationsTogether(): void
    {
        $feedback = self::workflow('changelog-pr-status');

        $versionLock = self::workflow('changelog-version')['jobs']['changelog']['concurrency'];
        $publicationLock = self::workflow('changelog-publish')['jobs']['changelog']['concurrency'];
        self::assertTrue(
            $versionLock === $publicationLock
                && 'changelog-${{ inputs.repository || github.repository }}-${{ inputs.base-branch }}' === $versionLock['group']
                && false === $versionLock['cancel-in-progress'],
            'Preparation and publication must serialize only at the shared module lock without cancelling each other.',
        );
        self::assertTrue(
            'changelog-dependabot-${{ inputs.repository || github.repository }}-${{ inputs.pull-request }}'
                === self::workflow('changelog-dependabot')['jobs']['changelog']['concurrency']['group']
                && 'changelog-feedback-${{ github.repository }}-${{ inputs.pull-request }}' === $feedback['concurrency']['group'],
            'Fragment and feedback operations must keep separate lock namespaces from the approved release transaction.',
        );
    }

    /** Checks the read-only documentation job and the preview artifact it uploads. */
    public function testDocumentationBuildsTheCheckedOutRevision(): void
    {
        $repositoryDocumentation = self::workflow('repository-documentation');

        self::assertTrue(
            'Repository: Documentation' === $repositoryDocumentation['name']
                && ['contents' => 'read'] === $repositoryDocumentation['permissions']
                && ['pull_request', 'push', 'workflow_dispatch'] === array_keys($repositoryDocumentation['on'])
                && ['main'] === $repositoryDocumentation['on']['push']['branches']
                && ['impact', 'documentation'] === array_keys($repositoryDocumentation['jobs']),
            'Documentation must build repository sources with read-only permissions and no publication job.',
        );
        $documentation = $repositoryDocumentation['jobs']['documentation'];
        self::assertTrue(
            'ubuntu-latest' === $documentation['runs-on']
                && ! isset($documentation['permissions'])
                && ! isset($documentation['secrets'])
                && false === self::step($documentation, 'Check Out Repository')['with']['persist-credentials']
                && 'composer --no-plugins docs:build' === self::step(
                    $documentation,
                    'Build Guides And PHP API Reference',
                )['run'],
            'The documentation runner must build the checked-out revision without persisted repository credentials.',
        );
        $documentationArtifact = self::step($documentation, 'Upload Documentation Preview');
        self::assertTrue(
            1 === preg_match(
                '~\Aactions/upload-artifact@v(?:0|[1-9][0-9]*)(?:\.(?:0|[1-9][0-9]*)){2}\z~',
                $documentationArtifact['uses'],
            )
                && '.build/docs' === $documentationArtifact['with']['path']
                && 'error' === $documentationArtifact['with']['if-no-files-found']
                && 14 === $documentationArtifact['with']['retention-days']
                && str_contains(
                    self::step($documentation, 'Require Rendered Guides And API')['run'],
                    'test -s .build/docs/namespaces/fastforward-changelog.html',
                ),
            'Documentation must require actual rendered output and upload that site as an artifact.',
        );
    }

    /** Runs the actual shell gate with missing, empty and populated guide and API pages. */
    public function testDocumentationRequiresRenderedGuidesAndApi(): void
    {
        $repositoryDocumentation = self::workflow('repository-documentation');
        $documentation = $repositoryDocumentation['jobs']['documentation'];
        $filesystem = new Filesystem();
        $directory = $this->workspace();

        // GitHub's default Bash runner stops at the first failing output check.
        $documentationGuard = "set -e\n" . self::step($documentation, 'Require Rendered Guides And API')['run'];
        self::guard($documentationGuard, $directory, [], 1);

        foreach (['index.html', 'adoption.html'] as $page) {
            $filesystem->dumpFile($directory . '/.build/docs/' . $page, '<html>Fixture guide.</html>');
            self::guard($documentationGuard, $directory, [], 1);
        }

        $apiPage = $directory . '/.build/docs/namespaces/fastforward-changelog.html';
        $filesystem->dumpFile($apiPage, '');
        self::guard($documentationGuard, $directory, [], 1);
        $filesystem->dumpFile($apiPage, '<html>Fixture namespace reference.</html>');
        self::guard($documentationGuard, $directory, [], 0);
    }

    /** Checks the smoke job uses the local compiled runtime on the contributor revision. */
    public function testActionSmokeRunsOnlyForPullRequests(): void
    {
        $actionWorkflow = self::workflow('repository-action');
        $composite = $actionWorkflow['jobs']['composite-action'];
        self::assertTrue(
            ['pull_request'] === array_keys($actionWorkflow['on'])
                && ['contents' => 'read'] === $actionWorkflow['permissions']
                && '${{ github.event.pull_request.head.sha }}' === $composite['steps'][0]['with']['ref']
                && false === $composite['steps'][0]['with']['persist-credentials']
                && './.github/actions/history' === self::step(
                    $composite, 'Verify Composite Action Invocation And Runner Outputs',
                )['uses']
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
            self::assertTrue(
                $eligible === array_key_exists($event, $actionWorkflow['on']),
                'Only a pull request may trigger the local Action smoke.',
            );
        }
    }
}
