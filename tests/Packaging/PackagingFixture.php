<?php

declare(strict_types=1);

/**
 * @copyright Copyright (c) 2026 Felipe Sayao Lobato Abreu <github@mentordosnerds.com>
 * @license https://opensource.org/licenses/MIT MIT License
 * @see https://github.com/php-fast-forward/changelog
 */

namespace FastForward\Changelog\Tests\Packaging;

use FilesystemIterator;
use InvalidArgumentException;
use PHPUnit\Framework\Assert;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** Keeps every process, Composer installation and Git transaction in a disposable project. */
final class PackagingFixture
{
    public readonly string $root;
    public readonly string $source;
    public readonly ?string $candidate;
    public readonly string $installation;
    public readonly string $consumer;
    public readonly string $binary;
    public readonly string $package;

    private readonly array $environment;
    private int $commands = 0;

    /** Creates isolated homes and selects the local or global Composer proxy. */
    public function __construct(
        private readonly bool $global = false,
    ) {
        $source = realpath(getenv('CHANGELOG_PACKAGING_ROOT') ?: dirname(__DIR__, 2));
        if (false === $source || !is_file($source . '/composer.json')) {
            throw new InvalidArgumentException('Supply the package checkout path.');
        }

        $candidate = getenv('CHANGELOG_PHAR_CANDIDATE');
        $this->candidate = false === $candidate ? null : $candidate;
        $this->source = $source;
        $this->root = sys_get_temp_dir() . '/changelog-packaging-' . bin2hex(random_bytes(8));
        $this->consumer = $this->root . '/consumer';
        $this->installation = $this->root . ($global ? '/composer-home' : '/local-installation');
        $this->binary = $this->installation . '/vendor/bin/changelog';
        $this->package = $this->installation . '/vendor/fast-forward/changelog';
        foreach (['home', 'tmp', 'ini', 'composer-cache', 'composer-home', 'local-installation', 'consumer'] as $name) {
            mkdir($this->root . '/' . $name, 0700, true);
        }

        $this->environment = $this->environment();
    }

    /** Only permits caches retained under an earlier temporary packaging fixture. */
    private function cacheDirectory(): string
    {
        $cache = getenv('CHANGELOG_PACKAGING_CACHE');
        if (false === $cache || '' === $cache) {
            return $this->root . '/composer-cache';
        }

        $requested = realpath($cache);
        $temporary = realpath(sys_get_temp_dir());
        if (false === $requested || false === $temporary
            || !str_starts_with($requested, $temporary . '/changelog-packaging-')
            || !str_ends_with($requested, '/composer-cache')) {
            throw new InvalidArgumentException('Only a previously generated disposable packaging cache may be reused.');
        }

        return $requested;
    }

    /** Excludes host credentials, Git configuration and consumer overrides from all child processes. */
    private function environment(): array
    {
        $values = getenv();
        foreach ([
            'GITHUB_TOKEN', 'GH_TOKEN', 'FF_CHANGELOG_TOKEN', 'GITHUB_OUTPUT', 'FF_CHANGELOG_INPUTS',
            'COMPOSER', 'COMPOSER_AUTH', 'COMPOSER_BIN_DIR', 'COMPOSER_VENDOR_DIR', 'COMPOSER_ROOT_VERSION',
            'COMPOSER_DISABLE_NETWORK', 'GIT_ASKPASS', 'SSH_ASKPASS', 'SSH_AUTH_SOCK', 'GIT_CONFIG_COUNT',
            'GIT_CONFIG_PARAMETERS', 'GIT_CONFIG', 'GIT_SSH', 'GIT_SSH_COMMAND', 'GIT_DIR', 'GIT_WORK_TREE',
        ] as $key) {
            unset($values[$key]);
        }

        // proc_open can drop an empty environment value and re-enable host extension discovery.
        if ('' === ($values['PHP_INI_SCAN_DIR'] ?? null)) {
            $values['PHP_INI_SCAN_DIR'] = $this->root . '/ini';
        }

        return [
            ...$values,
            'HOME' => $this->root . '/home',
            'COMPOSER_HOME' => $this->root . '/composer-home',
            'COMPOSER_CACHE_DIR' => $this->cacheDirectory(),
            'COMPOSER_AUTH' => '{}',
            'COMPOSER_NO_INTERACTION' => '1',
            'COMPOSER_DISABLE_XDEBUG_WARN' => '1',
            'XDEBUG_MODE' => 'off',
            'XDG_CONFIG_HOME' => $this->root . '/home/config',
            'XDG_CACHE_HOME' => $this->root . '/home/cache',
            'TMPDIR' => $this->root . '/tmp',
            'TEMP' => $this->root . '/tmp',
            'TMP' => $this->root . '/tmp',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_CONFIG_GLOBAL' => 'Windows' === PHP_OS_FAMILY ? 'NUL' : '/dev/null',
            'GITHUB_API_URL' => 'https://api.example.invalid',
            'GIT_TERMINAL_PROMPT' => '0',
            'GIT_AUTHOR_NAME' => 'Packaging Fixture',
            'GIT_AUTHOR_EMAIL' => 'fixture@example.invalid',
            'GIT_COMMITTER_NAME' => 'Packaging Fixture',
            'GIT_COMMITTER_EMAIL' => 'fixture@example.invalid',
            'GIT_AUTHOR_DATE' => '2026-01-01T00:00:00+00:00',
            'GIT_COMMITTER_DATE' => '2026-01-01T00:00:00+00:00',
        ];
    }

    /** Runs structured arguments, retaining both streams on disk for failure diagnosis. */
    public function run(array $arguments, ?string $directory = null, int $expected = 0): array
    {
        $prefix = '1' === getenv('CHANGELOG_PACKAGING_DIRECT') ? [] : ['rtk', 'proxy'];
        $log = $this->root . '/command-' . ++$this->commands;
        $process = proc_open(
            [...$prefix, ...$arguments],
            [
                0 => ['file', 'Windows' === PHP_OS_FAMILY ? 'NUL' : '/dev/null', 'r'],
                1 => ['file', $log . '.out', 'w'],
                2 => ['file', $log . '.err', 'w'],
            ],
            $pipes,
            $directory ?? $this->consumer,
            $this->environment,
        );
        Assert::assertIsResource($process, 'Cannot launch fixture command in ' . $this->root);
        $exit = proc_close($process);
        $stdout = file_get_contents($log . '.out');
        $stderr = file_get_contents($log . '.err');
        Assert::assertSame($expected, $exit, implode(' ', $arguments) . "\n" . $log . "\n" . $stdout . $stderr);

        return ['stdout' => $stdout, 'stderr' => $stderr];
    }

    /** Invokes the installed binary with the disposable consumer as its working directory. */
    public function cli(array $arguments, int $expected = 0): array
    {
        return $this->run(
            [PHP_BINARY, $this->binary, ...$arguments, '--no-interaction', '--no-ansi'],
            expected: $expected,
        );
    }

    /** Captures exact CLI output and rejects mixed progress or malformed JSON. */
    public function summary(array $arguments): array
    {
        $value = json_decode($this->cli($arguments)['stdout'], true, flags: JSON_THROW_ON_ERROR);
        Assert::assertIsArray($value);
        Assert::assertArrayHasKey('mode', $value);
        Assert::assertNotNull($value['mode']);

        return $value;
    }

    /** Checks the native installer's distinct structured result. */
    public function skill(array $arguments = []): array
    {
        $result = $this->cli(['skill:install', ...$arguments, '--json']);
        $value = json_decode($result['stdout'], true, flags: JSON_THROW_ON_ERROR);
        Assert::assertIsArray($value);
        Assert::assertArrayHasKey('state', $value);
        Assert::assertNotNull($value['state']);

        return $value;
    }

    /** Returns the exact Git output, including any trailing newline. */
    public function git(string ...$arguments): string
    {
        return $this->run(['git', ...$arguments])['stdout'];
    }

    /** Compares file bytes independently of Git metadata and traversal order. */
    public function snapshot(?string $directory = null): array
    {
        $directory ??= $this->consumer;
        $state = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            $directory,
            FilesystemIterator::SKIP_DOTS,
        ));
        foreach ($files as $file) {
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($directory) + 1));
            if ($file->isFile() && !str_starts_with($relative, '.git/')) {
                $state[$relative] = hash_file('sha256', $file->getPathname());
            }
        }

        ksort($state);

        return $state;
    }

    /** Builds and extracts the actual Git archive, optionally substituting a candidate in the copy only. */
    public function archive(): string
    {
        $source = $this->root . '/archive-source';
        $target = $this->root . '/package';
        mkdir($source, 0700);
        mkdir($target, 0700);
        $files = $this->run(['git', 'ls-files', '--cached', '--others', '--exclude-standard', '-z'], $this->source);
        foreach (array_unique(explode("\0", $files['stdout'])) as $relative) {
            if ('' === $relative || !is_file($this->source . '/' . $relative)) {
                continue;
            }
            $file = $source . '/' . $relative;
            if (!is_dir(dirname($file))) {
                mkdir(dirname($file), 0700, true);
            }
            if (!copy($this->source . '/' . $relative, $file)) {
                Assert::fail('Cannot export package fixture file: ' . $relative);
            }
        }
        Assert::assertDirectoryDoesNotExist($source . '/vendor');

        if (null !== $this->candidate) {
            if (!is_file($this->candidate) || is_link($this->candidate)) {
                throw new InvalidArgumentException('PHAR candidate must be a regular file.');
            }
            Assert::assertTrue(copy($this->candidate, $source . '/dist/changelog'));
            chmod($source . '/dist/changelog', 0755);
        }

        $this->run(['git', 'init', '--initial-branch=main'], $source);
        $this->run(['git', 'add', '--all'], $source);
        $this->run(['git', '-c', 'commit.gpgsign=false', 'commit', '-m', 'Synthetic package archive'], $source);
        $archive = $this->root . '/package.tar';
        $this->run(['git', 'archive', '--format=tar', '--output=' . $archive, 'HEAD'], $source);
        $this->run(['tar', '-xf', $archive, '-C', $target]);

        return $archive;
    }

    /** Installs the actual archive, optionally alongside synthetic incompatible host constraints. */
    public function install(bool $hostConflict = false): void
    {
        $mode = getenv('CHANGELOG_PACKAGING_DEPENDENCIES') ?: 'highest';
        if (!in_array($mode, ['highest', 'lowest'], true)) {
            throw new InvalidArgumentException('CHANGELOG_PACKAGING_DEPENDENCIES must be highest or lowest.');
        }
        $this->archive();
        $manifest = [
            'name' => 'fixture/changelog-consumer',
            'type' => 'project',
            'license' => 'MIT',
            'repositories' => [[
                'type' => 'path',
                'url' => $this->root . '/package',
                'options' => ['symlink' => false, 'versions' => ['fast-forward/changelog' => '0.6.0']],
            ]],
            'require' => ['fast-forward/changelog' => '0.6.0'],
            'config' => ['allow-plugins' => false, 'platform' => ['php' => '8.3.0']],
        ];
        if ($hostConflict) {
            foreach (['symfony/console', 'php-di/php-di'] as $name) {
                $manifest['repositories'][] = [
                    'type' => 'package',
                    'package' => ['name' => $name, 'version' => '6.0.0', 'type' => 'metapackage'],
                ];
                $manifest['require'][$name] = '6.0.0';
            }
        }

        file_put_contents($this->installation . '/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $composer = $this->global ? ['composer', 'global'] : ['composer'];
        $cwd = $this->global ? $this->consumer : $this->installation;
        $lowest = !$hostConflict && 'lowest' === $mode;
        $this->run([
            ...$composer,
            $hostConflict || $lowest ? 'update' : 'install',
            '--no-dev', '--no-plugins', '--no-scripts', '--prefer-dist', '--no-interaction', '--no-progress',
            ...($lowest ? ['--prefer-lowest', '--prefer-stable'] : []),
        ], $cwd);
        $this->run([...$composer, 'check-platform-reqs', '--no-dev'], $cwd);
    }
}
