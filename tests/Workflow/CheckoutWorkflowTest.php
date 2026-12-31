<?php

declare(strict_types=1);

namespace FastForward\Changelog\Tests\Workflow;

use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Filesystem\Filesystem;

#[CoversNothing]
final class CheckoutWorkflowTest extends WorkflowGuardTestCase
{
    /** Checks that each job loads the trusted selector before fetching any consumer files. */
    public function testTrustedSelectionPrecedesTheCheckout(): void
    {
        $feedback = self::workflow('changelog-pr-status');
        $dependabot = self::workflow('changelog-dependabot');
        $fragment = $dependabot['jobs']['changelog'];
        $versionWorkflow = self::workflow('changelog-version');
        $check = self::workflow('changelog-check');
        $versionJob = $versionWorkflow['jobs']['changelog'];

        foreach ([$check['jobs']['changelog'], $feedback['jobs']['status'], $fragment, $versionJob] as $job) {
            $selector = self::step($job, 'Select Consumer Checkout');
            $checkout = self::step(
                $job,
                match ($selector['env']['FF_OPERATION']) {
                    'pr-status' => 'Check Out Consumer Data Without Executing It',
                    'version' => 'Check Out Version Inputs',
                    default => 'Check Out Consumer Data',
                },
            );
            $order = array_flip(array_column($job['steps'], 'name'));
            self::assertTrue(
                '$/.github/actions/checkout-scope' === $selector['uses']
                    && ! str_contains(json_encode($job), '.changelog-runtime')
                    && $order[$selector['name']] < $order[$checkout['name']]
                    && 0 === $checkout['with']['fetch-depth']
                    && false === $checkout['with']['persist-credentials']
                    && false === $checkout['with']['sparse-checkout-cone-mode']
                    && '${{ steps.scope.outputs.result }}' === $checkout['with']['sparse-checkout'],
                'The trusted selector must run before the consumer checkout and preserve full history without credentials.',
            );
        }
    }

    /** Only the trusted runtime may prepare objects for the exact checkout before offline validation. */
    public function testComparisonUsesTheExactConsumerSnapshot(): void
    {
        foreach (['check' => 'changelog', 'pr-status' => 'status'] as $operation => $jobName) {
            $job = self::workflow('changelog-' . $operation)['jobs'][$jobName];
            $scope = self::step($job, 'Select Consumer Checkout');
            $checkout = self::step(
                $job,
                'check' === $operation ? 'Check Out Consumer Data' : 'Check Out Consumer Data Without Executing It',
            );
            $prepare = self::step($job, 'Prepare Offline PR Comparison');
            $action = array_column($job['steps'], null, 'id')['operation'];
            $order = array_flip(array_column($job['steps'], 'name'));
            self::assertLessThan($order[$prepare['name']], $order[$checkout['name']]);
            self::assertLessThan($order[$action['name']], $order[$prepare['name']]);
            $scopeAction = self::action('checkout-scope');
            $preparer = self::action('pr-comparison')['runs']['steps'][0];
            self::assertSame('$/.github/actions/checkout-scope', $scope['uses']);
            self::assertStringContainsString(
                'checkoutPaths({ github, context, core })',
                $scopeAction['runs']['steps'][0]['with']['script'],
            );
            self::assertSame(
                '${{ steps.scope.outputs.prepare-diff }}',
                $scopeAction['outputs']['prepare-diff']['value'],
            );
            self::assertSame("steps.scope.outputs.prepare-diff == 'true'", $prepare['if']);
            self::assertSame('$/.github/actions/pr-comparison', $prepare['uses']);
            self::assertSame('actions/github-script@v9.0.0', $preparer['uses']);
            self::assertSame(
                '${{ github.action_path }}/../../scripts/pr-objects.cjs',
                $preparer['env']['FF_PR_OBJECTS_SCRIPT'],
            );
            self::assertSame(
                'require(process.env.FF_PR_OBJECTS_SCRIPT).prepare({ context, core });',
                trim($preparer['with']['script']),
            );
            self::assertSame('project', $checkout['with']['path']);
            self::assertSame('${{ inputs.head-sha }}', $checkout['with']['ref']);
            self::assertSame($checkout['with']['ref'], $scope['env']['FF_HEAD']);
            self::assertSame(
                'check' === $operation ? '${{ inputs.base-sha }}' : '${{ steps.snapshot.outputs.base }}',
                $scope['env']['FF_BASE'],
            );
            self::assertSame(
                'check' === $operation ? '${{ secrets.token || github.token }}' : '${{ steps.auth.outputs.token }}',
                $checkout['with']['token'],
            );
            self::assertSame([
                'FF_BASE' => $scope['env']['FF_BASE'],
                'FF_HEAD' => $scope['env']['FF_HEAD'],
                'FF_TOKEN' => $checkout['with']['token'],
            ], $prepare['env']);
            $tokenSteps = array_filter($job['steps'], static fn(array $step): bool => isset($step['env']['FF_TOKEN']));
            self::assertSame([$prepare], array_values($tokenSteps));
            self::assertSame('$/.github/actions/' . $operation, $action['uses']);
            self::assertSame('1', $action['env']['GIT_NO_LAZY_FETCH']);
            self::assertSame($scope['env']['FF_BASE'], $action['with']['check' === $operation ? 'since' : 'base-sha']);
        }
    }

    /** Checks local history, timeout budgets, fallback isolation and exact merge identity. */
    public function testPublicationChecksTheExactTargetAndFallback(): void
    {
        $publicationWorkflow = self::workflow('changelog-publish');
        $publicationJob = $publicationWorkflow['jobs']['changelog'];

        $publicationScope = self::step($publicationJob, 'Validate The Trusted Workflow And Consumer Path');
        $publicationInputs = self::step($publicationJob, 'Check Out Publication Inputs');
        $filteredTarget = self::step($publicationJob, 'Verify Filtered Publication Target');
        $publicationHistory = self::step($publicationJob, 'Verify Local Publication History');
        $publicationFull = self::step($publicationJob, 'Check Out Complete Consumer Data');
        $verifiedCheckout = self::step($publicationJob, 'Verify Publication Checkout');
        $publish = self::step($publicationJob, 'Run The Shared Publish Action');
        self::assertTrue(
            14 === $publicationInputs['timeout-minutes'] && 1 === $publicationHistory['timeout-minutes']
                && 15 === $publicationFull['timeout-minutes']
                && [$publicationInputs, $publicationHistory] === array_values(array_filter(
                    $publicationJob['steps'],
                    static fn(array $step): bool => $step['continue-on-error'] ?? false,
                ))
                && $publicationJob['timeout-minutes'] === (
                    "\${{ inputs.source == 'tags' && inputs.base-ref == 'HEAD'"
                    . " && inputs.template == 'keep-a-changelog' && inputs.generated-files == '[]'"
                    . " && inputs.working-directory == '.' && inputs.fragment-directory == '.changelog'"
                    . " && inputs.changelog-file == 'CHANGELOG.md'"
                    . ' && (inputs.repository || github.repository) == github.repository && 30 || 15 }}'
                ),
            'Only candidates for two checkouts can reserve another 15 minutes. Only the optimizations may recover.',
        );
        self::assertTrue(
            [$publicationInputs, $filteredTarget, $publicationHistory, $publicationFull, $verifiedCheckout, $publish]
                === array_slice($publicationJob['steps'], -6)
                && ! isset($verifiedCheckout['if']) && ! isset($publish['if'])
                && 'verified' === $verifiedCheckout['id']
                && 'full' === $publicationFull['id']
                && 'publish-inputs' === $filteredTarget['working-directory']
                && '${{ inputs.target-sha }}' === $filteredTarget['env']['FF_TARGET']
                && '${{ inputs.target-sha }}' === $verifiedCheckout['env']['FF_TARGET']
                && '${{ steps.limited.outcome }}' === $verifiedCheckout['env']['FF_LIMITED']
                && '${{ steps.history.outcome }}' === $verifiedCheckout['env']['FF_HISTORY']
                && '${{ steps.history.outputs.complete }}' === $verifiedCheckout['env']['FF_COMPLETE']
                && '${{ steps.full.outcome }}' === $verifiedCheckout['env']['FF_FULL']
                && 'none' === $filteredTarget['env']['GIT_ALLOW_PROTOCOL']
                && 'none' === $verifiedCheckout['env']['GIT_ALLOW_PROTOCOL']
                && '1' === $filteredTarget['env']['GIT_NO_LAZY_FETCH']
                && '1' === $verifiedCheckout['env']['GIT_NO_LAZY_FETCH'],
            'A target mismatch must stop publication independently of any optional step or its partial outputs.',
        );
        self::assertTrue(
            $publicationJob['steps'][0] === $publicationScope
                && 'scope' === $publicationScope['id'] && 'bash' === $publicationScope['shell']
                && ! str_contains(json_encode($publicationScope), 'token')
                && ! str_contains(json_encode($publicationScope), 'secrets.')
                && ! str_contains(implode(' ', array_column($publicationJob['steps'], 'uses')), 'actions/github-script')
                && '${{ inputs.repository || github.repository }}' === $publicationScope['env']['FF_REPOSITORY']
                && '${{ github.repository }}' === $publicationScope['env']['FF_CALLER_REPOSITORY'],
            'Publication must select fixed paths locally before authentication without a token-bearing action.',
        );
        self::assertTrue(
            'blob:limit=524288' === $publicationInputs['with']['filter']
                && 0 === $publicationInputs['with']['fetch-depth'] && false === $publicationInputs['with']['persist-credentials']
                && false === $publicationInputs['with']['sparse-checkout-cone-mode']
                && "/.changelog\n/CHANGELOG.md" === $publicationInputs['with']['sparse-checkout']
                && "steps.scope.outputs.limited == 'true'" === $publicationInputs['if']
                && "steps.limited.outcome == 'success'" === $filteredTarget['if']
                && $filteredTarget['if'] === $publicationHistory['if']
                && 'publish-inputs' === $publicationInputs['with']['path']
                && 'publish-inputs' === $publicationHistory['working-directory']
                && '${{ inputs.target-sha }}' === $publicationInputs['with']['ref']
                && '${{ inputs.target-sha }}' === $publicationFull['with']['ref']
                && 'none' === $publicationHistory['env']['GIT_ALLOW_PROTOCOL']
                && '1' === $publicationHistory['env']['GIT_NO_LAZY_FETCH']
                && '1' === $publish['env']['GIT_NO_LAZY_FETCH']
                && $publicationFull['if'] === (
                    "success() && !cancelled() && (steps.limited.outcome != 'success'"
                    . " || steps.history.outcome != 'success' || steps.history.outputs.complete != 'true')"
                )
                && 'publish-full' === $publicationFull['with']['path']
                && ! isset($publicationFull['with']['filter']) && ! isset($publicationFull['with']['sparse-checkout'])
                && 0 === $publicationFull['with']['fetch-depth'] && false === $publicationFull['with']['persist-credentials']
                && '${{ steps.auth.outputs.token }}' === $publicationInputs['with']['token']
                && $publicationInputs['with']['token'] === $publicationFull['with']['token']
                && '${{ steps.verified.outputs.checkout }}/${{ inputs.working-directory }}' === $publish['with']['working-directory'],
            'Publication must verify local evidence offline or check out the exact same merge in a separate directory.',
        );
    }

    /** Checks selective feedback, filtered history and the complete checkout fallback. */
    public function testVersionInputsUseTheProvenRevision(): void
    {
        $feedback = self::workflow('changelog-pr-status');
        $versionWorkflow = self::workflow('changelog-version');
        $versionJob = $versionWorkflow['jobs']['changelog'];

        $limited = self::step($versionJob, 'Check Out Version Inputs');
        $history = self::step($versionJob, 'Verify Local Fragment History');
        $complete = self::step($versionJob, 'Check Out Complete Consumer Data');
        $prepare = self::step($versionJob, 'Run The Shared Version Action');
        self::assertTrue(
            'blob:limit=65536' === $limited['with']['filter']
                && "steps.scope.outputs.result != ''" === $limited['if'] && $limited['if'] === $history['if']
                && 'version-inputs' === $limited['with']['path'] && $limited['with']['path'] === $history['working-directory']
                && '${{ steps.limited.outputs.commit }}' === $history['env']['FF_BASE']
                && 'none' === $history['env']['GIT_ALLOW_PROTOCOL'] && '1' === $history['env']['GIT_NO_LAZY_FETCH']
                && '1' === $prepare['env']['GIT_NO_LAZY_FETCH']
                && "steps.history.outputs.complete != 'true'" === $complete['if']
                && "\${{ steps.limited.outputs.commit || format('refs/heads/{0}', inputs.base-branch) }}" === $complete['with']['ref']
                && 'version-full' === $complete['with']['path']
                && ! isset($complete['with']['filter']) && ! isset($complete['with']['sparse-checkout'])
                && 0 === $complete['with']['fetch-depth'] && false === $complete['with']['persist-credentials']
                && '${{ steps.auth.outputs.token }}' === $limited['with']['token'] && $limited['with']['token'] === $complete['with']['token']
                && str_contains(
                    $prepare['with']['working-directory'],
                    "steps.history.outputs.complete == 'true' && 'version-inputs' || 'version-full'",
                ),
            'Version must prove local fragment history or use a separate complete checkout at the same revision.',
        );
        self::assertSame(
            '${{ steps.snapshot.outputs.version-head }}',
            self::step($feedback['jobs']['status'], 'Select Consumer Checkout')['env']['FF_VERSION_HEAD'],
            'Only the trusted snapshot can mark an exact generated head for selective feedback.',
        );
    }

    /** Runs the scope guard with default, custom and inconsistent publication inputs. */
    public function testCustomPublicationInputsKeepTheFullCheckout(): void
    {
        $publicationWorkflow = self::workflow('changelog-publish');
        $publicationJob = $publicationWorkflow['jobs']['changelog'];
        $publicationScope = self::step($publicationJob, 'Validate The Trusted Workflow And Consumer Path');
        $directory = $this->workspace();

        $publicationContext = [
            'FF_RUNTIME_REPOSITORY' => 'owner/vendor', 'FF_RUNTIME_SHA' => str_repeat('c', 40),
            'FF_EVENT_NAME' => 'pull_request_target', 'FF_EVENT_ACTION' => 'closed', 'FF_EVENT_MERGED' => 'true',
            'FF_EVENT_PR' => '1', 'FF_PR_NUMBER' => '1', 'FF_EVENT_HEAD' => str_repeat('a', 40),
            'FF_HEAD_SHA' => str_repeat('a', 40), 'FF_EVENT_TARGET' => str_repeat('b', 40),
            'FF_TARGET_SHA' => str_repeat(
                'b',
                40,
            ), 'FF_REPOSITORY' => 'owner/repo', 'FF_CALLER_REPOSITORY' => 'owner/repo',
            'FF_WORKING_DIRECTORY' => '.', 'FF_FRAGMENT_DIRECTORY' => '.changelog', 'FF_CHANGELOG_FILE' => 'CHANGELOG.md',
            'FF_GENERATED_FILES' => '[]', 'FF_TEMPLATE' => 'keep-a-changelog', 'FF_BASE_REF' => 'HEAD', 'FF_SOURCE' => 'tags',
        ];
        self::assertTrue(
            "limited=true\n" === self::guard($publicationScope['run'], $directory, $publicationContext, 0),
            'Tag-based publication with standard inputs may limit the checkout.',
        );
        foreach ([
            ['FF_REPOSITORY' => 'other/repo'], ['FF_FRAGMENT_DIRECTORY' => 'changes'],
            ['FF_CHANGELOG_FILE' => "CHANGELOG.md\n/*"], ['FF_GENERATED_FILES' => '["dist/changelog"]'],
            ['FF_TEMPLATE' => 'custom.php'], ['FF_BASE_REF' => 'head'], ['FF_SOURCE' => 'github'], ['FF_SOURCE' => 'auto'],
        ] as $custom) {
            self::assertTrue(
                '' === self::guard($publicationScope['run'], $directory, $custom + $publicationContext, 0),
                'A custom publication input must retain the full checkout.',
            );
        }
        foreach ([
            ['FF_WORKING_DIRECTORY' => 'lib'], ['FF_TARGET_SHA' => str_repeat('d', 40)],
            ['FF_TARGET_SHA' => 'HEAD', 'FF_EVENT_TARGET' => 'HEAD'],
        ] as $invalid) {
            self::assertTrue(
                '' === self::guard($publicationScope['run'], $directory, $invalid + $publicationContext, 1),
                'An invalid publication context must fail before checkout selection.',
            );
        }
    }

    /** Clones disposable repositories and checks exactly which history permits a filtered checkout. */
    public function testFilteredHistoryFallsBackOnlyForMissingInputs(): void
    {
        $versionWorkflow = self::workflow('changelog-version');
        $versionJob = $versionWorkflow['jobs']['changelog'];
        $publicationWorkflow = self::workflow('changelog-publish');
        $publicationJob = $publicationWorkflow['jobs']['changelog'];
        $publicationInputs = self::step($publicationJob, 'Check Out Publication Inputs');
        $filteredTarget = self::step($publicationJob, 'Verify Filtered Publication Target');
        $publicationHistory = self::step($publicationJob, 'Verify Local Publication History');
        $verifiedCheckout = self::step($publicationJob, 'Verify Publication Checkout');
        $history = self::step($versionJob, 'Verify Local Fragment History');
        $filesystem = new Filesystem();
        $directory = $this->workspace();

        // Exercise both guards after consolidation replaces history and deletes the original note.
        foreach ([[128, 300000], [70000, 300000], [524288, 300000], [128, 524288]] as [$size, $centralSize]) {
            $fixture = $directory . '/history-' . $size . '-' . $centralSize;
            $filesystem->mkdir($fixture);
            $base = trim(self::guard(<<<'BASH'
                set -euo pipefail
                git init -q source
                git -C source config uploadpack.allowFilter true
                mkdir source/.changelog
                printf '%*s\n' "$SIZE" x > source/.changelog/old.md
                printf '%*s\n' "$CENTRAL_SIZE" c > source/CHANGELOG.md
                printf '%600000s\n' y > source/large.bin
                git -C source add .
                git -C source -c user.name=Fixture -c user.email=test@example.org commit -qm note
                git -C source rm -q .changelog/old.md
                printf 'consolidated\n' > source/CHANGELOG.md
                git -C source add CHANGELOG.md
                git -C source -c user.name=Fixture -c user.email=test@example.org commit -qm consume
                git -C source rev-parse HEAD > "$GITHUB_OUTPUT"
                git clone -q --no-local --no-checkout --filter=blob:limit=65536 source filtered
                git clone -q --no-local --no-checkout --filter="$PUBLISH_FILTER" source publish-inputs
                BASH, $fixture, [
                'SIZE' => (string) $size, 'CENTRAL_SIZE' => (string) $centralSize,
                'PUBLISH_FILTER' => $publicationInputs['with']['filter'], 'GIT_ALLOW_PROTOCOL' => 'file',
                'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_CONFIG_GLOBAL' => '/dev/null',
            ], 0));
            $result = self::guard($history['run'], $fixture . '/filtered', [...$history['env'], 'FF_BASE' => $base], 0);
            self::assertTrue(
                (128 === $size ? 'complete=true' : '') === trim($result),
                'Only missing fragment history must trigger the complete checkout.',
            );
            self::guard(
                $history['run'],
                $fixture . '/filtered',
                [...$history['env'], 'FF_BASE' => str_repeat('a', 40)],
                1,
            );
            self::guard(
                $filteredTarget['run'],
                $fixture . '/publish-inputs',
                [...$filteredTarget['env'], 'FF_TARGET' => $base],
                0,
            );
            $publicationResult = self::guard(
                $publicationHistory['run'],
                $fixture . '/publish-inputs',
                $publicationHistory['env'],
                0,
            );
            self::assertTrue(
                (max($size, $centralSize) < 524288 ? 'complete=true' : '') === trim($publicationResult),
                'Publication needs both historical inputs but not unrelated large blobs.',
            );
            self::guard(
                $filteredTarget['run'],
                $fixture . '/publish-inputs',
                [...$filteredTarget['env'], 'FF_TARGET' => str_repeat('a', 40)],
                1,
            );
        }

        // Reuse a complete history. The original repository stands in for an independent complete checkout.
        $fixture = $directory . '/history-128-300000';
        $base = trim(self::guard('git -C source rev-parse HEAD > "$GITHUB_OUTPUT"', $fixture, [], 0));
        $filesystem->rename($fixture . '/source', $fixture . '/publish-full');
        foreach ([
            ['success', 'success', 'true', 'skipped', 'publish-inputs'],
            ['skipped', 'skipped', '', 'success', 'publish-full'],
            ['failure', 'skipped', '', 'success', 'publish-full'],
            ['success', 'failure', 'true', 'success', 'publish-full'],
            ['success', 'success', '', 'success', 'publish-full'],
            ['success', 'failure', 'true', 'skipped', null],
            ['failure', 'skipped', '', 'failure', null],
            ['success', 'success', 'true', 'failure', null],
        ] as [$fetch, $walk, $completeOutput, $full, $expected]) {
            $signals = [
                ...$verifiedCheckout['env'], 'FF_TARGET' => $base, 'FF_LIMITED' => $fetch,
                'FF_HISTORY' => $walk, 'FF_COMPLETE' => $completeOutput, 'FF_FULL' => $full,
            ];
            $selected = self::guard($verifiedCheckout['run'], $fixture, $signals, null === $expected ? 1 : 0);
            self::assertTrue(
                (null === $expected ? '' : 'checkout=' . $expected) === trim($selected),
                'A failed step must not select its partial checkout or history output.',
            );
            self::guard($verifiedCheckout['run'], $fixture, ['FF_TARGET' => str_repeat('a', 40)] + $signals, 1);
        }
    }
}
