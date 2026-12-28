<?php

declare(strict_types=1);

namespace FastForward\Changelog\Tests\Workflow;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

#[CoversNothing]
final class LifecycleWorkflowTest extends WorkflowGuardTestCase
{
    /** Evaluates all job selectors on each supported event and rejected branch. */
    #[DataProvider('lifecycleEvents')]
    public function testLifecycleRoutesEachEventToTheExpectedJobs(array $overrides, array $eligibleJobs): void
    {
        $lifecycle = self::workflow('changelog');
        $directory = $this->workspace();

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
        $snapshot = array_replace_recursive($lifecycleSnapshot, $overrides);
        foreach (['check', 'dependabot', 'feedback', 'version', 'validate-version', 'publish', 'report'] as $jobName) {
            $evaluated = self::script(self::CONDITION, $directory, [
                'FF_FEEDBACK_CONTEXT' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                'FF_FEEDBACK_CONDITION' => $lifecycle['jobs'][$jobName]['if'],
            ], [], 0);
            self::assertSame(
                ['eligible' => in_array($jobName, $eligibleJobs, true)],
                $evaluated['outputs'],
                'Lifecycle event routing regressed for ' . $jobName,
            );
        }
    }

    /** Pairs event overrides with the exact set of jobs allowed to run. */
    public static function lifecycleEvents(): array
    {
        return [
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
        ];
    }

    /** Checks successful, skipped, invalid and failed lifecycle reports with synthetic step summaries. */
    public function testSummaryReportsOutcomesWithoutChangingThem(): void
    {
        $lifecycle = self::workflow('changelog');

        $report = $lifecycle['jobs']['report'];
        self::assertTrue(
            ['version', 'publish'] === $report['needs']
                && str_contains($report['if'], '!cancelled()')
                && [] === $report['permissions']
                && '${{ fromJSON(inputs.runs-on) }}' === $report['runs-on'],
            'The lifecycle report must observe both stages even after failure or skips without requesting API permissions.',
        );
        $summaryStep = self::step($report, 'Summarize The Lifecycle Without Changing Its Outcome');
        self::assertTrue(
            '${{ inputs.prepare-release }}' === $summaryStep['env']['FF_PREPARATION_ENABLED'],
            'The visible summary must receive the configured preparation setting.',
        );
        $summaryDirectory = $this->workspace();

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
            self::assertTrue(
                str_contains($summary, $expectedText),
                'The visible summary lost its explicit lifecycle explanation.',
            );
            self::assertTrue(
                str_contains($summary, '| Prepare version PR | ' . $preparation),
                'Preparation and publication must be reported separately.',
            );
            self::assertTrue(
                '' === $annotation || str_contains($process->getOutput(), $annotation),
                'Explicitly disabled or failed publication needs a visible annotation.',
            );
            self::assertTrue(
                'true' !== $dryRun || ! str_contains($process->getOutput(), '::warning::'),
                'Preview mode must not claim publication was missed.',
            );
            self::assertTrue(
                'false' !== $prepareEnabled || (! str_contains($summary, 'Preparation creates a reviewable PR')
                    && ! str_contains($summary, 'Merging a version PR updates')
                    && ! str_contains($summary, 'Reported version PR:')
                    && ! str_contains($process->getOutput(), '::warning::')),
                'Disabled preparation must not imply a version PR was created or warn about its missing publication.',
            );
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
            self::assertTrue(
                1 === $process->run() && ! is_file($invalidSummary),
                'Invalid context must not render an invented lifecycle outcome.',
            );
        }
    }
}
