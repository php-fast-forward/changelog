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
        $repositoryCi = self::workflow('repository-ci');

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
        $nativeVersion = self::step($repository['jobs']['version'], 'Prepare the signed version PR without compiling');
        self::assertTrue(
            '${{ jobs.compiled.outputs.artifact }}' === $repositoryCi['on']['workflow_call']['outputs']['artifact']['value']
                && '${{ needs.candidate.outputs.artifact }}' === $repositoryCi['jobs']['compiled']['outputs']['artifact']
                && str_contains($nativeVersion['run'], 'php bin/changelog github version')
                && str_contains($nativeVersion['run'], '--generated-files=')
                && str_contains($nativeVersion['if'], "steps.existing.outputs.reused != 'true'")
                && str_contains(
                    $repository['jobs']['version']['outputs']['head-sha'],
                    'steps.existing.outputs.head-sha',
                )
                && str_contains(
                    self::step(
                        $repository['jobs']['refresh-version'],
                        'Refresh the same signed version transaction',
                    )['run'],
                    '--pull-request="$FF_PR" --expected-head-sha="$FF_HEAD"',
                )
                && 'version' === $repository['jobs']['qualify-version']['needs']
                && ['version', 'qualify-version'] === $repository['jobs']['refresh-version']['needs']
                && '${{ needs.refresh-version.outputs.head-sha }}' === $repository['jobs']['feedback']['with']['head-sha']
                && '${{ github.sha }}' === $repository['jobs']['feedback']['with']['base-sha'],
            'Only a signed managed PR may enter qualification; the native writer retains generated-file ownership and final-head feedback.',
        );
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
                && str_contains(
                    $repositoryLifecycle['if'],
                    'inputs.dependabot-pull-request || inputs.dependabot-head-sha',
                )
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
        $repositoryCi = self::workflow('repository-ci');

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
            self::assertTrue(
                $eligible === array_key_exists($event, $actionWorkflow['on']),
                'Only a pull request may trigger the local Action smoke.',
            );
        }
    }
}
