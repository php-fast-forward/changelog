<?php

declare(strict_types=1);

/**
 * @copyright Copyright (c) 2026 Felipe Sayao Lobato Abreu <github@mentordosnerds.com>
 * @license https://opensource.org/licenses/MIT MIT License
 * @see https://github.com/php-fast-forward/changelog
 */

namespace FastForward\Changelog\Tests\Packaging;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\WithEnvironmentVariable;
use PHPUnit\Framework\TestCase;

/** Verifies the published archive contract independently of the development autoloader. */
#[CoversNothing]
final class PackagingTest extends TestCase
{
    /** An empty build output must never select the committed executable. */
    #[WithEnvironmentVariable('CHANGELOG_PHAR_CANDIDATE', '')]
    public function testEmptyCandidateCannotFallBackToCommittedPhar(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('PHAR candidate must be a regular file.');
        (new PackagingFixture())->archive();
    }

    /** Every public Action must find the same executable in the exported tree. */
    public function testArchiveContainsPublicActionsRuntimeAndSkillWithoutDevelopmentFiles(): void
    {
        $fixture = new PackagingFixture();
        $archive = $fixture->archive();
        $package = $fixture->root . '/package';
        $entries = preg_split('/\R/', trim($fixture->run(['tar', '-tf', $archive])['stdout']));
        foreach (['.agents/', '.claude/', 'scripts/', 'tests/', 'worker/', 'docs/', 'src/', 'bin/'] as $excluded) {
            $leaks = array_filter($entries, static fn(string $file): bool => str_starts_with($file, $excluded));
            self::assertSame([], $leaks, $excluded);
        }

        $actions = array_map(
            static fn(string $operation): string => '.github/actions/' . $operation . '/action.yml',
            ['check', 'dependabot', 'history', 'pr-status', 'publish', 'version'],
        );
        $github = array_values(array_filter(
            $entries,
            static fn(string $file): bool => str_starts_with($file, '.github/') && !str_ends_with($file, '/'),
        ));
        sort($github, SORT_STRING);
        $githubFiles = [...$actions, '.github/actions/checkout-scope/action.yml',
            '.github/actions/dependabot-dispatch/action.yml', '.github/actions/github-auth/action.yml',
            '.github/actions/pr-comparison/action.yml', '.github/scripts/dependabot-dispatch.cjs',
            '.github/scripts/pr-checkout.cjs', '.github/scripts/pr-objects.cjs'];
        sort($githubFiles, SORT_STRING);
        self::assertSame($githubFiles, $github);

        $files = [...$githubFiles, 'composer.json', 'composer.lock', 'LICENSE', 'dist/changelog'];
        foreach (array_keys($fixture->snapshot($fixture->source . '/resources')) as $file) {
            $files[] = 'resources/' . $file;
        }

        foreach ($files as $file) {
            self::assertContains($file, $entries);
            $expected = 'dist/changelog' === $file && null !== $fixture->candidate
                ? $fixture->candidate : $fixture->source . '/' . $file;
            self::assertSame(hash_file('sha256', $expected), hash_file('sha256', $package . '/' . $file), $file);
        }
        foreach ($actions as $action) {
            self::assertSame(
                realpath($package . '/dist/changelog'),
                realpath(dirname($package . '/' . $action) . '/../../../dist/changelog'),
                $action,
            );
        }
        foreach (['checkout-scope' => 'pr-checkout', 'dependabot-dispatch' => 'dependabot-dispatch',
            'pr-comparison' => 'pr-objects'] as $action => $script) {
            self::assertSame(
                realpath($package . '/.github/scripts/' . $script . '.cjs'),
                realpath($package . '/.github/actions/' . $action . '/../../scripts/' . $script . '.cjs'),
                'Downloaded helper actions must find their trusted scripts outside the consumer workspace.',
            );
        }
        $skill = 'resources/skills/fast-forward-changelog';
        $skillFiles = $fixture->snapshot($fixture->source . '/' . $skill);
        self::assertGreaterThanOrEqual(6, count($skillFiles));
        foreach (array_keys($skillFiles) as $file) {
            $path = $skill . '/' . $file;
            self::assertFalse(is_link($fixture->source . '/' . $path), $path);
            self::assertContains($path, $entries);
            self::assertSame(
                file_get_contents($fixture->source . '/' . $path),
                $fixture->run(['tar', '-xOf', $archive, $path])['stdout'],
                $path,
            );
        }
    }

    /** Runs both native Composer paths against independent installations. */
    public static function installations(): array
    {
        return ['local' => [false], 'global' => [true]];
    }

    /** Composer must mirror the archive without exporting development dependencies or services. */
    #[DataProvider('installations')]
    public function testComposerExposesOnlyTheCompiledRuntime(bool $global): void
    {
        $fixture = new PackagingFixture($global);
        $fixture->install();
        $vendor = $fixture->installation . '/vendor';
        $package = $fixture->package;
        $data = json_decode(file_get_contents($vendor . '/composer/installed.json'), true, flags: JSON_THROW_ON_ERROR);
        $names = array_column($data['packages'] ?? $data, 'name');
        self::assertSame(['fast-forward/changelog'], $names);
        self::assertFalse(is_link($package));
        self::assertDirectoryDoesNotExist($package . '/vendor');
        self::assertSame($fixture->snapshot($fixture->root . '/package'), $fixture->snapshot($package));
        $metadata = json_decode(file_get_contents($package . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('project', $metadata['type']);
        self::assertSame('resources/skills', $metadata['extra']['skills']['source']);
        self::assertNotNull($metadata['suggest']['llm/skills']);
        $skill = '/resources/skills/fast-forward-changelog';
        self::assertSame($fixture->snapshot($fixture->source . $skill), $fixture->snapshot($package . $skill));
        self::assertStringStartsWith(
            "---\nname: fast-forward-changelog\n",
            file_get_contents($package . $skill . '/SKILL.md'),
        );

        $visibility = $fixture->run([
            PHP_BINARY, '-r',
            'require $argv[1]; echo class_exists("FastForward\\\\Changelog\\\\Console\\\\Changelog") ? "exported" : "private";',
            $vendor . '/autoload.php',
        ], $fixture->installation);
        self::assertSame('private', $visibility['stdout']);
        self::assertFileExists($fixture->binary);

        if ('Windows' !== PHP_OS_FAMILY) {
            $fixture->run([$fixture->binary, 'list', '--raw', '--no-interaction', '--no-ansi']);
        }

        $this->assertRuntimeIsolation($fixture);
        $listing = $fixture->cli(['list', '--raw'])['stdout'];
        $fixture->cli(['--help']);
        foreach ([
            'add',
            'check',
            'status',
            'version',
            'notes',
            'publish',
            'backfill',
            'format',
            'github',
            'install',
        ] as $command) {
            self::assertMatchesRegularExpression('/^' . $command . '\s/m', $listing);
            self::assertStringNotContainsString('changelog:' . $command, $listing);
            $fixture->cli(['help', $command]);
        }
    }

    /** Injects failing loaders and a provider, restoring all temporary substitutions on failure. */
    private function assertRuntimeIsolation(PackagingFixture $fixture): void
    {
        $nested = $fixture->package . '/vendor';
        mkdir($nested, 0700);
        file_put_contents($nested . '/autoload.php', "<?php throw new RuntimeException('Nested loader executed.');\n");
        try {
            $fixture->cli(['list', '--raw']);
        } finally {
            unlink($nested . '/autoload.php');
            rmdir($nested);
        }

        $loader = $fixture->installation . '/vendor/autoload.php';
        $identity = $fixture->run([
            PHP_BINARY, '-r',
            <<<'PHP'
            require $argv[1];
            $name = 'fast-forward/changelog';
            echo json_encode([
                'package' => $name,
                'version' => Composer\InstalledVersions::getPrettyVersion($name),
                'reference' => Composer\InstalledVersions::getReference($name),
            ]);
            PHP,
            $loader,
        ]);
        $source = json_decode($identity['stdout'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('0.6.0', $source['version']);
        self::assertStringContainsString($source['version'], $fixture->cli(['--version'])['stdout']);
        $original = file_get_contents($loader);
        file_put_contents($loader, "<?php throw new RuntimeException('Consumer loader executed.');\n");
        try {
            self::assertSame($source, $fixture->skill(['--dry-run'])['source']);
        } finally {
            file_put_contents($loader, $original);
        }

        $provider = $fixture->package . '/src/Container/ServiceProvider/ChangelogServiceProvider.php';
        mkdir(dirname($provider), 0700, true);
        file_put_contents($provider, "<?php throw new RuntimeException('External source executed.');\n");
        try {
            $fixture->cli(['status', '--source=tags']);
        } finally {
            unlink($provider);
        }
    }

    /** Incompatible host metapackages must leave the compiled command loader intact. */
    public function testHostConstraintsDoNotAffectThePrivateRuntime(): void
    {
        $fixture = new PackagingFixture();
        $fixture->install(hostConflict: true);
        $listing = $fixture->run(
            [PHP_BINARY, $fixture->binary, 'list', '--raw', '--no-interaction', '--no-ansi'],
            $fixture->installation,
        );
        self::assertStringContainsString('skill:install', $listing['stdout']);
    }

    /** The source entrypoint must route bootstrap warnings to stderr even with display_errors enabled. */
    public function testAutoloadDiagnosticsStayOutOfMachineOutput(): void
    {
        $fixture = new PackagingFixture();
        $loader = $fixture->root . '/diagnostic-autoload.php';
        file_put_contents(
            $loader,
            "<?php\ntrigger_error('Synthetic autoload diagnostic.', E_USER_WARNING);\nrequire "
            . var_export($fixture->source . '/vendor/autoload.php', true) . ";\n",
        );
        $result = $fixture->run([
            PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=-1', '-r',
            <<<'PHP'
            $_composer_autoload_path = $argv[1];
            $entry = $argv[2];
            $_SERVER['argv'] = [$entry, 'status', '--json', '--source=tags', '--no-interaction'];
            require $entry;
            PHP,
            $loader, $fixture->source . '/bin/changelog',
        ]);
        $summary = json_decode($result['stdout'], true, flags: JSON_THROW_ON_ERROR);
        self::assertNotNull($summary['mode']);
        self::assertStringContainsString('Synthetic autoload diagnostic.', $result['stderr']);
    }
}
