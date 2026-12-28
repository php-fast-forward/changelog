<?php

declare(strict_types=1);

namespace FastForward\Changelog\Tests\Integration\Automation\AppCheck;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

use function FastForward\Changelog\Workflow\AppCheck\argumentsFor;
use function FastForward\Changelog\Workflow\AppCheck\checkout;
use function FastForward\Changelog\Workflow\AppCheck\claimRetryDelay;
use function FastForward\Changelog\Workflow\AppCheck\process;
use function FastForward\Changelog\Workflow\AppCheck\verdict;

require_once dirname(__DIR__, 4) . '/.github/scripts/app-check.php';

/** Exercise the Ubuntu adapter with local Git objects and synthetic GitHub evidence. */
#[CoversNothing]
final class RunnerTest extends TestCase
{
    /** A fork's PR ref supplies the checkout even if the default branch points elsewhere. */
    #[RequiresOperatingSystem('^(Linux|Darwin)$')]
    public function testCheckUsesTheAssignedPullRefAndBaseOnly(): void
    {
        $root = sys_get_temp_dir() . '/app-check-' . bin2hex(random_bytes(8));
        $files = new Filesystem();
        $files->mkdir($root);
        $git = static function (string ...$args) use ($root): string {
            $identity = ['-c', 'user.name=Example', '-c', 'user.email=test@example.org'];
            [$code, $output] = process(['git', ...$identity, ...$args], $root);
            self::assertSame(0, $code, $output);

            return $output;
        };

        try {
            $git('init', '-b', 'main');
            $git('commit', '--allow-empty', '-m', 'base');
            $base = $git('rev-parse', 'HEAD');
            $git('tag', 'v0.1.0');
            $git('checkout', '-b', 'topic');
            $git('commit', '--allow-empty', '-m', 'head');
            $head = $git('rev-parse', 'HEAD');
            $git('update-ref', 'refs/pull/42/head', $head);
            $git('checkout', 'main');
            $claim = [
                'pr' => 42, 'head' => $head, 'base' => $base, 'repository' => 'example/widgets',
                'attempt' => 1, 'token' => 'synthetic', 'settings' => ['fragment-directory' => 'notes here'],
            ];
            $target = $root . '/target';
            checkout($target, $root, $claim);
            self::assertSame([0, $head], process(['git', 'rev-parse', 'HEAD'], $target));
            self::assertSame([0, $base], process(['git', 'rev-parse', 'v0.1.0'], $target));
            $files->dumpFile($root . '/validator.php', <<<'PHP'
                <?php
                if (!in_array('--pull-request=42', $argv, true) || !in_array('--fragment-directory=notes here', $argv, true)
                    || !in_array('--repository=example/widgets', $argv, true) || !in_array('--since=' . trim(shell_exec('git rev-parse HEAD^')), $argv, true)
                    || !in_array('--template=keep-a-changelog', $argv, true) || getenv('GITHUB_OUTPUT') !== false
                    || getenv('ACTIONS_ID_TOKEN_REQUEST_TOKEN') !== false || 'synthetic' !== getenv('FF_CHANGELOG_TOKEN')) {
                    exit(2);
                }
                echo '{"status":"valid","fragments":2}';
                PHP);
            $command = argumentsFor($claim, $root . '/validator.php');
            self::assertNotContains($claim['token'], $command);
            // The synthetic validator needs no host extensions or startup configuration.
            array_splice($command, 1, 0, ['-n']);
            $run = process($command, $target, ['FF_CHANGELOG_TOKEN' => $claim['token']]);
            self::assertSame(['outcome' => 'valid', 'fragments' => 2], verdict(...$run));

            $claim['head'] = $base;
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('The PR revision changed.');
            checkout($root . '/stale', $root, $claim);
        } finally {
            $files->remove($root);
        }
    }

    /** A lost dispatch response can be reconciled before the last claim attempt. Other failures stop immediately. */
    public function testOnlyPendingClaimsWaitForReconciliation(): void
    {
        $wait = 0;
        for ($retry = 0; $retry < 7; ++$retry) {
            $delay = claimRetryDelay('claim', 409, $retry);
            self::assertNotNull($delay);
            $wait += $delay;
        }
        self::assertGreaterThan(10 + 2 + 4 + 8 + 16, $wait);
        self::assertNull(claimRetryDelay('claim', 409, $retry));
        self::assertNull(claimRetryDelay('result', 409, 0));
        self::assertNull(claimRetryDelay('claim', 403, 0));
    }

    /** Git failure makes the comparison inconclusive even if other errors were also collected. */
    #[TestWith(['{"@git":["missing object"]}'])]
    #[TestWith(['{"@contribution":["missing fragment"],"@git":["missing object"]}'])]
    public function testGitFailureIsOperational(string $diagnostics): void
    {
        $this->expectException(RuntimeException::class);
        verdict(1, json_encode(['error' => 'Changelog check failed: ' . $diagnostics], JSON_THROW_ON_ERROR));
    }

    /** A validation failure reports only its category. Operational failures cannot masquerade as invalid fragments. */
    public function testVerdictsNeverEchoConsumerDiagnostics(): void
    {
        $output = json_encode(['error' => 'Changelog check failed: {"private":["diagnostic"]}'], JSON_THROW_ON_ERROR);
        self::assertSame(['outcome' => 'invalid'], verdict(1, $output));
        $this->expectException(RuntimeException::class);
        verdict(1, '{"error":"PR authorization is unavailable"}');
    }

    /** The Worker cannot replace a fixed CLI argument through the settings object. */
    #[TestWith(['template'])]
    #[TestWith(['repository'])]
    #[TestWith(['since'])]
    #[TestWith(['cwd'])]
    public function testUnexpectedOptionsAreRejected(string $key): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsupported job setting.');
        argumentsFor([
            'pr' => 42, 'head' => str_repeat('b', 40), 'base' => str_repeat('a', 40), 'repository' => 'example/widgets',
            'attempt' => 1, 'token' => 'synthetic', 'settings' => [$key => 'other'],
        ], 'validator.php');
    }
}
