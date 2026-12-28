<?php

declare(strict_types=1);

/**
 * @copyright Copyright (c) 2026 Felipe Sayao Lobato Abreu <github@mentordosnerds.com>
 * @license https://opensource.org/licenses/MIT MIT License
 * @see https://github.com/php-fast-forward/changelog
 */

namespace FastForward\Changelog\Tests\Packaging;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class ConsumerTest extends TestCase
{
    /** Both Composer proxies must preserve unrelated work through the entire Git transaction. */
    #[DataProviderExternal(PackagingTest::class, 'installations')]
    public function testGitReleaseFromContributionToPublicationEvidence(bool $global): void
    {
        $fixture = new PackagingFixture($global);
        $fixture->install();
        $this->assertDefaultAuthoring($fixture);
        $history = $this->prepareHistory($fixture);
        $index = $fixture->git('diff', '--cached', '--binary');
        $this->assertScopedContribution($fixture, $index, $history);
        $this->assertReadOnlyPlans($fixture);
        $this->assertApprovalRequired($fixture, $index);

        $preview = $fixture->summary(['version', '--dry-run', '--source=tags']);
        $applied = $fixture->summary(['version', '--source=tags']);
        self::assertSame('1.1.0', $applied['next_version']);
        $this->assertConsolidatedHistory($fixture, $preview['notes']);
        $this->assertNotesExport($fixture, $preview['notes']);
        self::assertSame($index, $fixture->git('diff', '--cached', '--binary'));
        self::assertSame("unrelated working edit\n", file_get_contents($fixture->consumer . '/working.txt'));
        self::assertIsString($applied['commit_message']);
        $fixture->git(
            'commit', '--only', '--message', $applied['commit_message'], '--',
            'CHANGELOG.md', '.changelog/committed.md', '.changelog/named.md',
        );
        self::assertSame($index, $fixture->git('diff', '--cached', '--binary'));
        $this->assertPublicationEvidence($fixture, $preview['notes']);
        self::assertSame("v0.9.0\nv1.0.0\n", $fixture->git('tag', '--list'));
        self::assertStringNotContainsString('executed-php-config', implode("\n", array_keys($fixture->snapshot())));
    }

    /** Unattended failures and ordinary authoring must leave existing consumer bytes untouched. */
    private function assertDefaultAuthoring(PackagingFixture $fixture): void
    {
        $before = $fixture->snapshot();
        $missing = $fixture->cli(['add'], 2);
        self::assertStringContainsString('Not enough arguments (missing: "message").', $missing['stderr']);
        self::assertSame($before, $fixture->snapshot());

        $consumer = $fixture->consumer;
        mkdir($consumer . '/.changelog', 0700);
        $poison = "<?php\nfile_put_contents(__DIR__ . '/executed-php-config', 'unexpected');\nthrow new RuntimeException('Implicit PHP configuration must not run.');\n";
        foreach (['changelog.php', '.changelog.php', '.ff-changelog.php', '.changelog/config.php'] as $name) {
            file_put_contents($consumer . '/' . $name, $poison);
        }
        $before = $fixture->snapshot();
        $fixture->cli(['add', 'Preserve <info>literal</info> Markdown.']);
        $after = $fixture->snapshot();
        $files = array_diff_key($after, $before);
        self::assertCount(1, $files);
        $path = array_key_first($files);
        self::assertStringStartsWith('.changelog/', $path);
        self::assertStringEndsWith('.md', $path);
        self::assertFileDoesNotExist($consumer . '/CHANGELOG.md');
        self::assertFileDoesNotExist($consumer . '/.changelog/release-plan.json');
        self::assertSame([], array_diff_assoc($before, $after));
        self::assertStringContainsString('<info>literal</info>', file_get_contents($consumer . '/' . $path));
        self::assertFileDoesNotExist($fixture->package . '/.changelog/' . basename($path));
        unlink($consumer . '/' . $path);
        $fixture->cli(['add'], 2);
    }

    /** Creates two stable tags, legacy pending notes and unrelated staged and unstaged edits. */
    private function prepareHistory(PackagingFixture $fixture): string
    {
        $consumer = $fixture->consumer;
        $fixture->git('init', '--initial-branch=main');
        $fixture->git('remote', 'add', 'origin', 'https://github.com/fixture/changelog.git');
        $fixture->git('config', 'user.name', 'Packaging Fixture');
        $fixture->git('config', 'user.email', 'fixture@example.invalid');
        $fixture->git('config', 'commit.gpgsign', 'false');
        file_put_contents($consumer . '/README.md', "Disposable consumer.\n");
        file_put_contents($consumer . '/staged.txt', "baseline staged file\n");
        file_put_contents($consumer . '/working.txt', "baseline working file\n");
        $changelog = $consumer . '/CHANGELOG.md';
        file_put_contents(
            $changelog,
            "# Changelog\n\n## [0.9.0] - 2025-12-01\n\n### Fixed\n\n- Prior fixture release.\n",
        );
        $fixture->git('add', '--all');
        $fixture->git('commit', '--message', 'test: prior release');
        $fixture->git('tag', 'v0.9.0');
        $intro = "# Changelog\n\nCustom fixture introduction.\n\n";
        $release = "## [1.0.0] - 2026-01-01\n\n### Added\n\n- Baseline fixture release.\n\n[1.0.0]: https://example.invalid/releases/v1.0.0\n";
        file_put_contents($changelog, $intro . $release);
        $fixture->git('add', '--', 'CHANGELOG.md');
        $fixture->git('commit', '--message', 'test: current release');
        $fixture->git('tag', 'v1.0.0');
        $pending = <<<'MD'
            <!-- fast-forward-changelog:release {"version":"unreleased"} -->
            ## [Unreleased]

            <!-- fast-forward-changelog:category fixed -->
            ### Bug fixes

            - Preserve legacy  pending descriptions.
            <!-- fast-forward-changelog:end-release -->

            Preserve trailing  legacy prose.
            MD;
        $history = $intro . $pending . "\n\n" . $release;
        file_put_contents($changelog, $history);
        $fixture->git('add', '--', 'CHANGELOG.md');
        $fixture->git('commit', '--message', 'test: legacy pending notes');
        file_put_contents($consumer . '/staged.txt', "unrelated staged edit\n");
        file_put_contents($consumer . '/working.txt', "unrelated working edit\n");
        $fixture->git('add', '--', 'staged.txt');

        return $history;
    }

    /** Explicit names cannot collide, and only the requested fragment may enter the commit. */
    private function assertScopedContribution(PackagingFixture $fixture, string $index, string $history): void
    {
        $base = trim($fixture->git('rev-parse', 'HEAD'));
        $fixture->cli([
            'add',
            "A deterministic <info>literal</info> contribution.\n\n### Fixed\n\nKeep this title inside Added.",
            '--name=named.md',
        ]);
        $path = $fixture->consumer . '/.changelog/named.md';
        $fragment = file_get_contents($path);
        $fixture->cli(['add', 'Do not overwrite.', '--name=named.md'], 1);
        self::assertSame($fragment, file_get_contents($path));
        self::assertSame($base, trim($fixture->git('rev-parse', 'HEAD')));
        $fixture->cli([
            'add', 'Only this fragment belongs in the commit.', '--category=fixed', '--type=patch',
            '--name=committed.md', '--commit', '--commit-message=test: scoped fragment',
        ]);
        self::assertSame(".changelog/committed.md\n", $fixture->git('show', '--pretty=format:', '--name-only', 'HEAD'));
        self::assertSame("test: scoped fragment\n", $fixture->git('log', '-1', '--format=%s'));
        self::assertSame($index, $fixture->git('diff', '--cached', '--binary'));
        self::assertSame("unrelated working edit\n", file_get_contents($fixture->consumer . '/working.txt'));
        self::assertSame($history, file_get_contents($fixture->consumer . '/CHANGELOG.md'));
        $fixture->cli(['check', '--since=' . $base]);
    }

    /** Status and version must agree, while backfill and format must leave fragments alone. */
    private function assertReadOnlyPlans(PackagingFixture $fixture): void
    {
        $before = $fixture->snapshot();
        $status = $fixture->summary(['status', '--json', '--source=tags']);
        $preview = $fixture->summary(['version', '--dry-run', '--source=tags']);
        self::assertSame('release', $status['mode']);
        self::assertSame('1.0.0', $status['current_version']);
        self::assertSame('1.1.0', $status['next_version']);
        foreach ([
            'mode',
            'current_version',
            'next_version',
            'impact',
            'consumed',
            'historical_versions',
            'notes',
        ] as $key) {
            self::assertSame($status[$key], $preview[$key], $key);
        }
        self::assertSame(['0.9.0'], $preview['historical_versions']);
        self::assertStringContainsString('<info>literal</info>', $preview['notes']);
        $fixture->cli(['version', '--check', '--source=tags'], 1);
        foreach (['backfill' => ['0.9.0'], 'format' => []] as $operation => $historicalVersions) {
            $plan = $fixture->summary([$operation, '--dry-run', '--source=tags']);
            self::assertNull($plan['next_version']);
            self::assertSame([], $plan['consumed']);
            self::assertSame($historicalVersions, $plan['historical_versions']);
            $fixture->cli([$operation, '--check', '--source=tags'], 1);
        }
        $fixture->cli(['version', '--dry-run', '--check', '--source=tags'], 2);
        self::assertSame($before, $fixture->snapshot());
    }

    /** Rejects consolidation until the remaining fragment is committed without touching the index. */
    private function assertApprovalRequired(PackagingFixture $fixture, string $index): void
    {
        $before = $fixture->snapshot();
        $fixture->cli(['version', '--source=tags'], 1);
        self::assertSame($before, $fixture->snapshot());
        self::assertSame($index, $fixture->git('diff', '--cached', '--binary'));
        $fixture->git('add', '--', '.changelog/named.md');
        $fixture->git('commit', '--only', '--message', 'test: approve pending fragment', '--', '.changelog/named.md');
        self::assertSame(".changelog/named.md\n", $fixture->git('show', '--pretty=format:', '--name-only', 'HEAD'));
        self::assertSame($index, $fixture->git('diff', '--cached', '--binary'));
    }

    /** Checks exact consumed paths, journal cleanup and legacy Markdown preservation. */
    private function assertConsolidatedHistory(PackagingFixture $fixture, string $notes): void
    {
        $consumer = $fixture->consumer;
        foreach (['named.md', 'committed.md', 'release-plan.json'] as $file) {
            self::assertFileDoesNotExist($consumer . '/.changelog/' . $file);
        }
        self::assertSame([], glob($consumer . '/.git/changelog-release-plan*.json'));
        $history = file_get_contents($consumer . '/CHANGELOG.md');
        self::assertStringNotContainsString('fast-forward-changelog:', $history);
        self::assertStringNotContainsString('## [Unreleased]', $history);
        self::assertSame(1, substr_count($notes, 'Preserve legacy  pending descriptions.'));
        self::assertSame(1, substr_count($notes, 'Preserve trailing  legacy prose.'));
        self::assertStringNotContainsString('### Bug fixes', $notes);
        self::assertSame(1, preg_match_all('/^### Fixed$/m', $notes));
        self::assertStringContainsString("  ### Fixed\n\n  Keep this title inside Added.", $notes);
        self::assertSame(
            "D\t.changelog/committed.md\nD\t.changelog/named.md\nM\tCHANGELOG.md\n",
            $fixture->git('diff', '--name-status', '--', 'CHANGELOG.md', '.changelog'),
        );
    }

    /** Verifies exact note bytes and rejection of existing or managed output paths. */
    private function assertNotesExport(PackagingFixture $fixture, string $notes): void
    {
        self::assertSame($notes, $fixture->cli(['notes', '1.1.0', '--source=tags'])['stdout']);
        self::assertSame($notes, $fixture->cli(['notes', '--source=tags'])['stdout']);
        $fixture->cli(['notes', '1.1.0', '-o', 'release-notes.md', '-s', 'tags']);
        self::assertSame($notes, file_get_contents($fixture->consumer . '/release-notes.md'));
        $before = $fixture->snapshot();
        foreach (['release-notes.md', 'CHANGELOG.md', '.changelog/new-fragment.md'] as $output) {
            $fixture->cli(['notes', '1.1.0', '--output=' . $output, '--source=tags'], 2);
        }
        self::assertSame($before, $fixture->snapshot());
    }

    /** Validates the committed evidence through source services in the disposable checkout. */
    private function assertPublicationEvidence(PackagingFixture $fixture, string $notes): void
    {
        $approved = trim($fixture->git('rev-parse', 'HEAD'));
        $proof = $fixture->run([
            PHP_BINARY, '-d', 'display_errors=stderr', '-r',
            <<<'PHP'
            require $argv[1];
            $container = \FastForward\Container\container(
                \FastForward\Config\config(['changelog' => ['temporary_directory' => $argv[3]]]),
                \FastForward\Changelog\Container\ServiceProvider\ChangelogServiceProvider::class,
            );
            $options = $container->get(\FastForward\Changelog\Release\Factory\ReleaseOptionsFactoryInterface::class)
                ->create(['source' => 'tags']);
            $evidence = $container->get(\FastForward\Changelog\Validator\PublicationEvidenceValidatorInterface::class)
                ->validate($options, $argv[2]);
            echo json_encode(['version' => $evidence->version, 'tag' => $evidence->tag, 'notes' => $evidence->notes], JSON_THROW_ON_ERROR);
            PHP,
            $fixture->source . '/vendor/autoload.php',
            $approved,
            realpath($fixture->root . '/tmp'),
        ]);
        self::assertSame(
            ['version' => '1.1.0', 'tag' => 'v1.1.0', 'notes' => $notes],
            json_decode($proof['stdout'], true, flags: JSON_THROW_ON_ERROR),
        );
    }

    /** A non-Git release must leave only the history and remove its private journal. */
    public function testNonGitReleaseCleansUpItsJournal(): void
    {
        $fixture = new PackagingFixture();
        $fixture->install();
        $fixture->cli(
            ['add', 'Release output stays readable.', '--category=fixed', '--type=patch', '--name=plain-history.md'],
        );
        $preview = $fixture->summary(['version', '--dry-run', '--source=tags']);
        self::assertSame('0.0.1', $preview['next_version']);
        self::assertFileDoesNotExist($fixture->consumer . '/CHANGELOG.md');
        $applied = $fixture->summary(['version', '--source=tags']);
        self::assertSame($preview['next_version'], $applied['next_version']);
        self::assertSame(['CHANGELOG.md'], array_keys($fixture->snapshot()));
        self::assertStringNotContainsString(
            'fast-forward-changelog:',
            file_get_contents($fixture->consumer . '/CHANGELOG.md'),
        );
        self::assertSame($preview['notes'], $fixture->cli(['notes', '--source=tags'])['stdout']);
        self::assertSame([], glob($fixture->root . '/tmp/fast-forward-changelog/*/release-plan.json'));
    }
}
