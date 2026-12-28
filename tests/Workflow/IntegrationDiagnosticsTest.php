<?php

declare(strict_types=1);

namespace FastForward\Changelog\Tests\Workflow;

use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Process\Process;

#[CoversNothing]
final class IntegrationDiagnosticsTest extends WorkflowGuardTestCase
{
    /** Uses actual CI arguments with disposable failing and interrupted PHPUnit fixtures. */
    public function testInterruptedRunsRetainFailuresAndActiveTestIdentity(): void
    {
        $root = dirname(__DIR__, 2);
        $job = self::workflow('repository-ci')['jobs']['tests'];
        $step = self::step($job, 'Test Integration Contracts In Disposable Git Repositories');
        $prepare = self::step($job, 'Prepare Integration Diagnostics Directory');
        $upload = self::step($job, 'Preserve Windows Integration Diagnostics');
        self::assertTrue(
            str_contains($step['run'], '--testsuite integration --no-coverage')
                && str_contains($step['run'], '--log-junit .build/integration.xml')
                && str_contains($step['run'], '--log-events-text .build/integration-events.log --debug')
                && ! ($step['continue-on-error'] ?? false),
            'Every platform must run all integration contracts with live diagnostics and retain failures.',
        );
        self::assertTrue(
            str_contains($upload['if'], 'always()')
                && str_contains($upload['if'], "matrix.os == 'windows-latest'")
                && [
                    '.build/integration.xml',
                    '.build/integration-events.log',
                    '.build/integration-progress.log',
                ] === preg_split(
                    '/\s+/',
                    trim($upload['with']['path']),
                ),
            'Windows must preserve final timings, incremental events and isolated test identity after interruption.',
        );
        $directory = $this->workspace();
        $setup = new Process(['bash', '-c', $prepare['run']], $directory, [
            'GITHUB_TOKEN' => false, 'GH_TOKEN' => false, 'BASH_ENV' => false,
        ]);
        $setup->setTimeout(10);
        self::assertTrue(0 === $setup->run() && is_dir($directory . '/.build'),
            'The actual workflow must prepare the diagnostics directory on a clean checkout.');
        file_put_contents($directory . '/DiagnosticsTest.php', <<<'PHP_WRAP'
        <?php
        use PHPUnit\Framework\TestCase;

        final class DiagnosticsTest extends TestCase
        {
            /** A real failure must remain observable before interruption. */
            public function testFailure(): void
            {
                self::fail('Synthetic integration failure before interruption.');
            }

            /** Abrupt termination prevents PHPUnit from completing its final report. */
            public function testInterrupted(): void
            {
                exit(23);
            }
        }
        PHP_WRAP);
        $arguments = preg_split(
            '/\s+/',
            trim(str_replace('${{ matrix.integration-arguments }}', '', $step['run'])),
        );
        // Keep the diagnostic flags verbatim; only select the disposable fixture instead of the real suite.
        $arguments = array_values(array_filter(
            $arguments,
            static fn(string $argument): bool => ! in_array($argument, [
                'vendor/bin/phpunit', '--testsuite', 'integration',
            ], true),
        ));
        $process = new Process([
            PHP_BINARY, $root . '/vendor/bin/phpunit', '--no-configuration',
            ...$arguments, $directory . '/DiagnosticsTest.php',
        ], $directory, ['XDEBUG_MODE' => 'off', 'GITHUB_TOKEN' => false, 'GH_TOKEN' => false]);
        $process->setTimeout(30);
        $status = $process->run();
        self::assertTrue(0 !== $status, 'Interrupted integration must retain a nonzero exit status: '
            . $process->getOutput() . $process->getErrorOutput());
        self::assertTrue(is_file($directory . '/.build/integration-events.log'),
            'The incremental event log must exist before PHPUnit finalizes: ' . $process->getOutput());
        $events = file_get_contents($directory . '/.build/integration-events.log');
        self::assertTrue(
            str_contains($events, 'Test Failed (DiagnosticsTest::testFailure)')
                && str_contains($events, 'Synthetic integration failure before interruption.')
                && str_contains($events, 'Test Prepared (DiagnosticsTest::testInterrupted)')
                && ! str_contains($events, 'Test Finished (DiagnosticsTest::testInterrupted)'),
            'Incremental events must identify the prior failure and the last unfinished test.',
        );
        self::assertTrue(
            str_contains($process->getOutput(), 'Synthetic integration failure before interruption.')
                && str_contains($process->getOutput(), 'DiagnosticsTest::testInterrupted'),
            'Live job output must expose failure details and the interrupted test without a final JUnit report.',
        );

        self::verifyIsolated($root, $directory, $arguments, $step['env']);
    }

    /** Interrupts a real isolated dataset and verifies its identity survives independently of buffered PHPUnit events. */
    private static function verifyIsolated(string $root, string $directory, array $arguments, array $environment): void
    {
        file_put_contents($directory . '/IsolatedDiagnosticsTest.php', <<<'PHP_WRAP'
        <?php
        use FastForward\Changelog\Tests\Integration\RecordsIntegrationProgress;
        use PHPUnit\Framework\Attributes\PreserveGlobalState;
        use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
        use PHPUnit\Framework\Attributes\TestWith;
        use PHPUnit\Framework\TestCase;

        #[RunTestsInSeparateProcesses]
        #[PreserveGlobalState(false)]
        final class IsolatedDiagnosticsTest extends TestCase
        {
            use RecordsIntegrationProgress;

            /** Interrupt the isolated child after its durable identity has been written. */
            #[TestWith([true], name: 'interrupted')]
            public function testInterrupted(bool $interrupt): void
            {
                if ($interrupt) {
                    exit(23);
                }
                self::fail('The fixture must interrupt its child process.');
            }
        }
        PHP_WRAP);
        self::assertTrue('.build/integration-progress.log' === $environment['FF_INTEGRATION_PROGRESS_LOG'],
            'The workflow must configure a durable isolated-test identity log.');
        $process = new Process([
            PHP_BINARY, $root . '/vendor/bin/phpunit', '--no-configuration',
            '--bootstrap', $root . '/vendor/autoload.php', ...$arguments,
            $directory . '/IsolatedDiagnosticsTest.php',
        ], $directory, [...$environment, 'GITHUB_TOKEN' => false, 'GH_TOKEN' => false]);
        $process->setTimeout(30);
        self::assertTrue(0 !== $process->run() && str_contains($process->getOutput(), 'Child Process Started'),
            'An interrupted isolated child must retain a failing parent result.');
        $progress = file_get_contents($directory . '/.build/integration-progress.log');
        self::assertTrue(
            str_contains($progress, 'IsolatedDiagnosticsTest::testInterrupted with data set "interrupted"'),
            'The active isolated test and dataset must survive even when child events cannot be forwarded.',
        );
    }
}
