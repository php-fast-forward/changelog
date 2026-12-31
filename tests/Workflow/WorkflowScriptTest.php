<?php

declare(strict_types=1);

namespace FastForward\Changelog\Tests\Workflow;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;

#[CoversNothing]
final class WorkflowScriptTest extends WorkflowTestCase
{
    /** Runs each Node suite against the actual workflow, retaining its case diagnostics on failure. */
    #[TestWith(['ci-impact.test.mjs'])]
    #[TestWith(['dependabot-dispatch.test.cjs'])]
    #[TestWith(['pr-checkout.test.cjs'])]
    public function testWorkflowScript(string $script): void
    {
        $environment = ['GITHUB_TOKEN' => false, 'GH_TOKEN' => false, 'GH_HOST' => false];
        if ('ci-impact.test.mjs' === $script) {
            $impact = self::workflow('repository-impact');
            $environment['FF_MANAGED'] = 'false';
            $environment['FF_IMPACT_GUARD'] = self::step(
                $impact['jobs']['impact'],
                'Select Validation From Immutable PR Changes',
            )['run'];
        }
        $process = new Process(['node', '--test', __DIR__ . '/' . $script], dirname(__DIR__, 2), $environment);
        $process->setTimeout(30);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
    }
}
