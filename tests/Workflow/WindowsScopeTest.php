<?php

declare(strict_types=1);

namespace FastForward\Changelog\Tests\Workflow;

use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
final class WindowsScopeTest extends WorkflowGuardTestCase
{
    /** Preserves each named Windows context while allocating Windows only for proven platform validation. */
    public function testPlatformSelectionAndNoOpSteps(): void
    {
        $workflow = self::workflow('repository-ci');
        $job = $workflow['jobs']['tests'];
        $directory = $this->workspace();
        $conditions = str_replace('github|inputs|needs|steps', 'github|inputs|needs|steps|matrix', self::CONDITION);
        $expressions = str_replace('github|inputs', 'github|inputs|needs|matrix', self::TYPED_INPUT);
        $windows = array_values(array_filter(
            $job['strategy']['matrix']['include'],
            static fn(array $entry): bool => 'windows-latest' === $entry['os'],
        ));
        self::assertSame([
            'Windows Integration (references)', 'Windows Integration (stacked references)',
            'Windows Integration (provenance)', 'Windows Integration (publication)',
        ], array_column($windows, 'check'));
        self::assertSame('${{ matrix.check }}', $job['name']);

        foreach (['windows-latest', 'ubuntu-latest'] as $platform) {
            foreach (['true', 'false'] as $runtime) {
                foreach (['true', 'false'] as $required) {
                    $context = ['needs' => ['impact' => ['outputs' => ['runtime' => $runtime, 'windows' => $required]]],
                        'matrix' => ['os' => $platform, 'php' => '8.5'], 'github' => ['event_name' => 'pull_request']];
                    $runner = self::script($expressions, $directory, [
                        'FF_TYPED_CONTEXT' => json_encode($context, JSON_THROW_ON_ERROR),
                        'FF_TYPED_EXPRESSION' => trim(substr($job['runs-on'], 3, -2)),
                    ], [], 0);
                    self::assertSame(
                        ['value' => 'windows-latest' === $platform && 'false' === $required ? 'ubuntu-latest' : $platform],
                        $runner['outputs'],
                    );
                    foreach (['Check Out Repository', 'Verify Platform Source', 'Set Up PHP', 'Isolate Composer State',
                        'Validate Composer Metadata', 'Install Development Dependencies', 'Smoke Test The CLI',
                        'Prepare Integration Diagnostics Directory', 'Test Integration Contracts In Disposable Git Repositories'] as $name) {
                        $step = self::step($job, $name);
                        $result = self::script($conditions, $directory, [
                            'FF_FEEDBACK_CONTEXT' => json_encode($context, JSON_THROW_ON_ERROR),
                            'FF_FEEDBACK_CONDITION' => $step['if'],
                        ], [], 0);
                        self::assertSame(
                            ['eligible' => 'true' === $runtime && ('windows-latest' !== $platform || 'true' === $required)],
                            $result['outputs'],
                            $name . ' must not execute in a Windows no-op context.',
                        );
                    }
                }
            }
        }
        $explanation = self::step($job, 'Explain The Windows Validation Scope');
        self::assertStringContainsString('No Windows tests ran', $explanation['run']);
        self::assertSame('tests', $workflow['jobs']['windows']['needs']);
        self::assertStringContainsString('success', $workflow['jobs']['windows']['steps'][0]['run']);
    }

    /** Only a verified PR merge can change the event checkout before platform tests run. */
    public function testPlatformCheckoutUsesOnlyTheEventSource(): void
    {
        $job = self::workflow('repository-ci')['jobs']['tests'];
        $checkout = self::step($job, 'Check Out Repository');
        $verify = self::step($job, 'Verify Platform Source');
        self::assertSame('${{ github.sha }}', $checkout['with']['ref']);
        self::assertFalse($checkout['with']['persist-credentials']);
        self::assertSame('${{ github.event.pull_request.head.sha }}', $verify['env']['FF_PR_HEAD']);
        self::assertSame('none', $verify['env']['GIT_ALLOW_PROTOCOL']);
        self::assertSame(
            [$checkout, $verify, self::step($job, 'Set Up PHP')],
            array_slice($job['steps'], array_search($checkout, $job['steps'], true), 3),
        );

        $directory = $this->workspace();
        $local = ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_ALLOW_PROTOCOL' => 'file'];
        $snapshot = self::guard(<<<'BASH'
            set -euo pipefail
            git init -q -b main source
            cd source
            git config user.name Fixture
            git config user.email fixture@example.org
            git commit --allow-empty -qm shared
            git checkout -qb feature
            git commit --allow-empty -qm contribution
            git checkout -q main
            touch main-only
            git add main-only
            git commit -qm base
            git merge -q --no-ff -m event feature
            git rev-parse HEAD HEAD^1 HEAD^2 > "$GITHUB_OUTPUT"
            BASH, $directory, $local, 0);
        [$merge, $base, $head] = explode("\n", trim($snapshot));

        foreach (['pull_request' => 2, 'push' => 1, 'workflow_dispatch' => 1] as $event => $depth) {
            $result = self::script(self::TYPED_INPUT, $directory, [
                'FF_TYPED_CONTEXT' => json_encode(['github' => ['event_name' => $event]], JSON_THROW_ON_ERROR),
                'FF_TYPED_EXPRESSION' => trim(substr($checkout['with']['fetch-depth'], 3, -2)),
            ], [], 0);
            self::assertSame(['value' => $depth], $result['outputs']);
            self::guard(<<<'BASH'
                set -euo pipefail
                git clone -q --no-local --depth="$DEPTH" source "$EVENT"
                git -C "$EVENT" checkout -q --detach
                BASH, $directory, $local + ['DEPTH' => (string) $depth, 'EVENT' => $event], 0);
            $project = $directory . '/' . $event;
            $env = $verify['env'] + $local + ['GITHUB_SHA' => $merge, 'GITHUB_EVENT_NAME' => $event];
            if ('pull_request' === $event) {
                self::guard($verify['run'], $project, ['FF_PR_HEAD' => $base] + $env, 1);
                self::guard($verify['run'], $project, ['FF_PR_HEAD' => $head, 'GITHUB_SHA' => $base] + $env, 1);
            }
            self::guard($verify['run'], $project, ['FF_PR_HEAD' => $head] + $env, 0);
            self::assertSame(
                'pull_request' === $event ? $head : $merge,
                trim(file_get_contents($project . '/.git/HEAD')),
            );
            self::assertSame('pull_request' !== $event, is_file($project . '/main-only'));
        }
    }
}
