<?php

declare(strict_types=1);

namespace FastForward\Changelog\Tests\Workflow;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

#[CoversNothing]
final class QualifiedPharTest extends TestCase
{
    private const string MISSING = 'No qualified PHAR artifact for the verified main revision.';

    /** Automatic checks use the newest qualified run, even with later unrelated recovery attempts. */
    #[TestWith([[], '102'], name: 'newest qualified push')]
    #[TestWith([['run' => ['status' => 'in_progress', 'conclusion' => null]], '102'], name: 'producer still active')]
    #[TestWith([['run' => ['event' => 'workflow_dispatch']], '102'], name: 'manual main producer')]
    #[TestWith([['run' => ['conclusion' => 'cancelled']], '101'], name: 'later run cancelled')]
    #[TestWith([['artifact' => ['name' => 'coverage']], '101'], name: 'later run without a build')]
    #[TestWith([['job' => ['conclusion' => 'failure']], '101'], name: 'later run failed qualification')]
    public function testAutomaticSelection(array $changes, string $run): void
    {
        self::assertSame(
            ['artifact' => '101' === $run ? '41' : '42', 'run' => $run],
            self::select($changes),
        );
    }

    /** Explicit validation must use exactly the requested artifact, even when a newer one exists. */
    public function testExplicitSelection(): void
    {
        self::assertSame(['artifact' => '41', 'run' => '101'], self::select([], 'workflow_dispatch', '41'));
        self::assertSame(['error' => self::MISSING], self::select([], 'workflow_dispatch', '99'));
    }

    /** A retry may reuse a qualified artifact only from its own successful original attempt. */
    public function testPartialRerunChecksTheOriginalAttempt(): void
    {
        $retry = ['run' => ['run_attempt' => 2]];
        self::assertSame(['artifact' => '42', 'run' => '102'], self::select($retry));
        $retry['original'] = ['conclusion' => 'failure'];
        self::assertSame(['error' => self::MISSING], self::select($retry, 'workflow_dispatch', '42'));
    }

    /** Invalid event and artifact inputs cannot authorize a download. */
    #[TestWith(['workflow_dispatch', ''])]
    #[TestWith(['workflow_dispatch', '042'])]
    #[TestWith(['workflow_dispatch', '9007199254740993'])]
    #[TestWith(['workflow_dispatch', '42; echo'])]
    #[TestWith(['pull_request', '42'])]
    #[TestWith(['push', ''])]
    public function testInvalidInput(string $event, string $requested): void
    {
        self::assertSame(
            ['error' => 'Invalid PHAR qualification context.'],
            self::select([], $event, $requested),
        );
    }

    /** Incorrect provenance cannot authorize a download or silently select the other valid artifact. */
    #[TestWith([['run' => ['path' => '.github/workflows/other.yml']]])]
    #[TestWith([['run' => ['event' => 'pull_request']]])]
    #[TestWith([['run' => ['head_branch' => 'other']]])]
    #[TestWith([['run' => ['head_sha' => 'stale']]])]
    #[TestWith([['run' => ['head_repository' => ['id' => 1, 'full_name' => 'fork/changelog']]]])]
    #[TestWith([['run' => ['repository' => ['id' => 2, 'full_name' => 'php-fast-forward/changelog']]]])]
    #[TestWith([['run' => ['conclusion' => 'failure']]])]
    #[TestWith([['run' => ['conclusion' => 'cancelled']]])]
    #[TestWith([['artifact' => ['expired' => true]]])]
    #[TestWith([['artifact' => ['name' => 'changelog-build-stale-1']]])]
    #[TestWith([['origin' => ['head_sha' => 'stale']]])]
    #[TestWith([['origin' => ['head_branch' => 'other']]])]
    #[TestWith([['origin' => ['head_repository_id' => 2]]])]
    #[TestWith([['origin' => ['repository_id' => 2]]])]
    #[TestWith([['origin' => ['id' => 101]]])]
    #[TestWith([['job' => ['run_id' => 101]]])]
    #[TestWith([['job' => ['run_attempt' => 2]]])]
    #[TestWith([['job' => ['name' => 'Compiled CLI Matches Qualified Source']]])]
    #[TestWith([['job' => ['head_sha' => 'stale']]])]
    #[TestWith([['job' => ['status' => 'in_progress']]])]
    #[TestWith([['job' => ['conclusion' => 'skipped']]])]
    public function testRejectsUnqualifiedEvidence(array $changes): void
    {
        self::assertSame(['error' => self::MISSING], self::select($changes, 'workflow_dispatch', '42'));
    }

    /** Ambiguous or unavailable evidence stops discovery before either output is emitted. */
    #[TestWith(['artifact', 'Ambiguous PHAR artifacts for the same build attempt.'])]
    #[TestWith(['job', 'Ambiguous PHAR qualification jobs.'])]
    #[TestWith(['api', 'Synthetic API failure.'])]
    public function testAmbiguousOrMissingEvidence(string $problem, string $error): void
    {
        self::assertSame(['error' => $error], self::select(['problem' => $problem]));
    }

    /** Executes the actual selector against a local GitHub SDK double and captures even partial outputs. */
    private static function select(array $changes, string $event = 'pull_request', string $requested = ''): array
    {
        $harness = <<<'JS'
        const assert = require('node:assert/strict');
        const select = require('./.github/scripts/qualified-phar.cjs');
        const [changes, eventName] = JSON.parse(process.argv[1]);
        const repo = { owner: 'php-fast-forward', repo: 'changelog' };
        const repository = { id: 1, full_name: 'php-fast-forward/changelog' };
        const context = { repo, eventName, payload: { repository } };
        const base = 'a'.repeat(40);
        const revision = { head_branch: 'main', head_sha: base };
        const run = {
          ...revision, repository, head_repository: repository, path: '.github/workflows/repository-changelog.yml',
          event: 'push', run_attempt: 1, status: 'completed', conclusion: 'success',
        };
        const actions = {
          listWorkflowRuns: 'runs',
          listWorkflowRunArtifacts: 'artifacts',
          listJobsForWorkflowRunAttempt: 'jobs',
          async getWorkflowRunAttempt(query) {
            assert.deepEqual(query, { ...repo, run_id: 102, attempt_number: 1 });
            return { data: { ...run, id: 102, ...changes.original } };
          },
        };
        const github = { rest: { actions }, async paginate(endpoint, query) {
          const page = { ...repo, per_page: 100 };
          if (endpoint === 'runs') {
            assert.deepEqual(query, { ...page, workflow_id: 'repository-changelog.yml', branch: 'main', head_sha: base });
            return [{ ...run, id: 101 }, { ...run, id: 102, ...changes.run }];
          }
          const id = query.run_id;
          const current = id === 102 ? changes : {};
          if (endpoint === 'artifacts') {
            assert.deepEqual(query, { ...page, run_id: id });
            const artifact = {
              id: id === 102 ? 42 : 41, name: 'changelog-build-' + base + '-1', expired: false,
              workflow_run: { ...revision, id, repository_id: 1, head_repository_id: 1, ...current.origin },
              ...current.artifact,
            };
            return current.problem === 'artifact' ? [artifact, { ...artifact, id: 43 }] : [artifact];
          }
          assert.equal(endpoint, 'jobs');
          assert.deepEqual(query, { ...page, run_id: id, attempt_number: 1 });
          if (current.problem === 'api') throw new Error('Synthetic API failure.');
          const job = {
            run_id: id, run_attempt: 1, head_sha: base, name: 'quality / Compiled CLI Matches Qualified Source',
            status: 'completed', conclusion: 'success', ...current.job,
          };
          return current.problem === 'job' ? [job, job] : [job];
        }};
        const outputs = {};
        const core = { setOutput: (key, value) => { outputs[key] = value; } };
        select({ github, context, core })
          .catch(error => { outputs.error = error.message; })
          .finally(() => console.log(JSON.stringify(outputs)));
        JS;
        $process = new Process([
            'node', '-e', $harness, json_encode([$changes, $event], JSON_THROW_ON_ERROR),
        ], dirname(__DIR__, 2), [
            'FF_BASE' => str_repeat('a', 40), 'FF_ARTIFACT' => $requested,
            'GH_TOKEN' => false, 'GITHUB_TOKEN' => false, 'GH_HOST' => false,
        ]);
        $process->setTimeout(10);
        $process->mustRun();

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }
}
