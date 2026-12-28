<?php

declare(strict_types=1);

namespace FastForward\Changelog\Tests\Phar;

use FilesystemIterator;
use Phar;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/** Exercises the standalone CLI in disposable consumer projects. */
#[CoversNothing]
final class ChangelogTest extends TestCase
{
    private const array ENVIRONMENT = [
        'GIT_DIR' => false, 'GIT_WORK_TREE' => false, 'GIT_INDEX_FILE' => false,
        'GIT_COMMON_DIR' => false, 'GIT_OBJECT_DIRECTORY' => false,
        'GIT_ALTERNATE_OBJECT_DIRECTORIES' => false, 'GIT_CONFIG_COUNT' => false,
        'GIT_CONFIG_PARAMETERS' => false, 'GIT_CONFIG' => false,
        'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_CONFIG_GLOBAL' => PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null',
        'FF_CHANGELOG_TOKEN' => false, 'GITHUB_TOKEN' => false, 'GH_TOKEN' => false,
    ];

    private string $artifact;
    private string $temporary;
    private string $project;

    /** Resolve the executable before creating a project and a private extraction directory. */
    protected function setUp(): void
    {
        $candidate = getenv('CHANGELOG_PHAR_CANDIDATE');
        $path = false === $candidate ? dirname(__DIR__, 2) . '/dist/changelog' : $candidate;
        self::assertFileExists($path, 'Supply a PHAR candidate or build dist/changelog with Box.');
        $this->artifact = realpath($path);
        Phar::loadPhar($this->artifact, 'changelog-inspection.phar');

        $root = realpath(sys_get_temp_dir()) ?: sys_get_temp_dir();
        $this->temporary = $root . '/ff-phar-' . bin2hex(random_bytes(8));
        $this->project = $this->temporary . '/project';
        (new Filesystem())->mkdir($this->project, 0700);
    }

    /** Restore write access to Git objects and remove only this test's workspace. */
    protected function tearDown(): void
    {
        if (isset($this->temporary) && is_dir($this->temporary)) {
            $filesystem = new Filesystem();
            $filesystem->chmod($this->temporary, 0700, 0000, true);
            $filesystem->remove($this->temporary);
        }
    }

    /** Check production files and resource bytes, allowing only Git checkout line-ending conversion. */
    public function testArchiveContainsExactResourcesAndProductionRuntime(): void
    {
        $source = dirname(__DIR__, 2);
        $resources = new RecursiveDirectoryIterator($source . '/resources', FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($resources) as $file) {
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($source) + 1));
            $bundled = 'phar://changelog-inspection.phar/' . $relative;
            self::assertFileExists($bundled, 'Bundled resource is absent: ' . $relative);
            $expected = file_get_contents($file->getPathname());
            $actual = file_get_contents($bundled);
            if ($expected !== $actual && str_replace("\r\n", "\n", $expected) === $actual) {
                $canonical = new Process(['git', '-C', $source, 'show', 'HEAD:' . $relative], env: self::ENVIRONMENT);
                $expected = $canonical->mustRun()->getOutput();
            }
            self::assertSame($expected, $actual, 'Bundled resource differs: ' . $relative
                . '; checkout=' . hash('sha256', $expected) . '/' . strlen($expected)
                . '; phar=' . hash('sha256', $actual) . '/' . strlen($actual)
                . '; crlf-only=' . (str_replace("\r\n", "\n", $expected) === $actual ? 'true' : 'false'));
        }
        foreach (['LICENSE', 'composer.json', 'composer.lock', 'vendor/autoload.php'] as $file) {
            self::assertFileExists(
                'phar://changelog-inspection.phar/' . $file,
                'Required runtime file missing: ' . $file,
            );
        }
        self::assertDirectoryDoesNotExist(
            'phar://changelog-inspection.phar/vendor/phpunit',
            'Development tooling must not be bundled.',
        );
    }

    /** Check discovery and failure exits, requiring source parity only for explicit candidates. */
    public function testCommandDiscoveryAndFailureExit(): void
    {
        self::assertStringContainsString('skill:install', $this->cli(['list', '--raw']));
        $this->cli(['not-a-command'], 1);
        if (false === getenv('CHANGELOG_PHAR_CANDIDATE')) {
            return;
        }

        $expected = $this->cliNames(dirname(__DIR__, 2) . '/bin/changelog');
        $actual = $this->cliNames($this->artifact);
        $missing = array_diff($expected, $actual);
        $unexpected = array_diff($actual, $expected);
        self::assertSame([], $missing, 'PHAR candidate is missing ' . implode(', ', $missing));
        self::assertSame([], $unexpected, 'PHAR candidate unexpectedly exposes ' . implode(', ', $unexpected));
    }

    /** Verify that preview is read-only and installation copies the bundled skill exactly. */
    public function testNativeSkillPreviewAndInstallation(): void
    {
        $preview = json_decode($this->cli(['skill:install', '--dry-run', '--json']), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('install', $preview['action']);
        self::assertDirectoryDoesNotExist($this->project . '/.agents', 'Skill dry run must not mutate the project.');

        $installed = json_decode($this->cli(['skill:install', '--json']), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('installed', $installed['state'], 'Bundled native skill did not install.');
        self::assertFileEquals(
            'phar://changelog-inspection.phar/resources/skills/fast-forward-changelog/SKILL.md',
            $this->project . '/.agents/skills/fast-forward-changelog/SKILL.md',
            'Installed skill bytes differ.',
        );
    }

    /** Exercise fragments and an explicit autoloading PHP template without writing version history. */
    public function testVersionPreviewExecutesTheConsumerTemplate(): void
    {
        $this->cli(['add', 'PHAR fixture change.', '--category=fixed', '--no-interaction']);
        $this->cli(['check', '--no-interaction']);
        file_put_contents($this->project . '/TemplateText.php', <<<'PHP'
            <?php
            namespace Fixture;
            final class TemplateText
            {
                public static function render(): string
                {
                    return 'PHAR callback template.';
                }
            }
            PHP);
        file_put_contents($this->project . '/template.php', <<<'PHP'
            <?php
            spl_autoload_register(static function ($class): void {
                if ($class === Fixture\TemplateText::class) {
                    require __DIR__ . '/TemplateText.php';
                }
            });
            $text = Fixture\TemplateText::render();
            file_put_contents(__DIR__ . '/template-loaded', $text);

            return ['introduction' => $text];
            PHP);
        $this->git(['init', '-q']);
        $this->git(['add', '.']);
        $this->git([
            '-c', 'commit.gpgsign=false', '-c', 'user.name=Fixture',
            '-c', 'user.email=fixture@example.invalid', '-c', 'core.hooksPath=' . $this->project . '/no-hooks',
            'commit', '-qm', 'Disposable fixture',
        ]);

        $this->cli([
            'version',
            '--dry-run',
            '--source=tags',
            '--repository=example/fixture',
            '--template=template.php',
            '--no-interaction',
        ]);
        self::assertStringEqualsFile(
            $this->project . '/template-loaded',
            'PHAR callback template.',
            'Explicit project PHP template and its autoload callback were not executed.',
        );
        self::assertFileDoesNotExist($this->project . '/CHANGELOG.md', 'Version dry run wrote history.');
    }

    /** Run Git in the isolated consumer and fail on any unsuccessful setup command. */
    private function git(array $arguments): void
    {
        (new Process(['git', ...$arguments], $this->project, self::ENVIRONMENT))->mustRun();
    }

    /** Collect names independently of ordering, descriptions and help formatting. */
    private function cliNames(string $executable): array
    {
        $json = $this->cli(['list', '--format=json'], executable: $executable);
        $list = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $names = [];
        foreach ($list['commands'] as $command) {
            $name = $command['name'];
            $names[] = $name;
            foreach (array_keys($command['definition']['arguments']) as $argument) {
                $names[] = "$name <$argument>";
            }
            foreach (array_keys($command['definition']['options']) as $option) {
                $names[] = "$name --$option";
            }
        }

        return $names;
    }

    /** Check exit status and shutdown cleanup in a directory private to this test. */
    private function cli(array $arguments, int $exit = 0, ?string $executable = null): string
    {
        $process = new Process(
            [
                PHP_BINARY, '-d', 'memory_limit=128M', '-d', 'sys_temp_dir=' . $this->temporary,
                $executable ?? $this->artifact, ...$arguments,
            ],
            $this->project,
            self::ENVIRONMENT,
        );
        $process->run();
        self::assertSame($exit, $process->getExitCode(), $process->getErrorOutput());
        $leftovers = glob($this->temporary . '/fast-forward-changelog-*');
        self::assertSame([], $leftovers, 'PHAR invocation left an extracted runtime behind.');

        return $process->getOutput();
    }
}
