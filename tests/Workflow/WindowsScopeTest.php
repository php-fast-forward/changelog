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
                    foreach (['Check Out Pull Request Source', 'Set Up PHP', 'Isolate Composer State',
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

    /** Executes only the event-bound revision; managed dispatch still proves that it equals the approved head. */
    public function testPlatformCheckoutUsesOnlyTheEventSource(): void
    {
        $job = self::workflow('repository-ci')['jobs']['tests'];
        $directory = $this->workspace();
        $head = str_repeat('a', 40);
        $selected = str_repeat('b', 40);
        $conditions = str_replace('github|inputs|needs|steps', 'github|inputs|needs|steps|matrix', self::CONDITION);
        foreach (['pull_request', 'push', 'workflow_dispatch'] as $event) {
            foreach (['true', 'false'] as $required) {
                $context = ['github' => ['event_name' => $event, 'sha' => $selected,
                    'event' => ['pull_request' => ['head' => ['sha' => $head]]]],
                    'inputs' => ['version-head' => str_repeat('c', 40)],
                    'needs' => ['impact' => ['outputs' => ['runtime' => 'true', 'windows' => $required]]],
                    'matrix' => ['os' => 'windows-latest']];
                $active = 0;
                foreach (['Check Out Pull Request Source' => $head, 'Check Out Repository' => $selected] as $name => $expected) {
                    $checkout = self::step($job, $name);
                    $result = self::script(self::TYPED_INPUT, $directory, [
                        'FF_TYPED_CONTEXT' => json_encode($context, JSON_THROW_ON_ERROR),
                        'FF_TYPED_EXPRESSION' => trim(substr($checkout['with']['ref'], 3, -2)),
                    ], [], 0);
                    self::assertSame(['value' => $expected], $result['outputs']);
                    $result = self::script($conditions, $directory, [
                        'FF_FEEDBACK_CONTEXT' => json_encode($context, JSON_THROW_ON_ERROR),
                        'FF_FEEDBACK_CONDITION' => $checkout['if'],
                    ], [], 0);
                    $eligible = 'true' === $required && (('pull_request' === $event) === ('Check Out Pull Request Source' === $name));
                    self::assertSame(['eligible' => $eligible], $result['outputs']);
                    $active += (int) $result['outputs']['eligible'];
                    self::assertFalse($checkout['with']['persist-credentials']);
                }
                self::assertSame('true' === $required ? 1 : 0, $active);
            }
        }
    }
}
