<?php

declare(strict_types=1);

namespace FastForward\Changelog\Tests\Workflow;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;

#[CoversNothing]
final class PrObjectsTest extends WorkflowGuardTestCase
{
    /** The prepared checkout must reproduce Git's complete diff and the CLI's offline decision. */
    #[TestWith([false, 0], name: 'valid contribution')]
    #[TestWith([true, 1], name: 'changed inherited fragment')]
    public function testOfflineComparisonMatchesFullHistory(bool $mutate, int $expected): void
    {
        [$full, $partial, $base, $head] = $this->checkout($mutate);
        $inputs = [
            $base . ':.changelog/base-only.md', 'HEAD:.gitattributes', 'HEAD:batch/.gitattributes', 'HEAD:.gitmodules',
        ];
        $required = explode("\n", trim(self::git($full, 'rev-parse', ...$inputs)));
        $unrelated = trim(self::git($full, 'rev-parse', $base . '~2:old.bin'));
        $inventory = ['cat-file', '--batch-all-objects', '--batch-check=%(objectname)'];
        $before = self::git($partial, ...$inventory);
        self::assertStringNotContainsString($required[0], $before);

        self::prepare($partial, $base, $head)->mustRun();

        $objects = self::git($partial, ...$inventory);
        foreach ($required as $index => $oid) {
            self::assertStringContainsString($oid, $objects, $inputs[$index]);
        }
        self::assertStringNotContainsString($unrelated, $objects);
        $diff = [
            'diff', '--no-ext-diff', '--no-textconv', '--relative', '--name-status',
            '-z', '--find-renames', $base . '...HEAD', '--',
        ];
        $reference = self::git($full, ...$diff);
        self::assertSame(301, substr_count($reference, "A\0batch/"));
        self::assertMatchesRegularExpression('/R0\d\d\x00old\tname\x00new\nname\x00/', $reference);
        self::assertStringContainsString("D\0deleted\0", $reference);
        self::assertStringNotContainsString("D\0linked\0", $reference);
        self::assertSame($reference, self::git($partial, ...$diff));

        $check = [PHP_BINARY, dirname(__DIR__, 2) . '/bin/changelog', 'check', '--since=' . $base, '--no-ansi'];
        $complete = self::process($full, $check);
        $prepared = self::process($partial, $check);
        self::assertSame($expected, $complete->run(), $complete->getErrorOutput());
        self::assertSame($expected, $prepared->run(), $prepared->getErrorOutput());
        self::assertSame($complete->getOutput(), $prepared->getOutput());
        self::assertSame($complete->getErrorOutput(), $prepared->getErrorOutput());
    }

    /** A successful transport exit does not prove the required blobs arrived. */
    public function testMissingObjectsAndWrongHeadFail(): void
    {
        [, $partial, $base, $head] = $this->checkout(false);
        $omitted = self::prepare($partial, $base, $head, false);
        self::assertSame(1, $omitted->run());
        self::assertStringContainsString('Incomplete PR comparison objects.', $omitted->getErrorOutput());
        $wrongHead = self::prepare($partial, $head, $base);
        self::assertSame(1, $wrongHead->run());
        self::assertStringContainsString('Expected the exact PR head', $wrongHead->getErrorOutput());
    }

    /** Builds divergent main and PR histories with an absent gitlink target and a local blobless clone. */
    private function checkout(bool $mutate): array
    {
        $root = $this->workspace();
        $full = $root . '/full';
        $partial = $root . '/project';
        self::git($root, 'init', '-q', '-b', 'main', 'full');
        self::git($full, 'config', 'uploadpack.allowFilter', 'true');
        file_put_contents($full . '/old.bin', str_repeat("\0", 1024 * 1024));
        self::git($full, 'add', '.');
        self::git($full, 'commit', '-qm', 'Unrelated history');

        unlink($full . '/old.bin');
        mkdir($full . '/.changelog');
        mkdir($full . '/batch');
        file_put_contents($full . '/batch/.gitattributes', "* -text\n");
        file_put_contents($full . '/.gitattributes', "*.md text\n");
        file_put_contents($full . '/.gitmodules', "[submodule \"linked\"]\npath = linked\nignore = all\n");
        $fragment = "---\ncategory: fixed\ntype: patch\n---\n\n";
        file_put_contents($full . '/.changelog/old.md', $fragment . "Inherited note.\n");
        file_put_contents($full . "/old\tname", str_repeat("Preserve this line.\n", 20));
        file_put_contents($full . '/deleted', 'removed');
        self::git($full, 'add', '-A');
        self::git($full, 'update-index', '--add', '--cacheinfo', '160000,' . str_repeat('f', 40) . ',linked');
        self::git($full, 'commit', '-qm', 'Common ancestor');
        file_put_contents($full . '/.changelog/base-only.md', $fragment . "New on main.\n");
        self::git($full, 'add', '.');
        self::git($full, 'commit', '-qm', 'Advance main');
        $base = trim(self::git($full, 'rev-parse', 'HEAD'));

        self::git($full, 'checkout', '-qb', 'feature', 'HEAD^');
        self::git($full, 'update-index', '--force-remove', 'linked');
        unlink($full . '/deleted');
        rename($full . "/old\tname", $full . "/new\nname");
        file_put_contents($full . "/new\nname", "One more line.\n", FILE_APPEND);
        file_put_contents($full . '/.changelog/new.md', $fragment . "New contribution.\n");
        if ($mutate) {
            file_put_contents($full . '/.changelog/old.md', $fragment . "Replaced note.\n");
        }
        for ($index = 0; $index < 301; ++$index) {
            file_put_contents($full . '/batch/' . $index, 'new');
        }
        self::git($full, 'add', '-A');
        self::git($full, 'commit', '-qm', 'Contribution');
        $head = trim(self::git($full, 'rev-parse', 'HEAD'));
        $clone = ['git', 'clone', '-q', '--no-checkout', '--filter=blob:none', 'file://' . $full, $partial];
        self::process($root, $clone, 'file')->mustRun();
        self::git($partial, 'sparse-checkout', 'set', '--no-cone', '/.changelog/', '/CHANGELOG.md');
        self::process($partial, ['git', 'checkout', '-q', $head], 'file')->mustRun();

        return [$full, $partial, $base, $head];
    }

    /** Executes the real helper with a local transport that can deliberately omit all requested objects. */
    private static function prepare(string $partial, string $base, string $head, bool $fetch = true): Process
    {
        $script = <<<'JS'
        const assert = require('node:assert/strict');
        const { dirname, join } = require('node:path');
        const { existsSync, realpathSync } = require('node:fs');
        const child = require('node:child_process');
        const run = child.execFileSync;
        const [project, base, head, transport] = process.argv.slice(1);
        const token = 'fixture-checkout-token';
        const auth = Buffer.from('x-access-token:' + token).toString('base64');
        const url = 'https://github.com/example/project';
        let bare;
        const probes = [];
        child.execFileSync = (command, args, options) => {
          const { env, cwd, input } = options;
          assert.equal(command, 'git');
          assert(!JSON.stringify(args).includes(auth));
          assert(!JSON.stringify(options).includes(token));
          if (!args.includes('fetch')) {
            assert.equal(env.GIT_ALLOW_PROTOCOL, 'none');
            assert(!JSON.stringify(env).includes(auth));
            if (args.includes('cat-file')) probes.push(cwd);
            return run(command, args, options);
          }
          assert.equal(bare, undefined);
          bare = cwd;
          assert(!bare.startsWith(project));
          assert.equal(args.at(-1), url);
          assert.match(input, /^(?:[0-9a-f]{40}\n)+$/);
          assert.equal(env.GIT_OBJECT_DIRECTORY, join(realpathSync(project), '.git', 'objects'));
          assert.equal(env.GIT_ALLOW_PROTOCOL, 'https');
          assert.equal(env.GIT_CONFIG_KEY_0, 'http.' + url + '.extraheader');
          assert.equal(env.GIT_CONFIG_VALUE_0, 'AUTHORIZATION: basic ' + auth);
          if (transport === 'omit') return;
          const { GIT_CONFIG_KEY_0, GIT_CONFIG_VALUE_0, GIT_CONFIG_COUNT, ...local } = env;
          return run(command, [...args.slice(0, -1), 'file://' + join(dirname(project), 'full')], {
            ...options, env: { ...local, GIT_ALLOW_PROTOCOL: 'file' },
          });
        };
        const { prepare } = require('./.github/scripts/pr-objects.cjs');
        process.chdir(dirname(project));
        Object.assign(process.env, { FF_BASE: base, FF_HEAD: head, FF_TOKEN: token });
        const context = {
          serverUrl: 'https://github.com', repo: { owner: 'example', repo: 'project' },
          payload: { pull_request: { head: { sha: head }, base: { sha: base } } },
        };
        try {
          prepare({ context, core: { setSecret: value => assert.equal(value, auth) } });
          assert(bare);
        } finally {
          if (bare) {
            assert.deepEqual(probes, [bare, bare]);
            assert(!existsSync(bare));
          }
        }
        JS;

        $command = ['node', '-e', $script, $partial, $base, $head, $fetch ? 'file' : 'omit'];

        return self::process(dirname(__DIR__, 2), $command);
    }

    /** Preserves Git's raw output, including NUL delimiters and unusual path bytes. */
    private static function git(string $directory, string ...$arguments): string
    {
        return self::process($directory, ['git', ...$arguments])->mustRun()->getOutput();
    }

    /** Forbids implicit downloads and isolates Git from local credentials and user configuration. */
    private static function process(string $directory, array $command, string $protocol = 'none'): Process
    {
        return new Process($command, $directory, [
            'GH_TOKEN' => false, 'GITHUB_TOKEN' => false, 'GH_HOST' => false,
            'GIT_ALLOW_PROTOCOL' => $protocol, 'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_AUTHOR_NAME' => 'Fixture', 'GIT_COMMITTER_NAME' => 'Fixture',
            'GIT_AUTHOR_EMAIL' => 'fixture@example.org', 'GIT_COMMITTER_EMAIL' => 'fixture@example.org',
        ]);
    }
}
