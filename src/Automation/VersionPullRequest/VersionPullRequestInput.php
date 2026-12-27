<?php

declare(strict_types=1);

/**
 * Standalone changeset and changelog tooling for Fast Forward PHP packages.
 *
 * This file is part of the fast-forward/changelog project.
 *
 * @copyright Copyright (c) 2026 Felipe Sayao Lobato Abreu <github@mentordosnerds.com>
 * @license https://opensource.org/licenses/MIT MIT License
 * @see https://github.com/php-fast-forward/changelog
 * @see https://datatracker.ietf.org/doc/html/rfc2119
 */

namespace FastForward\Changelog\Automation\VersionPullRequest;

/** Contains exclusive automation settings supplied by trusted composition, never head configuration. */
final readonly class VersionPullRequestInput
{
    /** Bounds literal and fully resolved PR titles without permitting presentation controls. */
    public const int MAX_TITLE_BYTES = 256;

    /** Allows bounded placeholder templates to shrink before applying the final title limit. */
    public const int MAX_TEMPLATE_BYTES = 1024;

    /**
     * Captures the managed branch policy; its factory MUST validate Git refs and presentation limits.
     *
     * @param string $baseBranch          Trusted release-line branch that supplies the fresh source base.
     * @param string $managedBranch       Exclusive automation branch reserved for the generated version PR.
     * @param string $automationActor     Canonical GitHub Bot login required to own and sign generated commits.
     * @param string $title               Single-line PR title or supported repository/version template; never publication authority.
     * @param ?int   $expectedPullRequest Optional existing PR identity; a bound refresh never creates a replacement.
     * @param string $expectedHeadSha     Exact qualified head required with the bound PR before any mutation.
     * @param bool   $dryRun              Whether to return the proposed transaction without creating or updating remote content.
     */
    public function __construct(
        public string $baseBranch = 'main',
        public string $managedBranch = 'changelog/version',
        public string $automationActor = 'github-actions[bot]',
        public string $title = 'chore(release): {repository} v{current_version} → v{next_version}',
        public bool $dryRun = false,
        public ?int $expectedPullRequest = null,
        public string $expectedHeadSha = '',
    ) {}
}
