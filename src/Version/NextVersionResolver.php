<?php

declare(strict_types=1);

/**
 * Standalone changeset and changelog tooling for Fast Forward PHP packages.
 *
 * This file is part of the fast-forward/changelog project.
 *
 * @copyright Copyright (c) 2026 Felipe Sayao Lobato Abreu <github@mentordosnerds.com>
 * @license   https://opensource.org/licenses/MIT MIT License
 *
 * @see       https://github.com/php-fast-forward/changelog
 * @see       https://datatracker.ietf.org/doc/html/rfc2119
 */

namespace FastForward\Changelog\Version;

/**
 * Applies the greatest fragment impact to a strict semantic-version core.
 */
final readonly class NextVersionResolver implements NextVersionResolverInterface
{
    /**
     * Composes impact aggregation and result construction boundaries.
     *
     * @param VersionImpactResolverInterface $impactResolver Aggregates persisted fragment impacts without inferring them again from categories.
     */
    public function __construct(
        private VersionImpactResolverInterface $impactResolver,
    ) {}

    /**
     * Resolves a deterministic next version or returns validation diagnostics.
     *
     * Build metadata MUST NOT leak into the next numeric release. Prerelease
     * inputs MUST be rejected until their promotion behavior is specified.
     *
     * @param string                                           $currentVersion Validated current stable version used as the numeric release baseline.
     * @param list<\FastForward\Changelog\Changeset\Changeset> $changesets     Independent validated fragments; aggregation must retain each identity.
     *
     * @return VersionResolution Next numeric SemVer and greatest impact, or complete diagnostics without a partial version.
     */
    public function resolve(string $currentVersion, array $changesets): VersionResolution
    {
        $pattern = '/^[vV]?(?<major>0|[1-9]\d*)\.(?<minor>0|[1-9]\d*)\.(?<patch>0|[1-9]\d*)'
            . '(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?\z/';

        if (1 !== preg_match($pattern, $currentVersion, $matches)) {
            return new VersionResolution(null, null, [
                sprintf('Current version "%s" is not a supported semantic version.', $currentVersion),
            ]);
        }

        $impact = $this->impactResolver->resolve($changesets);

        if (! $impact instanceof VersionImpact) {
            return new VersionResolution(null, null, ['At least one changeset is required to resolve a version.']);
        }

        $major = $matches['major'];
        $minor = $matches['minor'];
        $patch = $matches['patch'];
        $nextVersion = match ($impact) {
            VersionImpact::Major => sprintf('%s.0.0', str_increment($major)),
            VersionImpact::Minor => sprintf('%s.%s.0', $major, str_increment($minor)),
            VersionImpact::Patch => sprintf('%s.%s.%s', $major, $minor, str_increment($patch)),
        };

        return new VersionResolution($nextVersion, $impact, []);
    }
}
