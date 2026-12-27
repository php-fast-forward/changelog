<?php

declare(strict_types=1);

namespace FastForward\Changelog\Tests\Automation\VersionPullRequest\Factory;

use FastForward\Changelog\Automation\VersionPullRequest\Factory\VersionPullRequestInputFactory;
use FastForward\Changelog\Automation\VersionPullRequest\VersionPullRequestException;
use FastForward\Changelog\Automation\VersionPullRequest\VersionPullRequestInput;
use FastForward\Changelog\Automation\VersionPullRequest\VersionPullRequestResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(VersionPullRequestInputFactory::class)]
#[CoversClass(VersionPullRequestInput::class)]
#[CoversClass(VersionPullRequestResult::class)]
#[UsesClass(VersionPullRequestException::class)]
#[UsesClass(\FastForward\Changelog\Automation\Policy\GitHubEvidence::class)]
final class VersionPullRequestFactoriesTest extends TestCase
{
    #[Test]
    public function retainsTypedDefaultsCustomPresentationAndRemoteOutcome(): void
    {
        $factory = new VersionPullRequestInputFactory();
        $default = $factory->create();
        self::assertSame('main', $default->baseBranch);
        self::assertSame('changelog/version', $default->managedBranch);
        self::assertSame('github-actions[bot]', $default->automationActor);
        self::assertSame('chore(release): {repository} v{current_version} → v{next_version}', $default->title);
        self::assertFalse($default->dryRun);
        $custom = $factory->create('support/1.x', 'changelog/support-1.x', 'my-app[bot]', 'Update history', true);
        self::assertTrue($custom->dryRun);
        self::assertSame('my-app[bot]', $custom->automationActor);
        $value = new VersionPullRequestResult(
            'updated',
            7,
            'https://github.com/o/r/pull/7',
            str_repeat('a', 40),
            str_repeat('b', 64),
            null,
            true,
            ['maintenance'],
        );
        self::assertSame('updated', $value->status);
        self::assertSame(7, $value->prNumber);
        self::assertSame('https://github.com/o/r/pull/7', $value->url);
        self::assertSame(str_repeat('a', 40), $value->headSha);
        self::assertSame(str_repeat('b', 64), $value->planId);
        self::assertNull($value->version);
        self::assertTrue($value->maintenance);
        self::assertSame(['maintenance'], $value->diagnostics);
        self::assertNull((new VersionPullRequestResult('none'))->prNumber);
        self::assertSame('diagnostic', (new VersionPullRequestException('diagnostic'))->getMessage());
    }

    /** A qualification is usable only as an explicit PR and immutable-head pair. */
    #[Test]
    #[TestWith([null, 'a'])]
    #[TestWith([0, ''])]
    #[TestWith([-1, ''])]
    #[TestWith([7, ''])]
    #[TestWith([7, 'main'])]
    public function rejectsIncompleteRefreshBinding(?int $number, string $head): void
    {
        $this->expectException(VersionPullRequestException::class);
        (new VersionPullRequestInputFactory())->create(expectedPullRequest: $number, expectedHeadSha: $head);
    }

    /** The optional bound operation preserves the exact qualified identity without changing ordinary defaults. */
    #[Test]
    public function retainsQualifiedRefreshBinding(): void
    {
        $factory = new VersionPullRequestInputFactory();
        self::assertNull($factory->create()->expectedPullRequest);
        self::assertSame('', $factory->create()->expectedHeadSha);
        $input = $factory->create(expectedPullRequest: 7, expectedHeadSha: str_repeat('a', 40));
        self::assertSame(7, $input->expectedPullRequest);
        self::assertSame(str_repeat('a', 40), $input->expectedHeadSha);
    }

    /** Templates have a separate finite bound; final rendering still applies the ordinary PR title limit. */
    #[Test]
    #[TestWith(['current_version', 1007])]
    #[TestWith(['repository', 1012])]
    #[TestWith(['repository_name', 1007])]
    #[TestWith(['next_version', 1010])]
    public function acceptsBoundedTemplatesLongerThanLiteralTitles(string $placeholder, int $literalBytes): void
    {
        $title = str_repeat('a', $literalBytes) . '{' . $placeholder . '}';

        $input = (new VersionPullRequestInputFactory())->create(title: $title);

        self::assertSame(1024, strlen($input->title));
        self::assertSame($title, $input->title);
    }

    /** Known placeholders do not permit unbounded templates or presentation controls. */
    #[Test]
    #[TestWith(['oversized'])]
    #[TestWith(["{current_version}\nsecret"])]
    public function rejectsUnsafeTitleTemplates(string $title): void
    {
        $this->expectException(VersionPullRequestException::class);
        (new VersionPullRequestInputFactory())->create(
            title: 'oversized' === $title ? str_repeat('a', 1008) . '{current_version}' : $title,
        );
    }

    #[Test]
    #[TestWith(['main', 'main', 'github-actions[bot]', 'title'])]
    #[TestWith(['../main', 'changelog/version', 'github-actions[bot]', 'title'])]
    #[TestWith(['main', 'changelog//version', 'github-actions[bot]', 'title'])]
    #[TestWith(['main', 'changelog/version/', 'github-actions[bot]', 'title'])]
    #[TestWith(['main', 'changelog/version.', 'github-actions[bot]', 'title'])]
    #[TestWith(['main', 'changelog/.hidden', 'github-actions[bot]', 'title'])]
    #[TestWith(['main', 'changelog/version.lock', 'github-actions[bot]', 'title'])]
    #[TestWith(['main', 'changelog/version', 'human', 'title'])]
    #[TestWith(['main', 'changelog/version', 'github-actions[bot]', ''])]
    #[TestWith(['main', 'changelog/version', 'github-actions[bot]', "title\nsecret"])]
    #[TestWith(['main', 'changelog/version', 'github-actions[bot]', 'long'])]
    #[TestWith(['long', 'changelog/version', 'github-actions[bot]', 'title'])]
    public function rejectsUnsafeAutomationSettings(string $base, string $branch, string $actor, string $title): void
    {
        $this->expectException(VersionPullRequestException::class);
        (new VersionPullRequestInputFactory())->create(
            'long' === $base ? str_repeat('a', 256) : $base,
            $branch,
            $actor,
            'long' === $title ? str_repeat('a', 257) : $title,
        );
    }
}
