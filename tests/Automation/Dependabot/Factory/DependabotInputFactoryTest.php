<?php

declare(strict_types=1);

namespace FastForward\Changelog\Tests\Automation\Dependabot\Factory;

use FastForward\Changelog\Automation\Dependabot\DependabotInput;
use FastForward\Changelog\Automation\Dependabot\Factory\DependabotInputFactory;
use FastForward\Changelog\Automation\Policy\GitHubEvidence;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(DependabotInputFactory::class)]
#[CoversClass(DependabotInput::class)]
#[UsesClass(GitHubEvidence::class)]
final class DependabotInputFactoryTest extends TestCase
{
    #[Test]
    public function normalizesTrustedMetadataWithInclusiveDefaults(): void
    {
        $value = $this->factory()->create(
            7,
            str_repeat('a', 40),
            ['z/package', 'a/package', 'z/package'],
            'direct:production',
            'composer',
            [9, 2, 9],
        );
        self::assertSame(['a/package', 'z/package'], $value->packageNames);
        self::assertSame([2, 9], $value->securityAlertNumbers);
        self::assertSame(7, $value->pullRequest);
        self::assertSame(str_repeat('a', 40), $value->expectedHeadSha);
        self::assertSame('direct:production', $value->dependencyType);
        self::assertSame('composer', $value->ecosystem);
        self::assertTrue($value->includeDev);
        self::assertTrue($value->includeActions);
        $filtered = $this->factory()->create(
            8,
            str_repeat('a', 40),
            ['actions/checkout'],
            'direct:development',
            'github-actions',
            [],
            false,
            false,
        );
        self::assertFalse($filtered->includeDev);
        self::assertFalse($filtered->includeActions);
    }

    /** Preserves the verified metadata identity while adapting the upstream Actions ecosystem name. */
    #[Test]
    public function normalizesTheGitHubActionsMetadataOutput(): void
    {
        $value = $this->factory()->create(
            28,
            'abc69d66772c915005e256914d02616a442799aa',
            ['shivammathur/setup-php'],
            'direct:production',
            'github_actions',
        );

        self::assertSame(28, $value->pullRequest);
        self::assertSame('abc69d66772c915005e256914d02616a442799aa', $value->expectedHeadSha);
        self::assertSame(['shivammathur/setup-php'], $value->packageNames);
        self::assertSame('direct:production', $value->dependencyType);
        self::assertSame('github-actions', $value->ecosystem);
        self::assertTrue($value->includeActions);
    }

    /** Preserves the package and scope while using the canonical npm ecosystem for matching. */
    #[Test]
    public function normalizesTheNpmAndYarnMetadataOutput(): void
    {
        $value = $this->factory()->create(
            492,
            'debf2691773d65b5a8f990519df472b2658a5f83',
            ['@types/react'],
            'direct:development',
            'npm_and_yarn',
        );

        self::assertSame('npm', $value->ecosystem);
        self::assertSame(['@types/react'], $value->packageNames);
        self::assertSame('direct:development', $value->dependencyType);
    }

    /** Normalization must not weaken identity, scope, path or supported-token validation. */
    #[Test]
    #[TestWith([0, 'sha', [], 'unknown', 'Composer', []])]
    #[TestWith([0, 'valid', ['a/b'], 'direct:production', 'github_actions', []])]
    #[TestWith([7, 'short', ['a/b'], 'direct:production', 'github_actions', []])]
    #[TestWith([7, 'valid', ['a/b'], 'unknown', 'github_actions', []])]
    #[TestWith([7, 'valid', ['../body'], 'direct:production', 'github_actions', []])]
    #[TestWith([7, 'short', ['a/b'], 'indirect', 'composer', []])]
    #[TestWith([7, 'valid', [], 'indirect', 'composer', []])]
    #[TestWith([7, 'valid', ['a/b'], 'unknown', 'composer', []])]
    #[TestWith([7, 'valid', ['a/b'], 'indirect', 'composer?token=x', []])]
    #[TestWith([7, 'valid', ['a/b'], 'indirect', 'GitHub_Actions', []])]
    #[TestWith([7, 'valid', ['a/b'], 'indirect', 'github_Actions', []])]
    #[TestWith([7, 'valid', ['a/b'], 'indirect', 'github_actions ', []])]
    #[TestWith([7, 'valid', ['a/b'], 'indirect', 'github__actions', []])]
    #[TestWith([7, 'valid', ['a/b'], 'indirect', 'github_actions-extra', []])]
    #[TestWith([7, 'valid', ['a/b'], 'indirect', 'npm_and_yarn-extra', []])]
    #[TestWith([7, 'valid', ['bad`body'], 'indirect', 'composer', []])]
    #[TestWith([7, 'valid', ['../body'], 'indirect', 'composer', []])]
    #[TestWith([7, 'valid', [3], 'indirect', 'composer', []])]
    #[TestWith([7, 'valid', ['a/b'], 'indirect', 'composer', [0]])]
    #[TestWith([7, 'valid', ['a/b'], 'indirect', 'composer', ['4']])]
    public function invalidMetadataFailsBeforeAnyExternalEffect(
        int $number,
        string $sha,
        array $packages,
        string $type,
        string $ecosystem,
        array $alerts,
    ): void {
        $this->expectException(RuntimeException::class);
        $this->factory()->create(
            $number,
            'valid' === $sha ? str_repeat('a', 40) : $sha,
            $packages,
            $type,
            $ecosystem,
            $alerts,
        );
    }

    /** Only the verified skills route is supported for official Renovate; it never grants security classification. */
    #[Test]
    #[TestWith(['renovate[bot]', 'github-skills', 'direct:development', [], true])]
    #[TestWith(['renovate[bot]', 'composer', 'direct:development', [], false])]
    #[TestWith(['renovate[bot]', 'github-skills', 'direct:production', [], false])]
    #[TestWith(['renovate[bot]', 'github-skills', 'direct:development', [9], false])]
    #[TestWith(['foreign[bot]', 'github-skills', 'direct:development', [], false])]
    public function verifiesTheDependencyBotContract(
        string $bot,
        string $ecosystem,
        string $type,
        array $alerts,
        bool $valid,
    ): void {
        if (! $valid) {
            $this->expectException(RuntimeException::class);
        }
        $input = $this->factory()->create(
            7,
            str_repeat('a', 40),
            ['owner/package'],
            $type,
            $ecosystem,
            $alerts,
            bot: $bot,
        );
        self::assertSame($bot, $input->bot);
    }

    private function factory(): DependabotInputFactory
    {
        return new DependabotInputFactory();
    }
}
