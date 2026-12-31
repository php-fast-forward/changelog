<?php

declare(strict_types=1);

namespace FastForward\Changelog\Tests\Workflow;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

abstract class WorkflowGuardTestCase extends WorkflowTestCase
{
    protected const string CONDITION = <<<'JS_WRAP'
    const snapshot = JSON.parse(process.env.FF_FEEDBACK_CONTEXT);
    const condition = process.env.FF_FEEDBACK_CONDITION.replace(/\balways\(\)/g, 'true').replace(
      /\bcancelled\(\)/g, snapshot.cancelled ? 'true' : 'false',
    ).replace(
      /\b(?:github|inputs|needs|steps)(?:\.[A-Za-z_][A-Za-z0-9_-]*)+/g,
      path => JSON.stringify(path.split('.').reduce((value, key) => value?.[key], snapshot) ?? ''),
    );
    core.setOutput('eligible', new Function('format', 'return Boolean(' + condition + ')')(
      (template, ...values) => template.replace(/\{(\d+)\}/g, (_, index) => String(values[Number(index)])),
    ));
    JS_WRAP;

    protected const string TYPED_INPUT = <<<'JS_WRAP'
    const snapshot = JSON.parse(process.env.FF_TYPED_CONTEXT);
    const expression = process.env.FF_TYPED_EXPRESSION.replace(
      /\b(?:github|inputs|needs)(?:\.[A-Za-z_][A-Za-z0-9_-]*)+/g,
      path => JSON.stringify(path.split('.').reduce((value, key) => value?.[key], snapshot) ?? ''),
    );
    const format = (template, ...values) => template.replace(/\{(\d+)\}/g, (_, index) => String(values[Number(index)]));
    core.setOutput('value', new Function('format', 'fromJSON', 'return (' + expression + ')')(format, JSON.parse));
    JS_WRAP;

    private ?string $directory = null;

    /** Creates a private workspace only for tests that execute a real guard. */
    protected function workspace(): string
    {
        if (null === $this->directory) {
            $this->directory = sys_get_temp_dir() . '/changelog-workflow-' . bin2hex(random_bytes(8));
            (new Filesystem())->mkdir($this->directory, 0700);
        }

        return $this->directory;
    }

    /** Removes the workspace even when an assertion or subprocess fails. */
    protected function tearDown(): void
    {
        if (null !== $this->directory) {
            (new Filesystem())->remove($this->directory);
        }
    }

    /** Executes actual workflow Bash guards with disposable outputs and forbidden daemon operations. */
    protected static function guard(string $source, string $directory, array $environment, int $expected): string
    {
        $output = $directory . '/output-' . bin2hex(random_bytes(6));
        $process = new Process(['bash', '-c', $source], $directory, [
            'GH_TOKEN' => 'synthetic-fixture-token', 'GITHUB_TOKEN' => false,
            'GH_HOST' => false,
            'BASH_ENV' => $directory . '/daemon-mock', 'GITHUB_OUTPUT' => $output,
            ...$environment,
        ]);
        $process->setTimeout(10);
        $status = $process->run();
        self::assertSame(
            $expected,
            $status,
            'Workflow guard returned unexpected status: ' . $process->getErrorOutput(),
        );
        foreach (['FF_AUTH_PRIVATE_KEY', 'FF_AUTH_TOKEN'] as $secret) {
            self::assertTrue(
                '' === ($environment[$secret] ?? '') || ! str_contains(
                    $process->getOutput() . $process->getErrorOutput(),
                    $environment[$secret],
                ),
                'Authentication diagnostics must not reveal a credential.',
            );
        }

        return is_file($output) ? file_get_contents($output) : '';
    }

    /** Executes the actual inline JavaScript with an isolated SDK double; errors must produce no outputs. */
    protected static function script(
        string $source,
        string $directory,
        array $environment,
        array $snapshot,
        int $expected,
    ): array {
        $harness = <<<'JS_WRAP'
        const outputs = {};
        const requests = [];
        const context = { repo: { owner: 'fixture', repo: 'consumer' } };
        const core = { setOutput: (name, value) => { outputs[name] = value; } };
        const github = { rest: { pulls: { get: async (request) => {
          requests.push(request);
          if (process.env.FF_FIXTURE_API_FAILURE === '1') throw new Error('Synthetic API failure');

          return { data: JSON.parse(process.argv[2]) };
        } }, repos: {
          listTags: () => {}
        } }, paginate: async (method, request) => {
          if (method !== github.rest.repos.listTags) throw new Error('Unexpected paginated endpoint');
          requests.push(request);
          if (process.env.FF_FIXTURE_API_FAILURE === '1') throw new Error('Synthetic API failure');
          return JSON.parse(process.argv[2]).tags;
        } };
        const AsyncFunction = Object.getPrototypeOf(async function () {}).constructor;
        new AsyncFunction('github', 'context', 'core', process.argv[1])(github, context, core)
          .catch(() => { process.exitCode = 1; })
          .finally(() => process.stdout.write(JSON.stringify({ outputs, requests })));
        JS_WRAP;
        $process = new Process([
            'node',
            '-e',
            $harness,
            $source,
            json_encode($snapshot, JSON_THROW_ON_ERROR),
        ], $directory, [
            'GH_TOKEN' => false, 'GITHUB_TOKEN' => false, 'GH_HOST' => false,
            ...$environment,
        ]);
        $process->setTimeout(10);
        $status = $process->run();
        self::assertSame(
            $expected,
            $status,
            'Workflow script returned unexpected status: ' . $process->getErrorOutput(),
        );
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue(0 === $expected || [] === $result['outputs'], 'Failed guards must never authorize an output.');
        foreach ($result['requests'] as $request) {
            self::assertSame(
                ['owner' => 'fixture', 'repo' => 'consumer', ...match (true) {
                    isset($request['per_page']) => ['per_page' => 100],
                    default => ['pull_number' => 7],
                }],
                $request,
                'SDK requests must target the exact consumer PR.',
            );
        }

        return $result;
    }
}
