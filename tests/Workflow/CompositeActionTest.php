<?php

declare(strict_types=1);

namespace FastForward\Changelog\Tests\Workflow;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Filesystem\Filesystem;

#[CoversNothing]
final class CompositeActionTest extends WorkflowGuardTestCase
{
    /** Runs each real shell body against an argument recorder with inert inputs and synthetic credentials. */
    #[TestWith(['check'], name: 'check')]
    #[TestWith(['dependabot'], name: 'dependabot')]
    #[TestWith(['history'], name: 'history')]
    #[TestWith(['pr-status'], name: 'pr-status')]
    #[TestWith(['publish'], name: 'publish')]
    #[TestWith(['version'], name: 'version')]
    public function testActionPassesLiteralArgumentsToTheCompiledCli(string $actionName): void
    {
        $filesystem = new Filesystem();
        $directory = $this->workspace();

        $filesystem->dumpFile($directory . '/daemon-mock', <<<'BASH'
            php() {
              printf '%s\0' "$@" > "$FF_CAPTURE_ARGS"
              printf '%s' "$FF_CHANGELOG_TOKEN" > "$FF_CAPTURE_TOKEN"
            }
            BASH);

        $action = self::action($actionName);
        $setup = $action['runs']['steps'][0];
        $execute = $action['runs']['steps'][1];
        self::assertTrue(
            'composite' === $action['runs']['using'] && 2 === count($action['runs']['steps'])
                && 1 === preg_match('~\Ashivammathur/setup-php@[0-9]+\.[0-9]+\.[0-9]+\z~', $setup['uses'])
                && '8.3' === $setup['with']['php-version']
                && 'curl, iconv, mbstring, phar, zlib' === $setup['with']['extensions']
                && 'none' === $setup['with']['tools']
                && 'run' === $execute['id'] && 'bash' === $execute['shell']
                && '${{ github.action_path }}/../../../dist/changelog' === $execute['env']['FF_CHANGELOG_BINARY']
                && '${{ inputs.token }}' === $execute['env']['FF_CHANGELOG_TOKEN']
                && ! str_contains($execute['run'], '${{'),
            'Composite Actions must provision PHP and execute only their trusted compiled runtime with inert environment inputs.',
        );
        $capture = $directory . '/action-argv';
        $tokenCapture = $directory . '/action-token';
        $environment = ['FF_CAPTURE_ARGS' => $capture, 'FF_CAPTURE_TOKEN' => $tokenCapture,
            'FF_CHANGELOG_BINARY' => '/trusted runtime/dist/changelog', 'FF_CHANGELOG_TOKEN' => 'synthetic-action-token'];
        $expected = ['/trusted runtime/dist/changelog', 'github', $actionName, '--no-interaction'];
        foreach ($execute['env'] as $variable => $expression) {
            if (! str_starts_with($variable, 'FF_INPUT_')) {
                continue;
            }
            self::assertTrue(
                1 === preg_match('/\A\$\{\{ inputs\.([a-z0-9-]+) \}\}\z/', $expression, $match),
                'Action input mapping must remain explicit.',
            );
            $value = $match[1] . ' spaces; $(touch unexpected-action-input) "literal"' . "\nnext";
            $environment[$variable] = $value;
            $flag = match ($match[1]) {
                'working-directory' => 'cwd',
                'head-sha' => 'expected-head-sha',
                'base-sha' => 'since',
                default => $match[1],
            };
            $expected[] = '--' . $flag . '=' . $value;
        }
        self::guard($execute['run'], $directory, $environment, 0);
        self::assertTrue(
            $expected === explode("\0", rtrim(file_get_contents($capture), "\0"))
                && 'synthetic-action-token' === file_get_contents($tokenCapture)
                && ! is_file($directory . '/unexpected-action-input'),
            'Every composite argument must preserve its literal bytes, token and boundaries without executing input.',
        );
        if ('dependabot' === $actionName) {
            self::guard($execute['run'], $directory, ['FF_INPUT_BOT' => 'dependabot[bot]'] + $environment, 0);
            self::assertTrue(
                array_values(
                    array_filter(
                        $expected,
                        static fn(string $argument): bool => ! str_starts_with($argument, '--bot='),
                    ),
                )
                    === explode("\0", rtrim(file_get_contents($capture), "\0")),
                'The default Dependabot route must retain compatibility with the previous compiled runtime.',
            );
        }
        foreach ($action['outputs'] as $name => $output) {
            self::assertTrue(
                '${{ steps.run.outputs.' . $name . ' }}' === $output['value'],
                'Composite outputs must expose the native operation step output.',
            );
        }
    }
}
