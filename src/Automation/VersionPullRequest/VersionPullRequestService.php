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

use Closure;
use FastForward\Changelog\Automation\Policy\GitHubEvidence;
use FastForward\Changelog\Automation\Policy\PullRequestPolicyInterface;
use FastForward\Changelog\Automation\VersionPullRequest\Factory\VersionPullRequestInputFactoryInterface;
use FastForward\Changelog\Filesystem\PackagePathResolverInterface;
use FastForward\Changelog\Git\GitRepositoryInterface;
use FastForward\Changelog\GitHub\GitHubBlobTransportInterface;
use FastForward\Changelog\GitHub\GitHubClientInterface;
use FastForward\Changelog\History\Factory\HistoryReleaseFactoryInterface;
use FastForward\Changelog\History\HistoryCodecInterface;
use FastForward\Changelog\Release\Factory\ReleasePlanFactoryInterface;
use FastForward\Changelog\Release\GeneratedFileEvidence;
use FastForward\Changelog\Release\PendingPublicationException;
use FastForward\Changelog\Release\ReceiptCodecInterface;
use FastForward\Changelog\Release\ReleaseOptions;
use FastForward\Changelog\Release\ReleasePlan;
use FastForward\Changelog\Release\ReleasePlannerInterface;
use FastForward\Changelog\Template\TemplateResolverInterface;
use FastForward\Changelog\Validator\ReleaseInputEvidenceValidatorInterface;
use RuntimeException;
use Throwable;

/** Rebuilds managed output on the newest approved base while retaining fast-forward ancestry. */
final readonly class VersionPullRequestService implements VersionPullRequestServiceInterface
{
    /**
     * Injects all Git, API, planning, ownership and construction boundaries for isolated unit tests.
     *
     * @param GitHubClientInterface                   $github        Authenticated, replaceable GitHub API boundary for scoped reads and writes.
     * @param GitRepositoryInterface                  $git           Replaceable repository boundary for immutable blobs, identities, ancestry and
     *                                                               local Git operations.
     * @param ReleasePlannerInterface                 $planner       Planner for deterministic release or historical-maintenance transactions.
     * @param ReceiptCodecInterface                   $receipts      Strict codec for in-memory transaction receipts and deterministic release
     *                                                               evidence.
     * @param PackagePathResolverInterface            $paths         Consumer-root path resolver used to constrain managed file access.
     * @param PullRequestPolicyInterface              $policy        Independent verifier for privileged human grants and signed
     *                                                               generated-commit ownership.
     * @param VersionPullRequestInputFactoryInterface $inputs        Constructor for validated immutable branch, Bot, title and
     *                                                               preview settings.
     * @param ReleaseInputEvidenceValidatorInterface  $inputEvidence Verifier that current managed bytes and executable
     *                                                               templates match the approved base.
     * @param HistoryCodecInterface                   $history       Parser and renderer that preserves historical Markdown and its exact
     *                                                               section boundaries.
     * @param TemplateResolverInterface               $templates     Resolver for built-in or explicitly verified consumer presentation
     *                                                               templates.
     * @param HistoryReleaseFactoryInterface          $releases      Constructor for immutable history sections with explicit date
     *                                                               provenance and endings.
     * @param ReleasePlanFactoryInterface             $plans         Constructor that binds transaction inputs, output bytes and receipt
     *                                                               identity.
     * @param ?GeneratedFileEvidence                  $generated     Proves selected prepared bytes and existing source-base modes before the native owned transaction.
     * @param null|Closure(int):mixed                 $wait          Optional delay in seconds between reads of a lagging PR head.
     */
    public function __construct(
        private GitHubClientInterface $github,
        private GitRepositoryInterface $git,
        private ReleasePlannerInterface $planner,
        private ReceiptCodecInterface $receipts,
        private PackagePathResolverInterface $paths,
        private PullRequestPolicyInterface $policy,
        private VersionPullRequestInputFactoryInterface $inputs,
        private ReleaseInputEvidenceValidatorInterface $inputEvidence,
        private HistoryCodecInterface $history,
        private TemplateResolverInterface $templates,
        private HistoryReleaseFactoryInterface $releases,
        private ReleasePlanFactoryInterface $plans,
        private ?GeneratedFileEvidence $generated = null,
        private ?Closure $wait = null,
    ) {}

    /**
     * Plans at the fresh base and resolves version placeholders in the validated presentation title.
     *
     * Title-only updates retain the signed head and plan; all writes require current ownership and scope proof.
     *
     * @param  ReleaseOptions           $options Trusted consumer paths, rendering settings and repository selection for this
     *                                           operation.
     * @param  VersionPullRequestInput  $input   Validated operation settings and the immutable remote snapshot selected by
     *                                           the caller.
     * @return VersionPullRequestResult Known none/unchanged/created/updated/dry-run/refused/conflict outcome;
     *                                  uncertainty never becomes success.
     */
    public function synchronize(
        ReleaseOptions $options,
        VersionPullRequestInput $input,
    ): VersionPullRequestResult {
        $plan = null;
        $pr = null;
        $head = null;
        $writing = false;

        try {
            $input = $this->inputs->create(
                $input->baseBranch,
                $input->managedBranch,
                $input->automationActor,
                $input->title,
                $input->dryRun,
                $input->expectedPullRequest,
                $input->expectedHeadSha,
            );
            $this->assertRepositoryRoot($options);
            $repo = $options->repository;
            $base = $this->ref($repo, $input->baseBranch);
            $this->require(null !== $base, 'The configured base branch is unavailable.');
            $this->require(
                $base === $this->git->resolveRef($options->workingDirectory),
                'Refresh and check out the current remote base before planning a version PR.',
            );
            $head = $this->ref($repo, $input->managedBranch);
            $pr = $this->pullRequest($repo, $input);
            $this->require(
                null === $input->expectedPullRequest || (null !== $pr
                    && $pr['number'] === $input->expectedPullRequest && $head === $input->expectedHeadSha),
                'The qualified version PR is no longer open at its expected head; no replacement is allowed.',
            );
            $hadPr = null !== $pr;
            $this->require(
                null === $pr || $pr['head']['sha'] === $head,
                'The managed PR and branch head snapshots disagree.',
            );
            $plan = $this->planner->plan($options, 'version');
            $this->snapshot($options, $plan, $base);
            $this->require($plan->baseSha === $base, 'The planned base is stale; refresh the base and rerun planning.');
            $evidence = $this->ownedEvidence($options, $input, $pr, $head, $base);

            if ('none' === $plan->mode()) {
                return $this->result(
                    'none',
                    $plan,
                    $pr,
                    $head,
                    null === $pr ? [] : [
                        'No changes remain; the existing owned PR was preserved for explicit review/closure.',
                    ],
                );
            }
            $data = $this->receipts->decode($plan->receiptContents)->data;
            $this->require(
                ($data['id'] ?? null) === $plan->id && ($data['base_sha'] ?? null) === $base,
                'The generated in-memory plan does not match the planned transaction.',
            );
            $stable = $this->preserveDate($plan, $head, $evidence);

            if ($stable !== $plan) {
                $plan = $stable;
                $data = $this->receipts->decode($plan->receiptContents)->data;
            }
            $input = $this->resolvedInput($input, $plan);

            if (($evidence['Plan'] ?? null) === $plan->id) {
                if (null !== $pr && ($pr['title'] ?? null) === $input->title) {
                    return $this->result('unchanged', $plan, $pr, $head);
                }

                if ($input->dryRun) {
                    return $this->result('dry-run', $plan, $pr, $head);
                }
                $this->inputEvidence->validate($plan);
                $this->preflight($options, $input, $base, $head);
                $writing = true;
                $pr = $this->writePullRequest(
                    $repo,
                    $input,
                    $pr,
                    $base,
                    $head,
                    null === $pr ? $this->body($options, $plan, $data) : null,
                );

                return $this->result($hadPr ? 'updated' : 'created', $plan, $pr, $head);
            }

            if ($input->dryRun) {
                return $this->result('dry-run', $plan, $pr, $head);
            }
            $this->inputEvidence->validate($plan);
            $this->preflight($options, $input, $base, $head);
            $treeSha = $this->baseTree($repo, $base);
            $writing = true;
            $tree = $this->plannedTree($options, $plan, $data);
            $newTree = $this->createTree($repo, $treeSha, $tree);

            if ($newTree === $treeSha) {
                return $this->result(
                    'none',
                    $plan,
                    $pr,
                    $head,
                    ['The generated tree matches the base; no empty PR was created.'],
                );
            }
            $newHead = $this->createOwnedCommit($options, $input, $plan, $newTree, $head, $base);
            $this->preflight($options, $input, $base, $head);
            $this->updateRef($repo, $input->managedBranch, $head, $newHead);
            $head = $newHead;
            $this->assertUpdatedRefs($repo, $input, $base, $head);
            $pr = $this->writePullRequest($repo, $input, $pr, $base, $head, $this->body($options, $plan, $data));

            return $this->result($hadPr ? 'updated' : 'created', $plan, $pr, $head);
        } catch (VersionPullRequestException|PendingPublicationException $error) {
            return $this->result($writing ? 'conflict' : 'refused', $plan, $pr, $head, [$error->getMessage()]);
        } catch (Throwable) {
            return $this->result(
                $writing ? 'conflict' : 'refused',
                $plan,
                $pr,
                $head,
                [
                    'Version PR synchronization could not be verified; inspect remote state before retrying. Response details were withheld.',
                ],
            );
        }
    }

    /**
     * Reads the exact source tree before the first mutation can be attempted.
     *
     * @param  string                      $repository Explicit GitHub owner/name used to construct repository-scoped API endpoints.
     * @param  string                      $base       Immutable source-base commit used for ancestry, inventory and freshness comparisons.
     * @return string                      Complete remote source-tree identity established before any mutation.
     * @throws VersionPullRequestException When GitHub does not confirm a complete source or generated tree identity.
     * @throws RuntimeException            When the scoped GitHub request fails; synchronization reports refusal or conflict.
     */
    private function baseTree(string $repository, string $base): string
    {
        $commit = $this->github->request('GET', '/repos/' . $repository . '/git/commits/' . $base);
        $tree = $commit['tree']['sha'] ?? null;
        $this->require(
            is_string($tree) && GitHubEvidence::sha($tree),
            'The remote base tree is unavailable.',
        );

        return $tree;
    }

    /**
     * Describes central output and fragment deletions, uploading only explicitly proved generated blobs.
     *
     * @param  ReleaseOptions                  $options Trusted consumer paths, rendering settings and repository selection for this
     *                                                  operation.
     * @param  ReleasePlan                     $plan    Immutable release transaction whose input and output evidence must remain consistent.
     * @param  array<string,mixed>             $data    Strict decoded transaction metadata whose hashes, base and consumed paths are
     *                                                  already validated.
     * @return list<array<string,string|null>> Ordered central-history replacement and exact consumed-fragment deletion
     *                                         entries.
     */
    private function plannedTree(ReleaseOptions $options, ReleasePlan $plan, array $data): array
    {
        $tree = [
            ['path' => $options->changelogFile, 'mode' => '100644', 'type' => 'blob', 'content' => $plan->changelogContents],
        ];

        foreach ($data['consumed'] as $path => $hash) {
            $tree[] = ['path' => $path, 'mode' => '100644', 'type' => 'blob', 'sha' => null];
        }
        foreach (null === $plan->nextVersion ? [] : $plan->generatedFiles as $path => $digest) {
            if (null === $this->generated || ! $this->github instanceof GitHubBlobTransportInterface) {
                throw new VersionPullRequestException(
                    'Generated output requires the native bounded Git blob transport.',
                );
            }
            $bytes = $this->generated->contents($options, $path);
            $this->require(
                hash_equals($digest, hash('sha256', $bytes)),
                'Prepared generated output changed after planning.',
            );
            $identity = hash_init('sha1');
            hash_update($identity, 'blob ' . strlen($bytes) . "\0");
            hash_update($identity, $bytes);
            $sha = hash_final($identity);
            $baseBlob = $this->generated->baseBlob($options, $plan->baseSha, $path);
            $tree[] = ['path' => $path, 'mode' => $this->generated->mode(
                $options,
                $plan->baseSha,
                $path,
            ), 'type' => 'blob', 'sha' => $sha === $baseBlob ? $baseBlob : $this->github->createBlob(
                $options->repository,
                $bytes,
            )];
        }

        return $tree;
    }

    /**
     * Creates the planned tree once and requires a complete returned object identity.
     *
     * @param  string                          $repository Explicit GitHub owner/name used to construct repository-scoped API endpoints.
     * @param  string                          $baseTree   Verified complete Git tree identity of the fresh approved source base.
     * @param  list<array<string,string|null>> $entries    Explicit Git tree entries containing central history output and
     *                                                     exact consumed-path deletions.
     * @return string                          Complete newly created Git tree identity confirmed by the API response.
     * @throws VersionPullRequestException     When GitHub does not confirm a complete source or generated tree identity.
     * @throws RuntimeException                When the scoped GitHub request fails; synchronization reports refusal or conflict.
     */
    private function createTree(string $repository, string $baseTree, array $entries): string
    {
        $created = $this->github->request(
            'POST',
            '/repos/' . $repository . '/git/trees',
            ['base_tree' => $baseTree, 'tree' => $entries],
        );
        $tree = $created['sha'] ?? null;
        $this->require(
            is_string($tree) && GitHubEvidence::sha($tree),
            'GitHub did not confirm the generated tree.',
        );

        return $tree;
    }

    /**
     * Requires the configured consumer root before reading managed remote references.
     *
     * @param  ReleaseOptions              $options Trusted consumer paths, rendering settings and repository selection for this
     *                                              operation.
     * @return void                        No value; explicit trusted repository selection and repository-root execution are required.
     * @throws VersionPullRequestException When a controlled ownership, freshness or transaction invariant is not
     *                                     satisfied.
     */
    private function assertRepositoryRoot(ReleaseOptions $options): void
    {
        $this->require(
            GitHubEvidence::repository($options->repository),
            'Version PR requires an explicit trusted repository.',
        );
        $this->require(
            $this->git->repositoryRoot($options->workingDirectory) === rtrim(
                str_replace('\\', '/', $options->workingDirectory),
                '/',
            ),
            'Version PR requires repository-root workingDirectory and repository-relative managed paths.',
        );
    }

    /**
     * Reads reusable trailers only after proving the existing branch and PR belong to the configured Bot.
     *
     * @param  ReleaseOptions              $options Trusted consumer paths, rendering settings and repository selection for this
     *                                              operation.
     * @param  VersionPullRequestInput     $input   Validated operation settings and the immutable remote snapshot selected by
     *                                              the caller.
     * @param  ?array                      $pr      Existing verified managed PR snapshot, or null if only its branch or no prior state exists.
     * @param  ?string                     $head    Immutable managed or contribution head selected for the current operation.
     * @param  string                      $base    Immutable source-base commit used for ancestry, inventory and freshness comparisons.
     * @return array<string,string>        Unique trailer values from the proved owned head, or an empty map when no reusable
     *                                     head exists.
     * @throws VersionPullRequestException When a controlled ownership, freshness or transaction invariant is not
     *                                     satisfied.
     * @throws RuntimeException            When an injected API, Git or guarded template boundary fails; synchronization reports
     *                                     refusal or conflict.
     */
    private function ownedEvidence(
        ReleaseOptions $options,
        VersionPullRequestInput $input,
        ?array $pr,
        ?string $head,
        string $base,
    ): array {
        $evidence = [];

        if (null !== $head && $head !== $base) {
            $owned = $this->policy->inspectHead($options, $head, $input->automationActor, $base);

            // A signed transaction under the other reference policy can be replaced, never published under this one.
            // All other settings and the full independent Bot/scope proof remain identical.
            if (! $owned) {
                $previous = get_object_vars($options);
                $previous['resolvePullRequests'] = ! $options->resolvePullRequests;
                $owned = $this->policy->inspectHead(
                    new ReleaseOptions(...$previous),
                    $head,
                    $input->automationActor,
                    $base,
                );
            }

            // Adopt only the otherwise identical, fully proved history-only transaction.
            // This is preparation, never publication: the replacement must prove the current policy.
            if (! $owned && [] !== $options->generatedFiles) {
                $previous = get_object_vars($options);
                $previous['generatedFiles'] = [];
                $owned = $this->policy->inspectHead(
                    new ReleaseOptions(...$previous),
                    $head,
                    $input->automationActor,
                    $base,
                );
            }

            // The PHAR migration also replaced auto history with tags. Prove that exact legacy
            // transaction independently; never reuse its source policy for the replacement or publication.
            if (! $owned && 'tags' === $options->source && [] !== $options->generatedFiles) {
                $previous = get_object_vars($options);
                $previous['source'] = 'auto';
                $previous['generatedFiles'] = [];
                $owned = $this->policy->inspectHead(
                    new ReleaseOptions(...$previous),
                    $head,
                    $input->automationActor,
                    $base,
                );
            }

            if (null !== $pr) {
                $owned = $owned && $this->botCreatedPullRequest($options, $pr, $input->automationActor);
            }
            $this->require(
                $owned,
                'Existing managed head lacks signed Bot ownership or contains unexpected changes; it was preserved.',
            );
            $evidence = $this->evidence($options->repository, $head);
        } elseif (null !== $pr) {
            $this->require(
                $this->botCreatedPullRequest($options, $pr, $input->automationActor),
                'A PR at the base commit must still belong to the configured Bot.',
            );
        }

        return $evidence;
    }

    /**
     * Resolves repository and version placeholders once, then revalidates presentation without remote writes.
     *
     * Repository values MUST come from the validated plan, never local directory or Composer metadata.
     *
     * @param  VersionPullRequestInput     $input Validated operation settings and the immutable remote snapshot selected by
     *                                            the caller.
     * @param  ReleasePlan                 $plan  Immutable release transaction whose input and output evidence must remain consistent.
     * @return VersionPullRequestInput     Revalidated settings containing the bounded concrete PR title and unchanged
     *                                     ownership policy.
     * @throws VersionPullRequestException When a controlled ownership, freshness or transaction invariant is not
     *                                     satisfied.
     */
    private function resolvedInput(VersionPullRequestInput $input, ReleasePlan $plan): VersionPullRequestInput
    {
        $title = strtr($input->title, [
            '{repository}' => $plan->options->repository ?? '',
            '{repository_name}' => basename($plan->options->repository ?? ''),
            '{current_version}' => $plan->currentVersion,
            '{next_version}' => $plan->nextVersion ?? $plan->currentVersion,
        ]);
        $this->require(
            strlen($title) <= VersionPullRequestInput::MAX_TITLE_BYTES,
            'The resolved version PR title must be at most 256 bytes.',
        );

        return $this->inputs->create(
            $input->baseBranch,
            $input->managedBranch,
            $input->automationActor,
            $title,
            $input->dryRun,
            $input->expectedPullRequest,
            $input->expectedHeadSha,
        );
    }

    /**
     * Creates and verifies a signed descendant commit before any branch reference can move.
     *
     * @param  ReleaseOptions              $options Trusted consumer paths, rendering settings and repository selection for this
     *                                              operation.
     * @param  VersionPullRequestInput     $input   Validated operation settings and the immutable remote snapshot selected by
     *                                              the caller.
     * @param  ReleasePlan                 $plan    Immutable release transaction whose input and output evidence must remain consistent.
     * @param  string                      $tree    Complete newly created Git tree that contains only the approved transaction output.
     * @param  ?string                     $head    Immutable managed or contribution head selected for the current operation.
     * @param  string                      $base    Immutable source-base commit used for ancestry, inventory and freshness comparisons.
     * @return string                      Complete newly created head after independent signed-Bot ownership and scope proof.
     * @throws VersionPullRequestException When a controlled ownership, freshness or transaction invariant is not
     *                                     satisfied.
     * @throws RuntimeException            When an injected API, Git or guarded template boundary fails; synchronization reports
     *                                     refusal or conflict.
     */
    private function createOwnedCommit(
        ReleaseOptions $options,
        VersionPullRequestInput $input,
        ReleasePlan $plan,
        string $tree,
        ?string $head,
        string $base,
    ): string {
        $parents = array_values(array_unique([...(null === $head ? [] : [$head]), $base]));
        // GitHub signs App/Bot requests only when custom author, committer and signature are omitted.
        // https://docs.github.com/en/authentication/managing-commit-signature-verification/about-commit-signature-verification#signature-verification-for-bots
        $created = $this->github->request('POST', '/repos/' . $options->repository . '/git/commits', [
            'message' => $plan->commitMessage($input->title), 'tree' => $tree, 'parents' => $parents,
        ]);
        $newHead = $created['sha'] ?? null;
        $this->require(
            is_string($newHead) && GitHubEvidence::sha($newHead),
            'GitHub did not confirm the generated commit.',
        );
        $this->require(
            $this->policy->inspectHead($options, $newHead, $input->automationActor, $base),
            $this->commitProofDiagnostic($newHead, $created),
        );

        return $newHead;
    }

    /**
     * Confirms the PR creator's canonical Bot ID independently of its refreshable source base.
     *
     * @param  ReleaseOptions      $options Trusted consumer paths, rendering settings and repository selection for this
     *                                      operation.
     * @param  array<string,mixed> $pr      GitHub pull-request snapshot whose repository, branch and creator evidence is
     *                                      checked.
     * @param  string              $actor   Canonical GitHub account login whose current identity must authorize the operation.
     * @return bool                Whether the PR creator matches the independently resolved canonical Bot identity.
     * @throws RuntimeException    When an injected API, Git or guarded template boundary fails; synchronization reports
     *                             refusal or conflict.
     */
    private function botCreatedPullRequest(ReleaseOptions $options, array $pr, string $actor): bool
    {
        $account = $this->github->request('GET', '/users/' . rawurlencode($actor));

        return GitHubEvidence::identity($account, $actor, 'Bot')
            && GitHubEvidence::identity($pr['user'] ?? null, $actor, 'Bot', $account['id']);
    }

    /**
     * Reports only the immutable object identity and allowlisted verification scalars after failed ownership proof.
     *
     * @param  string              $head   Immutable managed or contribution head selected for the current operation.
     * @param  array<string,mixed> $commit Immutable GitHub commit response whose verification fields may enter
     *                                     controlled diagnostics.
     * @return string              Controlled failure message containing only the immutable SHA and allowlisted signature scalars.
     */
    private function commitProofDiagnostic(string $head, array $commit): string
    {
        $verified = match ($commit['verification']['verified'] ?? null) {
            true => 'true', false => 'false', default => 'unavailable',
        };
        $reason = $commit['verification']['reason'] ?? null;
        $known = [
            'valid',
            'unsigned',
            'expired_key',
            'not_signing_key',
            'gpgverify_error',
            'gpgverify_unavailable',
            'unknown_signature_type',
            'no_user',
            'unverified_email',
            'bad_email',
            'unknown_key',
            'malformed_signature',
            'invalid',
        ];

        return 'The generated commit failed signed Bot ownership proof; no branch was updated. generated-sha=' . $head
            . '; create-verification=' . $verified . '; create-reason=' . (in_array(
                $reason,
                $known,
                true,
            ) ? $reason : 'unavailable');
    }

    /**
     * Reads one branch ref, rejecting abbreviated identities and non-commit targets.
     *
     * @param  string                      $repository Explicit GitHub owner/name used to construct repository-scoped API endpoints.
     * @param  string                      $branch     Validated branch name used for the exact remote reference or release line.
     * @return ?string                     Complete commit tip, or null when the exact branch reference is absent.
     * @throws VersionPullRequestException When a controlled ownership, freshness or transaction invariant is not
     *                                     satisfied.
     * @throws RuntimeException            When an injected API, Git or guarded template boundary fails; synchronization reports
     *                                     refusal or conflict.
     */
    private function ref(string $repository, string $branch): ?string
    {
        $ref = $this->github->request(
            'GET',
            '/repos/' . $repository . '/git/ref/heads/' . rawurlencode($branch),
        );

        if (null === $ref) {
            return null;
        }
        $sha = $ref['object']['sha'] ?? null;
        $this->require(
            ($ref['object']['type'] ?? null) === 'commit' && is_string($sha) && GitHubEvidence::sha($sha),
            'A managed/base branch did not resolve to a complete commit identity.',
        );

        return $sha;
    }

    /**
     * Lists every open PR on the exclusive managed branch, refusing a different base or duplicate PR.
     *
     * @param  string                      $repository Explicit GitHub owner/name used to construct repository-scoped API endpoints.
     * @param  VersionPullRequestInput     $input      Validated operation settings and the immutable remote snapshot selected by
     *                                                 the caller.
     * @return ?array                      The single verified open PR for the exclusive managed branch, or null when absent.
     * @throws VersionPullRequestException When a controlled ownership, freshness or transaction invariant is not
     *                                     satisfied.
     * @throws RuntimeException            When an injected API, Git or guarded template boundary fails; synchronization reports
     *                                     refusal or conflict.
     */
    private function pullRequest(string $repository, VersionPullRequestInput $input): ?array
    {
        $owner = explode('/', $repository)[0];
        $all = $this->github->paginate(
            '/repos/' . $repository . '/pulls?state=open&head=' . rawurlencode($owner . ':' . $input->managedBranch),
        );
        $this->require(count($all) <= 1, 'Multiple open PRs use the exclusive managed branch.');

        if ([] === $all) {
            return null;
        }
        $pr = $all[0];
        $this->require(
            is_int($pr['number'] ?? null) && $pr['number'] > 0 && GitHubEvidence::pullRequest(
                $pr,
                $repository,
                $pr['number'],
            )
            && $pr['head']['ref'] === $input->managedBranch && ($pr['base']['ref'] ?? null) === $input->baseBranch,
            'An unexpected PR or base line uses the exclusive managed branch.',
        );

        return $pr;
    }

    /**
     * Verifies original history bytes and exact fragment scope; the shared input validator proves every fresh consumed base blob.
     *
     * @param  ReleaseOptions              $options Trusted consumer paths, rendering settings and repository selection for this
     *                                              operation.
     * @param  ReleasePlan                 $plan    Immutable release transaction whose input and output evidence must remain consistent.
     * @param  string                      $base    Immutable source-base commit used for ancestry, inventory and freshness comparisons.
     * @return void                        No value; local original history and consumed fragment scope must match the planned base.
     * @throws VersionPullRequestException When a controlled ownership, freshness or transaction invariant is not
     *                                     satisfied.
     * @throws RuntimeException            When an injected API, Git or guarded template boundary fails; synchronization reports
     *                                     refusal or conflict.
     */
    private function snapshot(ReleaseOptions $options, ReleasePlan $plan, string $base): void
    {
        $this->require(
            $this->git->readFileAt(
                $options->workingDirectory,
                $base,
                $options->changelogFile,
            ) === $plan->originalChangelog,
            'Local managed files differ from the fresh committed base; refresh the checkout.',
        );

        if ($plan->resuming && $plan->originalChangelog === $plan->changelogContents) {
            return;
        }
        $data = $this->receipts->decode($plan->receiptContents)->data;
        $consumed = [];

        foreach ($plan->consumed as $absolute => $hash) {
            $relative = $this->paths->relativePath($absolute, $options->workingDirectory);

            if ($plan->resuming) {
                $contents = $this->git->readFileAt($options->workingDirectory, $base, $relative);
                $this->require(
                    null !== $contents && hash('sha256', $contents) === $hash,
                    'A consumed recovery fragment differs from its committed base snapshot.',
                );
            }
            $consumed[$relative] = $hash;
        }
        $this->require(
            $consumed === ($data['consumed'] ?? null),
            'Planned fragment scope differs from the validated in-memory plan.',
        );
    }

    /**
     * Rechecks both branch tips and local HEAD immediately before tree/ref mutation.
     *
     * @param  ReleaseOptions              $options Trusted consumer paths, rendering settings and repository selection for this
     *                                              operation.
     * @param  VersionPullRequestInput     $input   Validated operation settings and the immutable remote snapshot selected by
     *                                              the caller.
     * @param  string                      $base    Immutable source-base commit used for ancestry, inventory and freshness comparisons.
     * @param  ?string                     $head    Immutable managed or contribution head selected for the current operation.
     * @return void                        No value; both remote branch tips and local HEAD must still match before mutation.
     * @throws VersionPullRequestException When a controlled ownership, freshness or transaction invariant is not
     *                                     satisfied.
     * @throws RuntimeException            When an injected API, Git or guarded template boundary fails; synchronization reports
     *                                     refusal or conflict.
     */
    private function preflight(
        ReleaseOptions $options,
        VersionPullRequestInput $input,
        string $base,
        ?string $head,
    ): void {
        if (null !== $input->expectedPullRequest) {
            $pr = $this->github->request(
                'GET',
                '/repos/' . $options->repository . '/pulls/' . $input->expectedPullRequest,
            );
            $this->require(
                GitHubEvidence::pullRequest($pr, $options->repository, $input->expectedPullRequest)
                && $pr['head']['ref'] === $input->managedBranch
                && ($pr['base']['ref'] ?? null) === $input->baseBranch
                && $pr['head']['sha'] === $input->expectedHeadSha,
                'The qualified version PR closed or changed before mutation; no replacement is allowed.',
            );
        }
        // The PR's base SHA can lag behind a push. Check the live ref before each write.
        $this->require(
            $this->ref($options->repository, $input->baseBranch) === $base
            && $this->ref($options->repository, $input->managedBranch) === $head
            && $this->git->resolveRef($options->workingDirectory) === $base,
            'The base or managed head changed; refresh and replan without overwriting it.',
        );
    }

    /**
     * Reads unique scalar trailers after immutable-head ownership and scope validation.
     *
     * Missing, malformed or duplicate fields cannot authorize reuse of a prior date.
     *
     * @param  string               $repository Explicit GitHub owner/name used to construct repository-scoped API endpoints.
     * @param  string               $head       Immutable managed or contribution head selected for the current operation.
     * @return array<string,string> Unique valid Plan/Base/Output/Options trailer values; malformed or duplicate fields
     *                              are omitted.
     * @throws RuntimeException     When an injected API, Git or guarded template boundary fails; synchronization reports
     *                              refusal or conflict.
     */
    private function evidence(string $repository, string $head): array
    {
        $commit = $this->github->request('GET', '/repos/' . $repository . '/commits/' . $head);
        $message = $commit['commit']['message'] ?? '';
        $evidence = [];

        foreach (['Plan', 'Base', 'Output', 'Options'] as $name) {
            $hash = 'Base' === $name ? '(?:[a-f0-9]{40}|[a-f0-9]{64})' : '[a-f0-9]{64}';

            if (is_string($message)
                && 1 === preg_match_all('/^Changelog-' . $name . ':.*$/m', $message)
                && 1 === preg_match_all(
                    '/^Changelog-' . $name . ': (' . $hash . ')$/m',
                    $message,
                    $matches,
                )) {
                $evidence[$name] = $matches[1][0];
            }
        }

        return $evidence;
    }

    /**
     * Reuses an owned release date only when fresh inputs reconstruct the entire signed transaction.
     *
     * The clock remains part of ordinary planning; only a candidate with identical base, options,
     * canonical receipt ID and complete output bytes can replace the fresh plan. Recovery and
     * maintenance retain their existing semantics. No old template or executable PR content is loaded.
     *
     * @param  ReleasePlan                 $plan     Immutable release transaction whose input and output evidence must remain consistent.
     * @param  ?string                     $head     Immutable managed or contribution head selected for the current operation.
     * @param  array<string,string>        $evidence Unique scalar trailers from an independently verified owned immutable head.
     * @return ReleasePlan                 The exactly reconstructed previous transaction, or the original fresh plan when any evidence
     *                                     differs.
     * @throws VersionPullRequestException When a controlled ownership, freshness or transaction invariant is not
     *                                     satisfied.
     * @throws RuntimeException            When an injected API, Git or guarded template boundary fails; synchronization reports
     *                                     refusal or conflict.
     */
    private function preserveDate(ReleasePlan $plan, ?string $head, array $evidence): ReleasePlan
    {
        if (null === $head || null === $plan->nextVersion || $plan->resuming
            || ($evidence['Plan'] ?? null) === $plan->id
            || ($evidence['Base'] ?? null) !== $plan->baseSha
            || ($evidence['Options'] ?? null) !== $plan->options->evidenceHash()
            || ! isset($evidence['Plan'], $evidence['Output'])) {
            return $plan;
        }
        $contents = GitHubEvidence::content(
            $this->github->request('GET', GitHubEvidence::contentsPath(
                $plan->options->repository,
                $plan->options->changelogFile,
                $head,
            )),
        );
        $this->require(
            null !== $contents,
            'The existing managed changelog could not be read at its verified head.',
        );

        if (ReleasePlan::outputHash($contents, $plan->generatedFiles) !== $evidence['Output']) {
            return $plan;
        }
        $this->inputEvidence->validateTemplate($plan->options, $plan->baseSha);
        $template = $this->templates->resolve($plan->options);
        $previous = $this->history->parse($contents, $template)->getRelease($plan->nextVersion);

        if (null === $previous || null === $previous->getDate()) {
            return $plan;
        }
        $document = $this->history->parse($plan->changelogContents, $template);
        $releases = [];

        foreach ($document->getReleases() as $release) {
            $releases[] = $release->getVersion() === $plan->nextVersion
                ? $this->releases->create(
                    $release->getVersion(),
                    $previous->getDate(),
                    'release-plan',
                    $release->getBody(),
                    null,
                    $release->getEnding(),
                ) : $release;
        }
        $candidateContents = $this->history->render($document->withReleases($releases), $template, true);
        $candidate = $this->plans->create(
            $plan->options,
            $plan->baseSha,
            $plan->currentVersion,
            $plan->nextVersion,
            $plan->impact,
            $plan->consumed,
            $plan->historicalVersions,
            $plan->changelogPath,
            $plan->originalChangelog,
            $candidateContents,
            $this->history->notes($this->history->parse($candidateContents, $template), $plan->nextVersion),
            $plan->receiptPath,
            $plan->originalReceipt,
            ...([] === $plan->generatedFiles ? [] : ['generatedFiles' => $plan->generatedFiles]),
        );

        return $candidate->id === $evidence['Plan'] && $candidate->changelogContents === $contents ? $candidate : $plan;
    }

    /**
     * Uses a non-forced descendant ref update and confirms its exact head with at most two reads.
     * A read of the previous tip is retried once. Any unexpected tip fails immediately.
     *
     * @param  string                      $repository Explicit GitHub owner/name used to construct repository-scoped API endpoints.
     * @param  string                      $branch     Validated branch name used for the exact remote reference or release line.
     * @param  ?string                     $old        Previous branch tip, or null when the managed reference must be created rather than advanced.
     * @param  string                      $head       Immutable managed or contribution head selected for the current operation.
     * @return void                        No value; only a confirmed create or non-forced descendant branch update is accepted.
     * @throws VersionPullRequestException When a controlled ownership, freshness or transaction invariant is not
     *                                     satisfied.
     * @throws RuntimeException            When an injected API, Git or guarded template boundary fails; synchronization reports
     *                                     refusal or conflict.
     */
    private function updateRef(
        string $repository,
        string $branch,
        ?string $old,
        string $head,
    ): void {
        try {
            if (null === $old) {
                $this->github->request(
                    'POST',
                    '/repos/' . $repository . '/git/refs',
                    ['ref' => 'refs/heads/' . $branch, 'sha' => $head],
                );
            } else {
                $this->github->request(
                    'PATCH',
                    '/repos/' . $repository . '/git/refs/heads/' . rawurlencode($branch),
                    ['sha' => $head, 'force' => false],
                );
            }
        } catch (Throwable) {
            // Confirm a possibly applied write without repeating the mutation.
        }
        $observed = $this->ref($repository, $branch);
        if ($observed === $old) {
            $observed = $this->ref($repository, $branch);
        }
        $this->require(
            $observed === $head,
            'GitHub did not confirm managed_head. Expected ' . $head . ', observed ' . ($observed ?? 'missing') . '.',
        );
    }

    /**
     * Checks the live branch tips independently of the PR snapshot after a signed update.
     *
     * @param string                  $repo  Verified GitHub repository in owner/name form.
     * @param VersionPullRequestInput $input Base and managed branch names for this transaction.
     * @param string                  $base  Qualified source commit required at the base branch tip.
     * @param string                  $head  Signed replacement required at the managed branch tip.
     *
     * @return void Both live refs must still identify the qualified transaction.
     *
     * @throws VersionPullRequestException When either branch has moved or disappeared.
     * @throws RuntimeException            When the remote refs cannot be verified.
     */
    private function assertUpdatedRefs(string $repo, VersionPullRequestInput $input, string $base, string $head): void
    {
        $this->require(
            $this->ref($repo, $input->baseBranch) === $base && $this->ref($repo, $input->managedBranch) === $head,
            'The base or managed head changed after ref update; inspect the branch before retrying.',
        );
    }

    /**
     * Creates or refreshes the one PR without retrying a mutation.
     *
     * Existing PR writes are confirmed through their trusted number because a successful PATCH may still return
     * the previous head. Only the known previous head permits waits of one and two seconds while
     * both refs remain current. A previous title or body alone permits one immediate reread.
     * An uncertain create is recovered by its exclusive branch query. Unconfirmed identities,
     * titles or requested generated bodies fail closed.
     * A null body preserves existing human PR text during a title-only refresh; new PRs receive generated text.
     *
     * @param  string                      $repository Explicit GitHub owner/name used to construct repository-scoped API endpoints.
     * @param  VersionPullRequestInput     $input      Validated operation settings and the immutable remote snapshot selected by
     *                                                 the caller.
     * @param  ?array                      $pr         GitHub pull-request snapshot whose repository, branch and creator evidence is checked.
     * @param  string                      $base       Qualified source commit that must remain the tip of the base branch.
     * @param  string                      $head       Immutable managed or contribution head selected for the current operation.
     * @param  ?string                     $body       Generated PR body, or null to preserve existing human prose during a title-only refresh.
     * @return array                       Fresh verified PR response with the intended head, title and requested body after one write attempt.
     * @throws VersionPullRequestException When a controlled ownership, freshness or transaction invariant is not
     *                                     satisfied.
     * @throws RuntimeException            When an injected API, Git or guarded template boundary fails; synchronization reports
     *                                     refusal or conflict.
     */
    private function writePullRequest(
        string $repository,
        VersionPullRequestInput $input,
        ?array $pr,
        string $base,
        string $head,
        ?string $body,
    ): array {
        $this->require(
            null === $input->expectedPullRequest || (null !== $pr && $pr['number'] === $input->expectedPullRequest),
            'A bound version refresh cannot create a replacement PR.',
        );
        try {
            $response = null === $pr
                ? $this->github->request(
                    'POST',
                    '/repos/' . $repository . '/pulls',
                    ['title' => $input->title, 'body' => $body, 'head' => $input->managedBranch, 'base' => $input->baseBranch],
                )
                : $this->github->request(
                    'PATCH',
                    '/repos/' . $repository . '/pulls/' . $pr['number'],
                    ['title' => $input->title] + (null === $body ? [] : ['body' => $body]),
                );
        } catch (Throwable) {
            $response = null === $pr ? $this->pullRequest($repository, $input) : null;
        }

        if (null !== $pr) {
            $response = $this->github->request('GET', '/repos/' . $repository . '/pulls/' . $pr['number']);
        }
        $mismatches = $this->pullRequestMismatches($response, $repository, $input, $pr, $head, $body);
        for ($seconds = 1; null !== $pr && [] !== $mismatches && $seconds <= 2; ++$seconds) {
            if (! $this->repeatsPreviousValues($pr, $response, $mismatches)) {
                break;
            }
            $oldHead = in_array('head.sha', $mismatches, true);
            if ($oldHead) {
                $this->assertUpdatedRefs($repository, $input, $base, $head);
                $this->wait?->__invoke($seconds);
            } elseif ($seconds > 1) {
                break;
            }
            $response = $this->github->request('GET', '/repos/' . $repository . '/pulls/' . $pr['number']);
            $mismatches = $this->pullRequestMismatches($response, $repository, $input, $pr, $head, $body);
            if ($oldHead && [] === $mismatches) {
                $this->assertUpdatedRefs($repository, $input, $base, $head);
            }
        }
        $this->require(
            [] === $mismatches,
            'The version PR write was not confirmed. Mismatched fields are ' . implode(', ', $mismatches) . '.',
        );

        return $response;
    }

    /**
     * Allows another read only if every mismatch repeats a known value from before the write.
     * Changed identity, unrelated edits and missing responses always stop confirmation.
     *
     * @param array        $pr         Verified PR snapshot before the write.
     * @param ?array       $response   Confirmation snapshot from the same PR endpoint, or null if absent.
     * @param list<string> $mismatches Fields rejected by the full PR comparison.
     *
     * @return bool Whether only the previous head, title or body was observed.
     */
    private function repeatsPreviousValues(array $pr, ?array $response, array $mismatches): bool
    {
        foreach ($mismatches as $field) {
            if ('head.sha' === $field && ($response['head']['sha'] ?? null) === $pr['head']['sha']) {
                continue;
            }
            if (in_array($field, ['title', 'body'], true) && ($response[$field] ?? null) === ($pr[$field] ?? null)) {
                continue;
            }

            return false;
        }

        return true;
    }

    /**
     * Compares only intended PR fields and ownership, exposing field names instead of response contents.
     *
     * @param  ?array                  $response   Fresh response from the trusted PR endpoint, or null when missing.
     * @param  string                  $repository Explicit owner/name of the target repository.
     * @param  VersionPullRequestInput $input      Validated managed branch, base and automation identity.
     * @param  ?array                  $pr         Previous verified snapshot when refreshing an existing PR.
     * @param  string                  $head       Intended immutable managed head.
     * @param  ?string                 $body       Intended generated body, or null when preserving human text.
     * @return list<string>            Names of mismatched fields without API payload values.
     */
    private function pullRequestMismatches(
        ?array $response,
        string $repository,
        VersionPullRequestInput $input,
        ?array $pr,
        string $head,
        ?string $body,
    ): array {
        if (null === $response) {
            return ['response'];
        }
        $matches = [
            'identity' => is_int($response['number'] ?? null) && GitHubEvidence::pullRequest(
                $response,
                $repository,
                $response['number'],
            ),
            'number' => null === $pr || ($response['number'] ?? null) === $pr['number'],
            'head.sha' => ($response['head']['sha'] ?? null) === $head,
            'head.ref' => ($response['head']['ref'] ?? null) === $input->managedBranch,
            'base.ref' => ($response['base']['ref'] ?? null) === $input->baseBranch,
            'title' => ($response['title'] ?? null) === $input->title,
            'body' => null === $body || ($response['body'] ?? null) === $body,
            'creator' => GitHubEvidence::identity(
                $response['user'] ?? null,
                $input->automationActor,
                'Bot',
                $pr['user']['id'] ?? null,
            ),
            'url' => is_string($response['html_url'] ?? null) && str_starts_with($response['html_url'], 'https://'),
        ];

        return array_keys(array_filter($matches, static fn(bool $matches): bool => ! $matches));
    }

    /**
     * Throws only factory-created controlled diagnostics, keeping unknown collaborator messages redacted.
     *
     * @param  bool                        $condition Invariant that must hold before the transaction can continue.
     * @param  string                      $message   Controlled diagnostic or commit message supplied by the owning operation.
     * @return void                        No value; a false invariant stops the operation with a controlled version-PR diagnostic.
     * @throws VersionPullRequestException When a controlled ownership, freshness or transaction invariant is not
     *                                     satisfied.
     */
    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new VersionPullRequestException($message);
        }
    }

    /**
     * Produces editable explanatory PR text; ownership is proved independently of these fields.
     *
     * @param  ReleaseOptions      $options Trusted consumer paths, rendering settings and repository selection for this
     *                                      operation.
     * @param  ReleasePlan         $plan    Immutable release transaction whose input and output evidence must remain consistent.
     * @param  array<string,mixed> $data    Strict decoded transaction metadata whose hashes, base and consumed paths are
     *                                      already validated.
     * @return string              Editable explanatory PR Markdown; it is never used as ownership or publication evidence.
     */
    private function body(ReleaseOptions $options, ReleasePlan $plan, array $data): string
    {
        return ('maintenance' === $plan->mode() ? 'Maintain existing changelog history.' : 'Prepare release ' . $plan->nextVersion . '.')
            . "\n\nPlan: `" . $plan->id . "`\nBase: `" . $plan->baseSha . "`\nConsumed fragments: " . count(
                $data['consumed'],
            )
            . "\n\nUpdates the changelog and removes the consumed fragments."
            . ([] === $plan->generatedFiles ? '' : "\nGenerated files: `" . implode(
                '`, `',
                array_keys($plan->generatedFiles),
            ) . '`.')
            . "\nPreparing this PR does not publish a tag or release."
            . "\nAfter the approved merge, the full lifecycle publishes its tag and GitHub release by default."
            . "\nAn explicit `publish: false` creates neither; later plans still continue from the consolidated history."
            . "\nOlder consolidations without publication are not published retroactively.\n";
    }

    /**
     * Captures the exact plan and known remote PR/head state without claiming publication.
     *
     * @param  string                   $status      Operation outcome used to distinguish success from refusal or a possible partial write.
     * @param  ?ReleasePlan             $plan        Immutable release transaction whose input and output evidence must remain consistent.
     * @param  ?array                   $pr          GitHub pull-request snapshot whose repository, branch and creator evidence is checked.
     * @param  ?string                  $head        Immutable managed or contribution head selected for the current operation.
     * @param  list<string>             $diagnostics Controlled explanations for refusal, conflict or exceptional authorization
     *                                               state.
     * @return VersionPullRequestResult Typed output preserving the last known plan, PR/head identities and controlled
     *                                  diagnostics.
     */
    private function result(
        string $status,
        ?ReleasePlan $plan,
        ?array $pr,
        ?string $head,
        array $diagnostics = [],
    ): VersionPullRequestResult {
        return new VersionPullRequestResult(
            status: $status,
            prNumber: $pr['number'] ?? null,
            url: $pr['html_url'] ?? null,
            headSha: $head,
            planId: $plan?->id,
            version: $plan?->nextVersion,
            maintenance: null !== $plan && 'maintenance' === $plan->mode(),
            diagnostics: $diagnostics,
        );
    }
}
