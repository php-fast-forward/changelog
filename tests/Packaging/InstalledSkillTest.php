<?php

declare(strict_types=1);

/**
 * @copyright Copyright (c) 2026 Felipe Sayao Lobato Abreu <github@mentordosnerds.com>
 * @license https://opensource.org/licenses/MIT MIT License
 * @see https://github.com/php-fast-forward/changelog
 */

namespace FastForward\Changelog\Tests\Packaging;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/** Exercises the examples and native installer shipped with the Composer package. */
#[CoversNothing]
final class InstalledSkillTest extends TestCase
{
    /** The shipped example needs the source loader and must preserve files on invalid input or collision. */
    public function testContributionExampleHandlesInputAndFilesystemFailures(): void
    {
        $fixture = new PackagingFixture();
        $fixture->install();
        $consumer = $fixture->consumer;
        $example = [
            PHP_BINARY,
            $fixture->package . '/resources/skills/fast-forward-changelog/examples/contribution.php',
            $fixture->source . '/vendor/autoload.php',
        ];
        $before = $fixture->snapshot();
        $fixture->run($example, expected: 2);
        $fixture->run([...$example, $consumer . '/absent'], expected: 2);
        self::assertSame($before, $fixture->snapshot());

        $result = $fixture->run([...$example, $consumer], $fixture->installation);
        self::assertSame("Contribution example PASS\n", $result['stdout']);
        $after = $fixture->snapshot();
        self::assertSame(['.changelog/php-api-example.md'], array_keys($after));
        $collision = $fixture->run([...$example, $consumer], $fixture->installation, 255);
        self::assertStringContainsString('existing', $collision['stderr']);
        self::assertSame($after, $fixture->snapshot());
        $fixture->cli(['check']);

        $blocked = $consumer . '/blocked';
        mkdir($blocked, 0700);
        file_put_contents($blocked . '/.changelog', "Existing application file.\n");
        $before = $fixture->snapshot($blocked);
        $failure = $fixture->run([...$example, $blocked], $fixture->installation, 255);
        self::assertStringContainsString('Cannot create fragment', $failure['stderr']);
        self::assertSame($before, $fixture->snapshot($blocked));
    }

    /** The documented CLI contribution must pass its committed comparison and a read-only preview. */
    public function testDocumentedContributionAndPreview(): void
    {
        $fixture = new PackagingFixture();
        $fixture->install();
        $fixture->git('init', '--initial-branch=main');
        $fixture->git('commit', '--allow-empty', '--message', 'Synthetic contribution baseline');
        $fixture->git('update-ref', 'refs/remotes/origin/main', 'HEAD');
        $fixture->cli(['add', 'Preserves meaningful Markdown spaces when parsing fragments.', '--category=fixed']);
        $fixture->cli(['check']);
        $fixture->git('add', '--', '.changelog');
        $fixture->git('commit', '--message', 'Synthetic documented contribution');
        $fixture->cli(['check', '--since=origin/main']);
        $before = $fixture->snapshot();
        $fixture->summary(['status', '--json', '--source=tags']);
        self::assertSame($before, $fixture->snapshot());
    }

    /** Checks the initial preview, installed bytes, receipt and idempotent second installation. */
    public function testNativeInstallationMatchesReceiptAndCanBeRepeated(): void
    {
        $fixture = new PackagingFixture();
        $fixture->install();
        $before = $fixture->snapshot();
        self::assertSame('install', $fixture->skill(['--dry-run'])['action']);
        self::assertSame($before, $fixture->snapshot());
        self::assertSame('installed', $fixture->skill()['state']);

        $native = $fixture->consumer . '/.agents/skills/fast-forward-changelog';
        $receipt = json_decode(
            file_get_contents($native . '/.fast-forward-install.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertNotEmpty($receipt['files']);
        foreach ($receipt['files'] as $path => $hash) {
            self::assertSame($hash, hash_file('sha256', $native . '/' . $path), $path);
        }
        $installed = $fixture->snapshot();
        self::assertSame('current', $fixture->skill(['--check'])['state']);
        self::assertSame('current', $fixture->skill()['state']);
        self::assertSame($installed, $fixture->snapshot());
    }
}
