<?php

declare(strict_types=1);

namespace FastForward\Changelog\Tests\Workflow;

use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Filesystem\Filesystem;

#[CoversNothing]
final class SelfRepositoryActionTest extends WorkflowGuardTestCase
{
    /** Resolves every operation from its workflow revision while retaining its declared outputs. */
    public function testOperationsNeedNoRuntimeCheckout(): void
    {
        foreach (['check', 'dependabot', 'history', 'pr-status', 'publish', 'version'] as $operation) {
            $workflow = self::workflow('changelog-' . $operation);
            foreach ($workflow['jobs'] as $job) {
                self::assertStringNotContainsString('.changelog-runtime', json_encode($job, JSON_THROW_ON_ERROR));
                foreach ($job['steps'] as $step) {
                    if (! str_starts_with($step['uses'] ?? '', '$/')) {
                        continue;
                    }
                    self::assertStringNotContainsString('@', $step['uses']);
                    self::assertFileExists(dirname(__DIR__, 2) . substr($step['uses'], 1) . '/action.yml');
                    $action = self::action(basename($step['uses']));
                    self::assertSame('composite', $action['runs']['using']);
                    $provided = $step['with'] ?? [];
                    $unknown = array_values(array_diff(array_keys($provided), array_keys($action['inputs'] ?? [])));
                    self::assertSame([], $unknown);
                    foreach ($action['inputs'] ?? [] as $name => $input) {
                        self::assertTrue(! ($input['required'] ?? false) || array_key_exists($name, $provided));
                    }
                }
                if (isset($job['outputs']['result'])) {
                    self::assertSame('${{ steps.operation.outputs.result }}', $job['outputs']['result']);
                }
            }
        }
    }

    /** Exercises the selector from another workspace containing an executable impostor. */
    public function testSelectorLoadsItsOwnScriptOutsideTheConsumerWorkspace(): void
    {
        $directory = $this->workspace();
        $filesystem = new Filesystem();
        $filesystem->dumpFile(
            $directory . '/.github/scripts/pr-checkout.cjs',
            "throw new Error('Consumer code executed');\n",
        );
        $action = self::action('checkout-scope');
        $step = $action['runs']['steps'][0];
        $script = str_replace(
            '${{ github.action_path }}',
            dirname(__DIR__, 2) . '/.github/actions/checkout-scope',
            $step['env']['FF_CHECKOUT_SCRIPT'],
        );
        $result = self::script(
            'core.setOutput("result", await (async () => {' . $step['with']['script'] . '})());',
            $directory,
            ['FF_CHECKOUT_SCRIPT' => $script, 'FF_OPERATION' => 'dependabot',
                'FF_REPOSITORY' => 'fixture/consumer', 'FF_FRAGMENT_DIRECTORY' => '.changelog',
                'FF_CHANGELOG_FILE' => 'CHANGELOG.md'],
            [],
            0,
        );
        self::assertSame(['result' => "/.changelog\n/CHANGELOG.md"], $result['outputs']);
        self::assertSame('${{ steps.scope.outputs.result }}', $action['outputs']['result']['value']);
        self::assertSame('string', $step['with']['result-encoding']);
    }

    /** Executes the selector to verify core and its preparation output cross the composite boundary. */
    public function testSelectorForwardsOfflinePreparationOutput(): void
    {
        $action = self::action('checkout-scope');
        $step = $action['runs']['steps'][0];
        $script = str_replace(
            '${{ github.action_path }}',
            dirname(__DIR__, 2) . '/.github/actions/checkout-scope',
            $step['env']['FF_CHECKOUT_SCRIPT'],
        );
        $prefix = <<<'JS'
            context.payload = {pull_request: {
              head: {ref: 'feature', sha: process.env.FF_HEAD}, base: {sha: process.env.FF_BASE}
            }};
            JS;
        $result = self::script(
            $prefix . 'core.setOutput("result", await (async () => {' . $step['with']['script'] . '})());',
            $this->workspace(),
            ['FF_CHECKOUT_SCRIPT' => $script, 'FF_OPERATION' => 'check',
                'FF_REPOSITORY' => 'fixture/consumer', 'FF_FRAGMENT_DIRECTORY' => '.changelog',
                'FF_CHANGELOG_FILE' => 'CHANGELOG.md', 'FF_GENERATED_FILES' => '[]',
                'FF_HEAD' => str_repeat('a', 40), 'FF_BASE' => str_repeat('b', 40),
                'FF_MANAGED_BRANCH' => 'changelog/version'],
            [],
            0,
        );
        self::assertSame(['prepare-diff' => 'true', 'result' => "/.changelog\n/CHANGELOG.md"], $result['outputs']);
        self::assertSame([], $result['requests']);
    }

    /** Preserves all verifier outputs and the same built-in token for manual recovery. */
    public function testDispatchHelperPreservesTheMetadataContract(): void
    {
        $action = self::action('dependabot-dispatch');
        $step = $action['runs']['steps'][0];
        self::assertSame('${{ github.token }}', $step['with']['github-token']);
        self::assertSame(
            '${{ github.action_path }}/../../scripts/dependabot-dispatch.cjs',
            $step['env']['FF_DISPATCH_SCRIPT'],
        );
        foreach (['base-sha', 'dependency-names', 'dependency-type', 'package-ecosystem'] as $output) {
            self::assertSame('${{ steps.metadata.outputs.' . $output . ' }}', $action['outputs'][$output]['value']);
        }
        $workflow = self::workflow('changelog-dependabot');
        self::assertSame(
            '$/.github/actions/dependabot-dispatch',
            self::step($workflow['jobs']['changelog'], 'Collect Verified Dispatch Metadata')['uses'],
        );
    }

    /** The feedback-only job must not receive content access or check out any repository. */
    public function testCommentJobHasOnlyPullRequestPermission(): void
    {
        $workflow = self::workflow('changelog-pr-status');
        $job = $workflow['jobs']['comment'];
        self::assertSame(['pull-requests' => 'write'], $job['permissions']);
        foreach ($job['steps'] as $step) {
            self::assertFalse(str_starts_with($step['uses'] ?? '', 'actions/checkout@'));
        }
    }
}
